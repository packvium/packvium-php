<?php
declare(strict_types=1);

namespace Packvium\Tests;

use Packvium\Holdout\Holdout;
use Packvium\Holdout\OrderEvaluationArtifact;
use Packvium\Holdout\ValidationVerdict;
use Packvium\Holdout\Verdict;
use Packvium\Outcomes\OutcomeEvent;
use Packvium\Outcomes\OutcomeEventType;
use Packvium\Outcomes\OutcomeLedger;
use Packvium\Recommendations\ExpectedDelta;
use Packvium\Recommendations\Recommendation;
use Packvium\Revisions\PlanRevision;
use Packvium\Revisions\PlanRevisionException;
use Packvium\Revisions\RevisionOutcomes;
use Packvium\Serialization\ArrayCodec;
use Packvium\Simulation\OrderRunResult;
use Packvium\Simulation\ScenarioVersionPin;

// The chain is PlanRevisionTest's; the runner loads suites alphabetically, which is not a contract.
require_once __DIR__ . '/PlanRevisionTest.php';

/**
 * Approved revisions feed historical evaluation without touching a plan. Mirrors
 * `packvium-python/tests/test_revision_outcomes.py`, over `PlanRevisionTest`'s chain.
 */
final class RevisionOutcomesTest extends TestCase
{
    public static function testEachExceptionBecomesOneLedgerEventNamedByItsRevision(): void
    {
        [$revisions] = PlanRevisionTest::chain();
        $events = RevisionOutcomes::revisionOutcomeEvents($revisions[1], 'order-1', 500);
        $digest = PlanRevision::digest($revisions[1]);
        self::assertSame(["order-1@{$digest}#1", "order-1@{$digest}#2"],
            array_map(static fn(OutcomeEvent $event): string => $event->eventId, $events));
        self::assertSame([OutcomeEventType::OPERATOR_OVERRIDE, OutcomeEventType::ITEM_MISSING],
            array_map(static fn(OutcomeEvent $event): string => $event->eventType, $events));
        self::assertSame(['item_type' => 'cube', 'quantity' => 1], $events[1]->payload);
    }

    /** A substituted container is the carton that actually shipped. */
    public static function testASubstitutedContainerIsRecordedAsTheActualCarton(): void
    {
        [$revisions] = PlanRevisionTest::chain();
        $revision = PlanRevision::parse((string) json_encode($revisions[0]));
        $revision->events = [(object) ['sequence' => 1, 'type' => 'container_substituted', 'container_type' => 'box',
            'replacement' => (object) ['id' => 'box-b']]];
        [$event] = RevisionOutcomes::revisionOutcomeEvents($revision, 'order-1', 500);
        self::assertSame(OutcomeEventType::ACTUAL_CARTON, $event->eventType);
        self::assertSame(['carton_id' => 'box-b'], $event->payload);
    }

    /** A revision decoded as an associative array is still read, through the reader's own guard. */
    public static function testARevisionDecodedAsAnArrayGivesTheSameEvents(): void
    {
        [$revisions] = PlanRevisionTest::chain();
        $asArray = json_decode((string) json_encode($revisions[1]), true);
        self::assertSame(
            array_map(static fn(OutcomeEvent $event): string => $event->eventId,
                RevisionOutcomes::revisionOutcomeEvents($revisions[1], 'order-1', 500)),
            array_map(static fn(OutcomeEvent $event): string => $event->eventId,
                RevisionOutcomes::revisionOutcomeEvents($asArray, 'order-1', 500)),
        );
    }

    public static function testTheRootRevisionRecordsNothing(): void
    {
        [$revisions] = PlanRevisionTest::chain();
        self::assertSame([], RevisionOutcomes::revisionOutcomeEvents($revisions[0], 'order-1', 500));
    }

