<?php
declare(strict_types=1);

namespace Packvium\Tests;

use Packvium\Holdout\DecisionOutcome;
use Packvium\Holdout\Holdout;
use Packvium\Holdout\HoldoutEvaluation;
use Packvium\Holdout\ValidationVerdict;
use Packvium\Holdout\Verdict;
use Packvium\Outcomes\OutcomeEvent;
use Packvium\Outcomes\OutcomeEventType;
use Packvium\Outcomes\OutcomeLedger;
use Packvium\Outcomes\UnsupportedOutcomeFieldException;
use Packvium\Pareto\CandidateResult;
use Packvium\Pareto\ProfileReport;
use Packvium\Recommendations\ApprovalRecord;
use Packvium\Recommendations\ExpectedDelta;
use Packvium\Recommendations\Recommendation;
use Packvium\Recommendations\Recommendations;
use Packvium\Simulation\MismatchedOrderCorpusException;
use Packvium\Simulation\OrderRunResult;
use Packvium\Simulation\ScenarioResult;
use Packvium\Simulation\ScenarioVersionPin;

/**
 * Every refusal the intelligence surface makes, fired at least once. Mirrors
 * `packvium-python/tests/test_intelligence_guards.py`.
 *
 * A guard is the one kind of code whose absence looks exactly like its presence: delete it and
 * every test that supplies valid input still passes. So each test builds one object that is
 * wrong in exactly one way and asserts the refusal.
 */
final class IntelligenceGuardsTest extends TestCase
{
    private const INVALID = \InvalidArgumentException::class;

    private static function pin(): ScenarioVersionPin
    {
        return new ScenarioVersionPin(1);
    }

    private static function succeeded(string $orderId, float $cost = 10.0): OrderRunResult
    {
        return new OrderRunResult($orderId, true, ['cost' => $cost]);
    }

    /** @param list<OrderRunResult> $runs */
    private static function scenario(string $scenarioId, array $runs): ScenarioResult
    {
        return new ScenarioResult($scenarioId, self::pin(),
            array_map(static fn(OrderRunResult $run): string => $run->orderId, $runs), $runs);
    }

    // ------------------------------------------------- a version pin cannot be ambiguous

    /** Versions are positions in a history starting at 1; null, not 0, is "unset". */
    public static function testAVersionNumberBelowOneIsRefused(): void
    {
        self::assertThrowsMatching(self::INVALID, 'version numbers must be positive', static fn() => new ScenarioVersionPin(0));
    }

    public static function testATariffVersionBelowOneIsRefused(): void
    {
        self::assertThrowsMatching(self::INVALID, 'version numbers must be positive', static fn() => new ScenarioVersionPin(null, -1));
    }

    public static function testAPolicyPinWithoutARuleIdIsRefused(): void
    {
        self::assertThrowsMatching(self::INVALID, 'policy version pins require',
            static fn() => new ScenarioVersionPin(null, null, null, [['', 2]]));
    }

    public static function testAPolicyPinWithANonPositiveVersionIsRefused(): void
    {
        self::assertThrowsMatching(self::INVALID, 'policy version pins require',
            static fn() => new ScenarioVersionPin(null, null, null, [['carrier-rules', 0]]));
    }

    /** Two pins for one rule is a caller who does not know which version they meant. */
    public static function testTheSamePolicyRuleCannotBePinnedTwice(): void
    {
        self::assertThrowsMatching(self::INVALID, 'same policy rule twice',
            static fn() => new ScenarioVersionPin(null, null, null, [['carrier-rules', 1], ['carrier-rules', 2]]));
    }

    public static function testAnEmptySolverVersionIsRefusedButAnAbsentOneIsNot(): void
    {
        self::assertThrowsMatching(self::INVALID, 'solver_version must be non-empty',
            static fn() => new ScenarioVersionPin(1, null, null, [], ''));
        self::assertNull((new ScenarioVersionPin(1, null, null, [], null))->solverVersion);
    }

    /** The guard that makes every other field optional without making the type meaningless. */
    public static function testAPinThatPinsNothingIsRefused(): void
    {
        self::assertThrowsMatching(self::INVALID, 'at least one of its fields', static fn() => new ScenarioVersionPin());
    }

    /** Stored sorted by rule id, so two pins naming the same rules in any order replay alike. */
    public static function testPolicyPinsAreStoredSortedByRuleId(): void
    {
        $pin = new ScenarioVersionPin(null, null, null, [['tariff-rules', 3], ['10', 1], ['carrier-rules', 2]]);
        self::assertSame([['10', 1], ['carrier-rules', 2], ['tariff-rules', 3]], $pin->policyVersions);
    }

