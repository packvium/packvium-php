<?php
declare(strict_types=1);

namespace Packvium\Tests;

use Packvium\Holdout\DecisionOutcome;
use Packvium\Holdout\Holdout;
use Packvium\Holdout\HoldoutEvaluation;
use Packvium\Holdout\Verdict;
use Packvium\Outcomes\OutcomeLedger;
use Packvium\Pareto\ProfileReport;
use Packvium\Recommendations\Recommendations;
use Packvium\Simulation\OrderRunResult;
use Packvium\Simulation\ScenarioVersionPin;
use Packvium\Simulation\Simulation;

/**
 * The exported simulation and recommendations surface. Mirrors
 * `packvium-python/tests/test_intelligence_api.py`; docs/INTELLIGENCE-API.md is the contract.
 *
 * Packaging, not behaviour: every name the design document tables is reachable, and the two
 * structural promises -- no registry on the proposal path, no recommendation without a
 * rollback plan -- hold in the signatures themselves.
 */
final class IntelligenceApiTest extends TestCase
{
    /** @param array<string,list<string>> $surface class => the static methods it must expose */
    private static function assertExported(array $surface): void
    {
        foreach ($surface as $class => $methods) {
            self::assertTrue(class_exists($class), "{$class} is not loadable");
            foreach ($methods as $method) {
                self::assertTrue(method_exists($class, $method), "{$class}::{$method} is missing");
                self::assertTrue((new \ReflectionMethod($class, $method))->isPublic(), "{$class}::{$method} is not public");
            }
        }
    }

    public static function testSimulationExportsTheScenarioSurface(): void
    {
        self::assertExported([
            'Packvium\\Simulation\\ScenarioVersionPin' => [],
            'Packvium\\Simulation\\OrderRunResult' => [],
            'Packvium\\Simulation\\ScenarioResult' => ['succeededCount', 'failedCount', 'confidence', 'rawArtifact'],
            'Packvium\\Simulation\\Simulation' => ['runScenario', 'compareScenarios'],
            'Packvium\\Simulation\\ScenarioException' => [],
            'Packvium\\Simulation\\MismatchedOrderCorpusException' => [],
        ]);
    }

    public static function testRecommendationsExportsTheProposalSurface(): void
    {
        self::assertExported([
            'Packvium\\Recommendations\\ExpectedDelta' => ['delta'],
            'Packvium\\Recommendations\\Recommendation' => [],
            'Packvium\\Recommendations\\ApprovalRecord' => [],
            'Packvium\\Recommendations\\Recommendations' => ['proposeRecommendation', 'approve', 'approveCatalog', 'approvePolicy'],
            'Packvium\\Recommendations\\RecommendationException' => [],
        ]);
    }

    /** `compareScenarios` hands back `ProfileReport`s, so that type is part of a public signature. */
    public static function testTheComparisonTypeACallerReceivesIsImportable(): void
    {
        $pin = new ScenarioVersionPin(1);
        $arm = static fn(string $orderId): OrderRunResult => new OrderRunResult($orderId, true, ['cost' => 1.0]);
        $reports = Simulation::compareScenarios(Simulation::runScenario('b', $pin, ['a'], $arm),
            Simulation::runScenario('t', $pin, ['a'], $arm), ['cost' => false]);
        self::assertTrue($reports[0] instanceof ProfileReport);
    }

    /** `evaluateOnHistory` could not ship without the ledger its central argument is. */
    public static function testTheLedgerAndTheReplayAreBothImportable(): void
    {
        self::assertExported([
            'Packvium\\Holdout\\Holdout' => ['evaluateOnHistory'],
            'Packvium\\Holdout\\HoldoutEvaluation' => ['improved', 'regressed', 'tradedOff', 'unpackable'],
            'Packvium\\Holdout\\ValidationVerdict' => [],
            'Packvium\\Holdout\\OrderEvaluationArtifact' => [],
            'Packvium\\Holdout\\SupportingEvidenceInHoldoutException' => [],
            'Packvium\\Outcomes\\OutcomeLedger' => ['record'],
            'Packvium\\Outcomes\\OutcomeEvent' => [],
            'Packvium\\Outcomes\\OutcomeEventType' => [],
            'Packvium\\Revisions\\RevisionOutcomes' => ['revisionOutcomeEvents', 'recordRevision'],
        ]);
        self::assertTrue(is_callable([Holdout::class, 'evaluateOnHistory']));
        self::assertTrue(method_exists(HoldoutEvaluation::class, 'improved'));
    }

    /** A new method on the ledger is a decision to widen a published surface, made deliberately. */
    public static function testTheLedgerPublicSurfaceStaysClosed(): void
    {
        $methods = array_map(
            static fn(\ReflectionMethod $method): string => $method->getName(),
            (new \ReflectionClass(OutcomeLedger::class))->getMethods(\ReflectionMethod::IS_PUBLIC),
        );
        sort($methods, SORT_STRING);
        self::assertSame(['currentView', 'eventsForDecision', 'record', 'viewAsOf'], $methods);
    }

    /** A rejected packing can never be recorded as an improvement, in the package too. */
    public static function testTheValidatorGateSurvivesTheMove(): void
    {
        self::assertThrowsMatching(\InvalidArgumentException::class, 'never be recorded as an improvement',
            static fn() => new DecisionOutcome('d1', Verdict::IMPROVED, true, false, [], ['unsupported_overhang']));
    }

    /** Nothing exported may write to a registry except through `approve*`; the proposal has no path to one. */
    public static function testAProposalIsHandedNoRegistry(): void
    {
        foreach ((new \ReflectionMethod(Recommendations::class, 'proposeRecommendation'))->getParameters() as $parameter) {
            self::assertFalse(str_contains(strtolower($parameter->getName() . ' ' . $parameter->getType()), 'registry'),
                $parameter->getName());
        }
    }

    /** A proposal that cannot state how to undo itself cannot exist. */
    public static function testARecommendationCannotExistWithoutARollbackPlan(): void
    {
        foreach ((new \ReflectionMethod(Recommendations::class, 'proposeRecommendation'))->getParameters() as $parameter) {
            if ($parameter->getName() === 'rollbackPlan') {
                self::assertFalse($parameter->isOptional());
                return;
            }
        }
        self::assertTrue(false, 'proposeRecommendation has no rollbackPlan parameter');
    }
}