    public static function testADocumentThatIsNotARevisionIsRefused(): void
    {
        self::assertThrowsMatching(PlanRevisionException::class, 'not a packvium-plan-revision/v1 document',
            static fn() => RevisionOutcomes::revisionOutcomeEvents(['events' => []], 'order-1', 500));
    }

    public static function testRecordingARevisionTwiceChangesNothing(): void
    {
        [$revisions] = PlanRevisionTest::chain();
        $ledger = new OutcomeLedger();
        $first = RevisionOutcomes::recordRevision($ledger, $revisions[2], 'order-1', 500);
        $again = RevisionOutcomes::recordRevision($ledger, $revisions[2], 'order-1', 500);
        self::assertSame($first, $again);
        self::assertCount(1, $ledger->eventsForDecision('order-1'));
    }

    public static function testRecordingNeverChangesTheRevisionOrItsPlan(): void
    {
        [$revisions] = PlanRevisionTest::chain();
        $before = PlanRevision::canonicalJson($revisions);
        RevisionOutcomes::recordRevision(new OutcomeLedger(), $revisions[1], 'order-1', 500);
        self::assertSame($before, PlanRevision::canonicalJson($revisions));
    }

    public static function testALockedPlacementIsReportedAgainstTheBaselineInHoldout(): void
    {
        [$revisions] = PlanRevisionTest::chain();
        $ledger = new OutcomeLedger();
        RevisionOutcomes::recordRevision($ledger, $revisions[1], 'trained-1', 100);
        RevisionOutcomes::recordRevision($ledger, $revisions[1], 'held-1', 900);
        RevisionOutcomes::recordRevision($ledger, $revisions[2], 'held-1', 950);
        $baselinePin = new ScenarioVersionPin(1);
        $request = self::lastRequest($revisions);

        $evaluate = static function (string $decisionId, ScenarioVersionPin $pin) use ($baselinePin, $request): OrderEvaluationArtifact {
            $run = new OrderRunResult($decisionId, true, ['cost' => $pin === $baselinePin ? 10 : 8]);
            return new OrderEvaluationArtifact($run, $request, ArrayCodec::pack($request));
        };
        $recommendation = new Recommendation('rec-1', 'cheaper cartons', ['trained-1'],
            [new ExpectedDelta('cost', 10.0, 8.0)], 1.0, ['no rejected placement'], 'republish');
        $evaluation = Holdout::evaluateOnHistory($recommendation, $ledger, ['trained-1', 'held-1'],
            $baselinePin, new ScenarioVersionPin(2), $evaluate,
            static fn(array $request, array $result): ValidationVerdict => new ValidationVerdict($result['warnings'] === []),
            ['cost' => false], 800);
        self::assertSame(['trained-1'], $evaluation->trainingDecisionIds);
        self::assertCount(1, $evaluation->decisions);
        self::assertSame(Verdict::IMPROVED, $evaluation->decisions[0]->verdict);
        self::assertSame(['operator_override'], $evaluation->decisions[0]->baselineRealisedRisk);
    }

    public static function testTheLedgerCannotChangeAPacking(): void
    {
        [$revisions] = PlanRevisionTest::chain();
        $request = self::lastRequest($revisions);
        $before = ArrayCodec::pack($request);
        RevisionOutcomes::recordRevision(new OutcomeLedger(), $revisions[1], 'order-1', 500);
        $after = ArrayCodec::pack($request);
        self::assertSame(self::withoutDurations($before), self::withoutDurations($after));
    }

    /** A result without its wall-clock fields, the only part a clock may change. */
    private static function withoutDurations(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        unset($value['duration_ms']);
        return array_map([self::class, 'withoutDurations'], $value);
    }

    /**
     * The last revision's request, as the array the codec reads.
     *
     * @param list<\stdClass> $revisions
     * @return array<string,mixed>
     */
    private static function lastRequest(array $revisions): array
    {
        return json_decode((string) json_encode($revisions[count($revisions) - 1]->request), true);
    }
}