    // ------------------------------------------------ a run cannot carry an unnamed number

    public static function testARunWithoutAnOrderIdIsRefused(): void
    {
        self::assertThrowsMatching(self::INVALID, 'order_id is required', static fn() => new OrderRunResult('', true, ['cost' => 1.0]));
    }

    /** An unnamed axis would drop out of every dominance check while still looking like evidence. */
    public static function testAMetricWithAnEmptyNameIsRefused(): void
    {
        self::assertThrowsMatching(self::INVALID, 'metric names must be non-empty',
            static fn() => new OrderRunResult('order-1', true, ['' => 1.0]));
    }

    // ------------------------------------------- a scenario must describe the corpus it ran

    public static function testAScenarioWithoutAnIdIsRefused(): void
    {
        self::assertThrowsMatching(self::INVALID, 'scenario_id is required',
            static fn() => new ScenarioResult('', self::pin(), ['order-1'], [self::succeeded('order-1')]));
    }

    public static function testAScenarioOverNoOrdersIsRefused(): void
    {
        self::assertThrowsMatching(self::INVALID, 'order_ids cannot be empty', static fn() => new ScenarioResult('s', self::pin(), [], []));
    }

    /** Pairing is positional downstream; a mismatch would compare one order against another. */
    public static function testRunsThatDoNotLineUpWithTheOrdersAreRefused(): void
    {
        self::assertThrowsMatching(self::INVALID, '1:1',
            static fn() => new ScenarioResult('s', self::pin(), ['order-1', 'order-2'], [self::succeeded('order-1')]));
    }

    public static function testRunsInADifferentOrderThanTheIdsAreRefused(): void
    {
        self::assertThrowsMatching(self::INVALID, '1:1',
            static fn() => new ScenarioResult('s', self::pin(), ['order-1', 'order-2'], [self::succeeded('order-2'), self::succeeded('order-1')]));
    }

    // ---------------------------------------------- a Pareto candidate cannot be anonymous

    public static function testACandidateWithoutAProfileIsRefused(): void
    {
        self::assertThrowsMatching(self::INVALID, 'profile is required', static fn() => new CandidateResult('', 'python', ['cost' => 1.0]));
    }

    public static function testACandidateWithoutAnEngineIsRefused(): void
    {
        self::assertThrowsMatching(self::INVALID, 'engine is required', static fn() => new CandidateResult('fast', '', ['cost' => 1.0]));
    }

    /** Nothing dominates a candidate with no axes, so it would reach every frontier. */
    public static function testACandidateWithNoMetricsIsRefused(): void
    {
        self::assertThrowsMatching(self::INVALID, 'metrics cannot be empty', static fn() => new CandidateResult('fast', 'python', []));
    }

    // ------------------------------------------- a profile report cannot contradict itself

    public static function testAReportWithoutAProfileIsRefused(): void
    {
        self::assertThrowsMatching(self::INVALID, 'profile is required', static fn() => new ProfileReport('', ['python'], []));
    }

    public static function testAWinnerThatIsNotOnTheFrontierIsRefused(): void
    {
        self::assertThrowsMatching(self::INVALID, 'must be one of the Pareto-optimal',
            static fn() => new ProfileReport('fast', ['python'], ['php'], 'php'));
    }

    /** Naming one survivor of a genuine trade-off is the single-number collapse the report refuses. */
    public static function testAWinnerAlongsideAGenuineTradeOffIsRefused(): void
    {
        self::assertThrowsMatching(self::INVALID, 'exactly one candidate is Pareto-optimal',
            static fn() => new ProfileReport('fast', ['php', 'python'], [], 'python'));
    }

    // -------------------------------------------- a recommendation cannot be unaccountable

    /** @param array<string,mixed> $overrides */
    private static function recommendation(array $overrides = []): Recommendation
    {
        $fields = array_merge([
            'recommendationId' => 'rec-1', 'proposal' => 'cheaper cartons', 'supportingOrderIds' => ['order-1'],
            'expectedDeltas' => [new ExpectedDelta('cost', 10.0, 8.0)], 'confidence' => 0.8,
            'constraints' => ['no placement the validator rejects'], 'rollbackPlan' => 'republish v1',
        ], $overrides);
        return new Recommendation($fields['recommendationId'], $fields['proposal'], $fields['supportingOrderIds'],
            $fields['expectedDeltas'], $fields['confidence'], $fields['constraints'], $fields['rollbackPlan']);
    }

