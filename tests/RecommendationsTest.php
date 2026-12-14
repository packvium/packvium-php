<?php
declare(strict_types=1);

namespace Packvium\Tests;

use Packvium\Commerce\Catalog\CatalogRegistry;
use Packvium\Commerce\Catalog\Snapshot;
use Packvium\Commerce\Policy\PolicyAction;
use Packvium\Commerce\Policy\PolicyOperator;
use Packvium\Commerce\Policy\PolicyRegistry;
use Packvium\Commerce\Policy\PolicyScope;
use Packvium\Commerce\Policy\RuleNotFoundException;
use Packvium\Commerce\Policy\Predicate;
use Packvium\Recommendations\ApprovalRecord;
use Packvium\Recommendations\ExpectedDelta;
use Packvium\Recommendations\Recommendation;
use Packvium\Recommendations\Recommendations;
use Packvium\Simulation\MismatchedOrderCorpusException;
use Packvium\Simulation\OrderRunResult;
use Packvium\Simulation\ScenarioResult;
use Packvium\Simulation\ScenarioVersionPin;

/**
 * Proposing a change, and the single route from a proposal to a published one. Mirrors
 * `packvium-python/tests/test_recommendations.py`.
 *
 * A proposal is built from a paired comparison, so an order only one arm could pack
 * contributes to neither mean; and a Recommendation is never itself a mutation.
 */
final class RecommendationsTest extends TestCase
{
    private const CONSTRAINTS = ['no placement the validator rejects'];
    private const ROLLBACK = 'republish catalog version 1';

    /** @param array<string,?array{0:float,1:float}> $table */
    private static function scenario(string $name, array $table): ScenarioResult
    {
        $runs = [];
        foreach ($table as $orderId => $measured) {
            $runs[] = $measured === null
                ? new OrderRunResult((string) $orderId, false, [], 'no carton fits')
                : new OrderRunResult((string) $orderId, true, ['cost' => $measured[0], 'utilisation' => $measured[1]]);
        }
        return new ScenarioResult($name, new ScenarioVersionPin(1), array_map('strval', array_keys($table)), $runs);
    }

    /** @param array<string,float> $metrics */
    private static function single(string $name, array $metrics): ScenarioResult
    {
        return new ScenarioResult($name, new ScenarioVersionPin(1), ['a'], [new OrderRunResult('a', true, $metrics)]);
    }

    private static function propose(ScenarioResult $baseline, ScenarioResult $treatment, int $minimumCohortSize = 1, float $minimumConfidence = 0.0): ?Recommendation
    {
        return Recommendations::proposeRecommendation('rec-1', 'cheaper cartons', $baseline, $treatment,
            self::CONSTRAINTS, self::ROLLBACK, $minimumCohortSize, $minimumConfidence);
    }

    /** @return array<string,array{0:float,1:float}> metric => [baseline mean, treatment mean] */
    private static function means(?Recommendation $proposal): array
    {
        self::assertNotNull($proposal);
        $means = [];
        foreach ($proposal->expectedDeltas as $delta) {
            $means[$delta->metric] = [$delta->baselineMean, $delta->treatmentMean];
        }
        return $means;
    }

    // ------------------------------------------------- built from paired evidence

    public static function testTheDeltasAreTheMeansOfThePairedOrders(): void
    {
        $means = self::means(self::propose(
            self::scenario('b', ['a' => [10.0, 0.6], 'b' => [20.0, 0.8]]),
            self::scenario('t', ['a' => [8.0, 0.7], 'b' => [16.0, 0.9]]),
        ));
        self::assertSame([15.0, 12.0], $means['cost']);
        self::assertSame([0.7, 0.8], $means['utilisation']);
    }

    /** Report order cannot depend on insertion order, or two identical comparisons would print differently. */
    public static function testDeltasAreSortedByMetricName(): void
    {
        $means = self::means(self::propose(self::scenario('b', ['a' => [10.0, 0.6]]), self::scenario('t', ['a' => [8.0, 0.7]])));
        self::assertSame(['cost', 'utilisation'], array_keys($means));
    }