    /** Guards the negatives below: if the baseline were refused, they would pass for the wrong reason. */
    public static function testTheValidShapeIsActuallyValid(): void
    {
        self::assertSame('rec-1', self::recommendation()->recommendationId);
    }

    public static function testADeltaOnAnUnnamedMetricIsRefused(): void
    {
        self::assertThrowsMatching(self::INVALID, 'metric is required', static fn() => new ExpectedDelta('', 1.0, 2.0));
    }

    public static function testARecommendationWithoutAnIdIsRefused(): void
    {
        self::assertThrowsMatching(self::INVALID, 'recommendation_id is required', static fn() => self::recommendation(['recommendationId' => '']));
    }

    public static function testARecommendationWithoutAProposalIsRefused(): void
    {
        self::assertThrowsMatching(self::INVALID, 'proposal is required', static fn() => self::recommendation(['proposal' => '']));
    }

    /** Evidence-free advice is the one output this module must not be able to produce. */
    public static function testARecommendationCitingNoOrdersIsRefused(): void
    {
        self::assertThrowsMatching(self::INVALID, 'at least one supporting order', static fn() => self::recommendation(['supportingOrderIds' => []]));
    }

    /** Python's three parametrised values, one case each. */
    public static function testAConfidenceOutsideZeroToOneIsRefused(): void
    {
        foreach ([-0.1, 1.1, 4.0] as $confidence) {
            self::assertThrowsMatching(self::INVALID, 'confidence must be between 0 and 1',
                static fn() => self::recommendation(['confidence' => $confidence]));
        }
    }

    public static function testARecommendationStatingNoConstraintIsRefused(): void
    {
        self::assertThrowsMatching(self::INVALID, 'at least one non-empty constraint', static fn() => self::recommendation(['constraints' => []]));
    }

    public static function testARecommendationWhoseOnlyConstraintIsBlankIsRefused(): void
    {
        self::assertThrowsMatching(self::INVALID, 'at least one non-empty constraint', static fn() => self::recommendation(['constraints' => ['']]));
    }

    public static function testARecommendationWithoutARollbackPlanIsRefused(): void
    {
        self::assertThrowsMatching(self::INVALID, 'must state its rollback plan', static fn() => self::recommendation(['rollbackPlan' => '']));
    }

    // ------------------------------------- an approval cannot be backdated or unversioned

    public static function testAnApprovalWithoutARecommendationIsRefused(): void
    {
        self::assertThrowsMatching(self::INVALID, 'recommendation_id is required', static fn() => new ApprovalRecord('', 1, 1));
    }

    public static function testAnApprovalBeforeTheEpochIsRefused(): void
    {
        self::assertThrowsMatching(self::INVALID, 'approved_at cannot be negative', static fn() => new ApprovalRecord('rec-1', -1, 1));
    }

    /** Published versions start at 1, so 0 names nothing. */
    public static function testAnApprovalNamingVersionZeroIsRefused(): void
    {
        self::assertThrowsMatching(self::INVALID, 'published_version must be positive', static fn() => new ApprovalRecord('rec-1', 1, 0));
    }

    // ----------------------------------- proposing from evidence that cannot support it

    private static function propose(ScenarioResult $baseline, ScenarioResult $treatment, int $minimumCohortSize = 1, float $minimumConfidence = 0.0): ?Recommendation
    {
        return Recommendations::proposeRecommendation('rec-1', 'p', $baseline, $treatment, [], 'back', $minimumCohortSize, $minimumConfidence);
    }

    /** Silently comparing the overlap would let cohort mix manufacture an improvement. */
    public static function testTwoDifferentCorporaAreRefusedRatherThanIntersected(): void
    {
        self::assertThrows(MismatchedOrderCorpusException::class,
            static fn() => self::propose(self::scenario('b', [self::succeeded('order-1')]), self::scenario('t', [self::succeeded('order-2')])));
    }

    public static function testANonPositiveCohortFloorIsRefused(): void
    {
        self::assertThrowsMatching(self::INVALID, 'minimum_cohort_size must be positive',
            static fn() => self::propose(self::scenario('b', [self::succeeded('order-1')]), self::scenario('t', [self::succeeded('order-1')]), 0));
    }