    /** Averaging each arm's survivors separately would make *who survived* look like performance. */
    public static function testAnOrderOnlyOneArmPackedIsExcludedFromBothMeans(): void
    {
        $proposal = self::propose(
            self::scenario('b', ['a' => [10.0, 0.6], 'b' => [100.0, 0.1]]),
            self::scenario('t', ['a' => [8.0, 0.7], 'b' => null]),
        );
        self::assertSame(['a'], $proposal?->supportingOrderIds);
        self::assertSame(10.0, self::means($proposal)['cost'][0]);
    }

    public static function testConfidenceIsThePairedShareOfTheWholeCorpus(): void
    {
        $proposal = self::propose(
            self::scenario('b', ['a' => [10.0, 0.6], 'b' => [10.0, 0.6], 'c' => [10.0, 0.6], 'd' => [10.0, 0.6]]),
            self::scenario('t', ['a' => [8.0, 0.7], 'b' => [8.0, 0.7], 'c' => [8.0, 0.7], 'd' => null]),
        );
        self::assertSame(0.75, $proposal?->confidence);
    }

    public static function testOnlyMetricsBothArmsReportedBecomeDeltas(): void
    {
        $means = self::means(self::propose(
            self::single('b', ['cost' => 10.0, 'weight' => 5.0]),
            self::single('t', ['cost' => 8.0, 'volume' => 3.0]),
        ));
        self::assertSame(['cost'], array_keys($means));
    }

    // ---------------------------------------------- withheld rather than hedged

    public static function testACohortBelowTheFloorProducesNothing(): void
    {
        self::assertNull(self::propose(self::scenario('b', ['a' => [10.0, 0.6]]), self::scenario('t', ['a' => [8.0, 0.7]]), 2));
    }

    public static function testAConfidenceBelowTheFloorProducesNothing(): void
    {
        self::assertNull(self::propose(
            self::scenario('b', ['a' => [10.0, 0.6], 'b' => [10.0, 0.6]]),
            self::scenario('t', ['a' => [8.0, 0.7], 'b' => null]),
            1, 0.9,
        ));
    }

    /** Full cohort, full confidence, and no axis both sides measured: null, not an empty delta list. */
    public static function testArmsThatShareNoMetricProduceNothing(): void
    {
        self::assertNull(self::propose(self::single('b', ['cost' => 10.0]), self::single('t', ['utilisation' => 0.9])));
    }

    public static function testTwoDifferentCorporaAreRefused(): void
    {
        self::assertThrows(MismatchedOrderCorpusException::class,
            static fn() => self::propose(self::scenario('b', ['a' => [10.0, 0.6]]), self::scenario('t', ['z' => [8.0, 0.7]])));
    }

    // ----------------------------------------------- publishing is a separate act

    private static function recommendation(): Recommendation
    {
        return new Recommendation('rec-1', 'cheaper cartons', ['a'], [new ExpectedDelta('cost', 10.0, 8.0)],
            1.0, self::CONSTRAINTS, self::ROLLBACK);
    }

    public static function testApproveCallsTheInjectedPublisherExactlyOnce(): void
    {
        $calls = 0;
        $record = Recommendations::approve(self::recommendation(), 1_000, static function () use (&$calls): int {
            $calls++;
            return 7;
        });
        self::assertSame(1, $calls);
        self::assertEquals(new ApprovalRecord('rec-1', 1_000, 7), $record);
    }

    public static function testACatalogApprovalPublishesThroughTheRealRegistry(): void
    {
        $registry = new CatalogRegistry('cartons');
        $record = Recommendations::approveCatalog(self::recommendation(), $registry, new Snapshot(), 1_000, 2_000);
        self::assertSame(1, $record->publishedVersion);
        self::assertSame('rec-1', $record->recommendationId);
        // PHP's registry takes the effective time before the publication time; both land where meant.
        $version = $registry->version(1);
        self::assertSame([2_000, 1_000], [$version->effectiveAt, $version->publishedAt]);
        self::assertSame('approved recommendation rec-1', $version->note);
    }

    /** Append-only: publishing again never replaces what was published before. */
    public static function testASecondCatalogApprovalAppendsANewVersion(): void
    {
        $registry = new CatalogRegistry('cartons');
        $first = Recommendations::approveCatalog(self::recommendation(), $registry, new Snapshot(), 1_000, 2_000);
        $second = Recommendations::approveCatalog(self::recommendation(), $registry, new Snapshot(), 3_000, 4_000);
        self::assertSame([1, 2], [$first->publishedVersion, $second->publishedVersion]);
    }

    public static function testAPolicyApprovalPublishesAVersionedRule(): void
    {
        $registry = new PolicyRegistry();
        $record = Recommendations::approvePolicy(self::recommendation(), $registry, 'no-hazmat-air',
            PolicyScope::HAZMAT, PolicyAction::REJECT,
            [new Predicate(PolicyScope::HAZMAT, 'class', PolicyOperator::EQUALS, '1.4')],
            10, 1_000, 2_000);
        self::assertSame(1, $record->publishedVersion);
        self::assertSame('rec-1', $record->recommendationId);
        $rule = $registry->version('no-hazmat-air', 1);
        self::assertSame([2_000, 'approved recommendation rec-1'], [$rule->effectiveAt, $rule->reason]);
    }

    /** A registry append cannot be taken back, so the time is checked before anything publishes. */
    public static function testANegativeApprovalTimePublishesNothing(): void
    {
        $calls = 0;
        $negative = 'approved_at cannot be negative';
        self::assertThrowsMatching(\InvalidArgumentException::class, $negative, static function () use (&$calls): void {
            Recommendations::approve(self::recommendation(), -1, static function () use (&$calls): int {
                $calls++;
                return 7;
            });
        });
        $catalogs = new CatalogRegistry('cartons');
        self::assertThrowsMatching(\InvalidArgumentException::class, $negative, static function () use ($catalogs): void {
            Recommendations::approveCatalog(self::recommendation(), $catalogs, new Snapshot(), -1, 2_000);
        });
        $policies = new PolicyRegistry();
        self::assertThrowsMatching(\InvalidArgumentException::class, $negative, static function () use ($policies): void {
            Recommendations::approvePolicy(self::recommendation(), $policies, 'no-hazmat-air',
                PolicyScope::HAZMAT, PolicyAction::REJECT, [], 10, -1, 2_000);
        });
        self::assertSame([0, []], [$calls, $catalogs->versions()]);
        self::assertThrows(RuleNotFoundException::class, static fn () => $policies->versions('no-hazmat-air'));
    }

    /** Structural, not a convention: the proposal path has no registry parameter to reach. */
    public static function testAProposalIsHandedNoRegistryOfItsOwn(): void
    {
        $parameters = (new \ReflectionMethod(Recommendations::class, 'proposeRecommendation'))->getParameters();
        foreach ($parameters as $parameter) {
            self::assertFalse(str_contains(strtolower($parameter->getName()), 'registry'), $parameter->getName());
            $type = (string) $parameter->getType();
            self::assertFalse(str_contains($type, 'Registry'), "{$parameter->getName()}: {$type}");
        }
    }

    // ------------------------------------------------------------- the delta itself

    /** Signed on purpose: whether a negative delta is good depends on the axis. */
    public static function testDeltaIsTreatmentMinusBaseline(): void
    {
        self::assertSame(-2.0, (new ExpectedDelta('cost', 10.0, 8.0))->delta());
        self::assertTrue(abs((new ExpectedDelta('utilisation', 0.7, 0.9))->delta() - 0.2) < 1e-12);
    }

    /** A proposal with nothing measured is advice without evidence. */
    public static function testARecommendationMustReportAtLeastOneDelta(): void
    {
        self::assertThrowsMatching(\InvalidArgumentException::class, 'at least one expected delta',
            static fn() => new Recommendation('rec-1', 'p', ['a'], [], 1.0, self::CONSTRAINTS, self::ROLLBACK));
    }
}