    /** Python's two parametrised values, one case each. */
    public static function testAConfidenceFloorOutsideZeroToOneIsRefused(): void
    {
        foreach ([-0.5, 1.5] as $confidence) {
            self::assertThrowsMatching(self::INVALID, 'minimum_confidence must be between 0 and 1',
                static fn() => self::propose(self::scenario('b', [self::succeeded('order-1')]), self::scenario('t', [self::succeeded('order-1')]), 1, $confidence));
        }
    }

    /** Full cohort, confidence 1.0, and no axis on both sides: null, not an empty delta list. */
    public static function testArmsThatShareNoMetricProduceNoRecommendation(): void
    {
        self::assertNull(self::propose(
            self::scenario('b', [new OrderRunResult('order-1', true, ['cost' => 10.0])]),
            self::scenario('t', [new OrderRunResult('order-1', true, ['utilisation' => 0.8])]),
        ));
    }

    // ------------------------------------------------- a ledger event cannot be malformed

    public static function testAnEventWithoutAnIdIsRefused(): void
    {
        self::assertThrowsMatching(self::INVALID, 'event_id is required',
            static fn() => new OutcomeEvent('', 'd1', OutcomeEventType::MEASURED_WEIGHT, ['weight_g' => 100], 1));
    }

    /** A negative timestamp would sort into the training side of every split. */
    public static function testAnEventRecordedBeforeTheEpochIsRefused(): void
    {
        self::assertThrowsMatching(self::INVALID, 'recorded_at cannot be negative',
            static fn() => new OutcomeEvent('e1', 'd1', OutcomeEventType::MEASURED_WEIGHT, ['weight_g' => 100], -1));
    }

    public static function testAViewAtANegativeInstantIsRefused(): void
    {
        self::assertThrowsMatching(self::INVALID, 'as-of time cannot be negative', static fn() => (new OutcomeLedger())->viewAsOf('d1', -1));
    }

    /** The closed set is what lets a replay rely on what it finds. Python's three parametrised cases. */
    public static function testAFieldTheEventTypeDoesNotDefineIsRefused(): void
    {
        $cases = [
            [OutcomeEventType::DAMAGE, ['carton_id' => 'box-a'], 'carton_id'],
            [OutcomeEventType::MEASURED_WEIGHT, ['weight_g' => 1, 'severity' => 'high'], 'severity'],
            [OutcomeEventType::RETURN, ['operator_id' => 'op-7'], 'operator_id'],
        ];
        foreach ($cases as [$type, $payload, $rejected]) {
            self::assertThrowsMatching(UnsupportedOutcomeFieldException::class, $rejected,
                static fn() => new OutcomeEvent('e1', 'd1', $type, $payload, 1));
        }
    }

    /** The exact refusal, so a caller sees both what was refused and what is allowed. */
    public static function testTheRefusalNamesTheFieldAndTheAllowedSet(): void
    {
        self::assertThrowsMatching(UnsupportedOutcomeFieldException::class,
            "event type 'damage' does not support field(s) ['carton_id']; allowed: ['reason_code', 'severity']",
            static fn() => new OutcomeEvent('e1', 'd1', OutcomeEventType::DAMAGE, ['carton_id' => 'box-a'], 1));
    }

    // ------------------------------------------------ every event type declares its fields

    /** @return list<string> every `OutcomeEventType` constant's value, the field table aside */
    private static function eventTypes(): array
    {
        $constants = (new \ReflectionClass(OutcomeEventType::class))->getConstants();
        unset($constants['ALLOWED_FIELDS']);
        return array_values($constants);
    }

    /** A type added without saying which fields it carries would accept a payload nobody validated. */
    public static function testNoEventTypeIsMissingFromTheAllowedSet(): void
    {
        $undeclared = array_values(array_diff(self::eventTypes(), array_keys(OutcomeEventType::ALLOWED_FIELDS)));
        self::assertSame([], $undeclared, 'event type(s) with no declared fields');
    }

    /** The other direction: a stale entry would let the check above pass for a type that is gone. */
    public static function testTheAllowedSetDeclaresNothingThatIsNotAnEventType(): void
    {
        $declared = array_keys(OutcomeEventType::ALLOWED_FIELDS);
        $types = self::eventTypes();
        sort($declared, SORT_STRING);
        sort($types, SORT_STRING);
        self::assertSame($types, $declared);
    }

    /** `$eventType` is a string, so the refusal has to be real rather than implied by a type. */
    public static function testAnUndeclaredEventTypeIsRefusedRatherThanWavedThrough(): void
    {
        self::assertThrowsMatching(UnsupportedOutcomeFieldException::class, "unsupported event type 'delivered'",
            static fn() => new OutcomeEvent('e1', 'd1', 'delivered', [], 1));
    }

    // ---------------------------------------- a validation verdict cannot contradict itself

    public static function testAValidVerdictCarryingRejectionCodesIsRefused(): void
    {
        self::assertThrowsMatching(self::INVALID, 'valid verdict cannot carry rejection codes',
            static fn() => new ValidationVerdict(true, ['unsupported_item']));
    }

    /** "Rejected, reason unavailable" is the shape an operator cannot act on. */
    public static function testARejectionNamingNoRuleIsRefused(): void
    {
        self::assertThrowsMatching(self::INVALID, 'must say which rules it failed', static fn() => new ValidationVerdict(false, []));
    }

    // ---------------------------------------- a decision outcome cannot misreport its arm

    public static function testADecisionWithoutAnIdIsRefused(): void
    {
        self::assertThrowsMatching(self::INVALID, 'decision_id is required',
            static fn() => new DecisionOutcome('', Verdict::IMPROVED, true, true));
    }

    public static function testAVerdictOutsideTheFourIsRefused(): void
    {
        self::assertThrowsMatching(self::INVALID, "unknown verdict 'better'", static fn() => new DecisionOutcome('d1', 'better', true, true));
    }

    /** No cost at which a packing the validator refused becomes an improvement, at the type too. */
    public static function testAnImprovementWhoseTreatmentWasRejectedIsRefused(): void
    {
        self::assertThrowsMatching(self::INVALID, 'can never be recorded as an improvement',
            static fn() => new DecisionOutcome('d1', Verdict::IMPROVED, true, false, [], ['unstable']));
    }

    /** Python's four parametrised values, one case each. */
    public static function testEachOfTheFourVerdictsIsAccepted(): void
    {
        foreach ([Verdict::IMPROVED, Verdict::REGRESSED, Verdict::TRADED_OFF, Verdict::UNPACKABLE] as $verdict) {
            self::assertSame($verdict, (new DecisionOutcome('d1', $verdict, true, true))->verdict);
        }
        self::assertSame(['improved', 'regressed', 'traded_off', 'unpackable'], Verdict::ALL);
    }

    // ----------------------------------------------- the holdout tally counts every verdict

    /** `unpackable` had no caller anywhere; a counter nothing reads can be wrong for a release. */
    public static function testAllFourCountersReportTheirOwnVerdict(): void
    {
        $decisions = [];
        foreach (['a' => Verdict::IMPROVED, 'b' => Verdict::REGRESSED, 'c' => Verdict::TRADED_OFF, 'd' => Verdict::UNPACKABLE] as $id => $verdict) {
            $decisions[] = new DecisionOutcome($id, $verdict, true, true);
        }
        $evaluation = new HoldoutEvaluation('rec-1', 10, self::pin(), self::pin(), [], ['a', 'b', 'c', 'd'], $decisions);
        self::assertSame([1, 1, 1, 1], [$evaluation->improved(), $evaluation->regressed(), $evaluation->tradedOff(), $evaluation->unpackable()]);
    }

    // ---------------------------------------------- replay refuses an unanswerable request

    /** @param list<string> $decisionIds */
    private static function replay(array $decisionIds = ['d1'], int $splitAt = 10): void
    {
        $recommendation = new Recommendation('rec-1', 'p', ['order-1'], [new ExpectedDelta('cost', 10.0, 8.0)], 1.0,
            ['no placement the validator rejects'], 'back');
        Holdout::evaluateOnHistory($recommendation, new OutcomeLedger(), $decisionIds, self::pin(), self::pin(),
            static fn(string $decisionId, ScenarioVersionPin $pin) => null,
            static fn($request, $result): ValidationVerdict => new ValidationVerdict(true),
            ['cost' => false], $splitAt);
    }

    public static function testANegativeSplitIsRefused(): void
    {
        self::assertThrowsMatching(self::INVALID, 'split_at cannot be negative', static fn() => self::replay(['d1'], -1));
    }

    /** Vacuous success is the failure mode: an empty holdout reads as a clean bill of health. */
    public static function testAnEmptyDecisionListIsRefused(): void
    {
        self::assertThrowsMatching(self::INVALID, 'at least one decision id is required', static fn() => self::replay([]));
    }

    /** An unrecorded decision has no timestamp; defaulting it to one side would be guessing. */
    public static function testADecisionWithNoRecordedEventsIsRefused(): void
    {
        self::assertThrowsMatching(self::INVALID, 'no recorded events', static fn() => self::replay(['never-shipped']));
    }
}
