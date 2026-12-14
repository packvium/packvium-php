<?php
declare(strict_types=1);

namespace Packvium\Tests;

use Packvium\Holdout\DecisionOutcome;
use Packvium\Holdout\Holdout;
use Packvium\Holdout\HoldoutEvaluation;
use Packvium\Holdout\HoldoutException;
use Packvium\Holdout\OrderEvaluationArtifact;
use Packvium\Holdout\SupportingEvidenceInHoldoutException;
use Packvium\Holdout\ValidationVerdict;
use Packvium\Holdout\Verdict;
use Packvium\Outcomes\OutcomeEvent;
use Packvium\Outcomes\OutcomeEventType;
use Packvium\Outcomes\OutcomeLedger;
use Packvium\Recommendations\ExpectedDelta;
use Packvium\Recommendations\Recommendation;
use Packvium\Simulation\OrderRunResult;
use Packvium\Simulation\ScenarioVersionPin;

/**
 * Replaying a recommendation against history it has not seen. Mirrors
 * `packvium-python/tests/test_holdout.py`.
 *
 * A packing the injected validator rejects is that arm's failure at any cost, and a
 * recommendation may not be scored on the evidence that produced it.
 */
final class HoldoutTest extends TestCase
{
    private const DIRECTIONS = ['cost' => false, 'utilisation' => true];

    private static ?ScenarioVersionPin $baselinePin = null;
    private static ?ScenarioVersionPin $treatmentPin = null;

    private static function baselinePin(): ScenarioVersionPin
    {
        return self::$baselinePin ??= new ScenarioVersionPin(1);
    }

    private static function treatmentPin(): ScenarioVersionPin
    {
        return self::$treatmentPin ??= new ScenarioVersionPin(2);
    }

    /** @param list<string> $supporting */
    private static function recommendation(array $supporting = ['trained-1']): Recommendation
    {
        return new Recommendation('rec-1', 'cheaper cartons', $supporting, [new ExpectedDelta('cost', 10.0, 8.0)],
            1.0, ['no rejected placement'], 'republish version 1');
    }

    /**
     * Shipments as `[decision_id, recorded_at]`, or `[decision_id, recorded_at, type]`.
     *
     * @param list<array{0:string,1:int,2?:string}> $events
     */
    private static function ledgerWith(array $events): OutcomeLedger
    {
        $ledger = new OutcomeLedger();
        foreach ($events as $index => $event) {
            $kind = $event[2] ?? OutcomeEventType::ACTUAL_CARTON;
            $payload = $kind === OutcomeEventType::ACTUAL_CARTON
                ? ['carton_id' => 'box-a', 'catalog_version' => 1]
                : ['reason_code' => 'crushed_corner', 'severity' => 'minor'];
            $ledger->record(new OutcomeEvent('e' . ($index + 1), $event[0], $kind, $payload, $event[1]));
        }
        return $ledger;
    }

    /**
     * Replays a `[decision_id => [arm => [cost, utilisation]]]` table; `$invalid` names the
     * `"decision_id/arm"` pairs the validator rejects.
     *
     * @param array<string,array<string,array{0:float,1:float}>> $table
     * @param list<string> $decisionIds
     * @param list<string> $invalid
     */
    private static function evaluate(
        array $table,
        OutcomeLedger $ledger,
        array $decisionIds,
        array $invalid = [],
        int $splitAt = 500,
        ?Recommendation $recommendation = null,
    ): HoldoutEvaluation {
        $evaluator = static function (string $decisionId, ScenarioVersionPin $pin) use ($table): OrderEvaluationArtifact {
            $arm = $pin === self::baselinePin() ? 'baseline' : 'treatment';
            [$cost, $utilisation] = $table[$decisionId][$arm];
            $run = new OrderRunResult($decisionId, true, ['cost' => $cost, 'utilisation' => $utilisation]);
            return new OrderEvaluationArtifact($run, ['decision_id' => $decisionId], ['arm' => $arm]);
        };
        $validator = static function (array $request, array $result) use ($invalid): ValidationVerdict {
            return in_array("{$request['decision_id']}/{$result['arm']}", $invalid, true)
                ? new ValidationVerdict(false, ['unsupported_item'])
                : new ValidationVerdict(true);
        };
        return Holdout::evaluateOnHistory($recommendation ?? self::recommendation(), $ledger, $decisionIds,
            self::baselinePin(), self::treatmentPin(), $evaluator, $validator, self::DIRECTIONS, $splitAt);
    }

    private const TRAINED_AND_HELD = [
        'trained-1' => ['baseline' => [10.0, 0.7], 'treatment' => [8.0, 0.8]],
        'held-1' => ['baseline' => [10.0, 0.7], 'treatment' => [8.0, 0.8]],
    ];

    // -------------------------------------------------- the split is by recorded time

    public static function testDecisionsRecordedBeforeTheSplitAreTraining(): void
    {
        $result = self::evaluate(self::TRAINED_AND_HELD, self::ledgerWith([['trained-1', 100], ['held-1', 900]]), ['trained-1', 'held-1']);
        self::assertSame(['trained-1'], $result->trainingDecisionIds);
        self::assertSame(['held-1'], $result->holdoutDecisionIds);
    }

    public static function testOnlyHeldOutDecisionsAreScored(): void
    {
        $result = self::evaluate(self::TRAINED_AND_HELD, self::ledgerWith([['trained-1', 100], ['held-1', 900]]), ['trained-1', 'held-1']);
        self::assertSame(['held-1'], array_map(static fn(DecisionOutcome $decision): string => $decision->decisionId, $result->decisions));
    }

    /** A later correction must not drag a decision across the split it was recorded on the other side of. */
    public static function testTheSplitUsesTheEarliestEventForADecision(): void
    {
        $ledger = self::ledgerWith([['held-1', 100], ['held-1', 900, OutcomeEventType::DAMAGE]]);
        $result = self::evaluate(['held-1' => self::TRAINED_AND_HELD['held-1']], $ledger, ['held-1'], [], 500,
            self::recommendation(['other']));
        self::assertSame(['held-1'], $result->trainingDecisionIds);
        self::assertSame([], $result->decisions);
    }

    /** It has no timestamp, so it cannot be placed on either side; defaulting it would be guessing. */
    public static function testADecisionWithNoRecordedEventsIsRefused(): void
    {
        self::assertThrowsMatching(\InvalidArgumentException::class, "decision 'never-shipped' has no recorded events",
            static fn() => self::evaluate([], new OutcomeLedger(), ['never-shipped']));
    }

    public static function testANegativeSplitIsRefused(): void
    {
        self::assertThrowsMatching(\InvalidArgumentException::class, 'split_at cannot be negative',
            static fn() => self::evaluate([], self::ledgerWith([['held-1', 900]]), ['held-1'], [], -1));
    }

    /** An empty holdout would report zero regressions and read as a clean bill. */
    public static function testAnEmptyDecisionListIsRefused(): void
    {
        self::assertThrowsMatching(\InvalidArgumentException::class, 'at least one decision id',
            static fn() => self::evaluate([], new OutcomeLedger(), []));
    }

    // ------------------------------------- a proposal cannot be scored on its own evidence

    public static function testACitedDecisionInTheHoldoutIsRefusedByName(): void
    {
        self::assertThrowsMatching(SupportingEvidenceInHoldoutException::class,
            "recommendation 'rec-1' cites held-out decision(s) ['trained-1']; it may not be scored on its own evidence",
            static fn() => self::evaluate(['trained-1' => self::TRAINED_AND_HELD['trained-1']],
                self::ledgerWith([['trained-1', 900]]), ['trained-1']));
    }

    public static function testTheSameDecisionOnTheTrainingSideIsFine(): void
    {
        $result = self::evaluate(['trained-1' => self::TRAINED_AND_HELD['trained-1']], self::ledgerWith([['trained-1', 100]]), ['trained-1']);
        self::assertSame(['trained-1'], $result->trainingDecisionIds);
    }

    public static function testTheRefusalIsAHoldoutError(): void
    {
        self::assertTrue(is_subclass_of(SupportingEvidenceInHoldoutException::class, HoldoutException::class));
    }

    // ------------------------------------------------------ the verdict per decision

    /**
     * @param array{0:float,1:float} $baseline
     * @param array{0:float,1:float} $treatment
     * @param list<string> $invalid
     */
    private static function verdict(array $baseline, array $treatment, array $invalid = []): DecisionOutcome
    {
        return self::evaluate(['held-1' => ['baseline' => $baseline, 'treatment' => $treatment]],
            self::ledgerWith([['held-1', 900]]), ['held-1'], $invalid)->decisions[0];
    }

    public static function testBetterOnEveryAxisIsAnImprovement(): void
    {
        self::assertSame(Verdict::IMPROVED, self::verdict([10.0, 0.7], [8.0, 0.9])->verdict);
    }

    public static function testWorseOnEveryAxisIsARegression(): void
    {
        self::assertSame(Verdict::REGRESSED, self::verdict([8.0, 0.9], [10.0, 0.7])->verdict);
    }

    public static function testCheaperButSparserIsATradeOffRatherThanAWin(): void
    {
        self::assertSame(Verdict::TRADED_OFF, self::verdict([10.0, 0.9], [8.0, 0.7])->verdict);
    }

    /** Neither dominates, so neither is named: the report saying "no difference". */
    public static function testIdenticalMetricsAreATradeOffRatherThanAWin(): void
    {
        self::assertSame(Verdict::TRADED_OFF, self::verdict([10.0, 0.8], [10.0, 0.8])->verdict);
    }

    /** Cheaper and denser, and refused by the validator: its metrics are discarded, not discounted. */
    public static function testARejectedTreatmentIsARegressionHoweverCheapItWas(): void
    {
        $outcome = self::verdict([16.0, 0.6], [10.0, 0.9], ['held-1/treatment']);
        self::assertSame(Verdict::REGRESSED, $outcome->verdict);
        self::assertFalse($outcome->treatmentValid);
        self::assertSame(['unsupported_item'], $outcome->treatmentCodes);
    }

    public static function testARejectedBaselineLeavesAValidTreatmentAnImprovement(): void
    {
        $outcome = self::verdict([8.0, 0.9], [10.0, 0.7], ['held-1/baseline']);
        self::assertSame(Verdict::IMPROVED, $outcome->verdict);
        self::assertFalse($outcome->baselineValid);
    }

    public static function testBothArmsRejectedIsUnpackableRatherThanATie(): void
    {
        self::assertSame(Verdict::UNPACKABLE, self::verdict([10.0, 0.7], [8.0, 0.9], ['held-1/baseline', 'held-1/treatment'])->verdict);
    }

    // ------------------------------------- realised risk stays with the arm that shipped

    /** Crediting the treatment with avoiding damage would score a counterfactual nobody ran. */
    public static function testRecordedDamageIsAttachedToTheBaseline(): void
    {
        $ledger = self::ledgerWith([['held-1', 900], ['held-1', 950, OutcomeEventType::DAMAGE]]);
        $result = self::evaluate(['held-1' => ['baseline' => [10.0, 0.7], 'treatment' => [8.0, 0.9]]], $ledger, ['held-1']);
        self::assertSame(['damage'], $result->decisions[0]->baselineRealisedRisk);
    }

    public static function testACleanHistoryCarriesNoRealisedRisk(): void
    {
        $result = self::evaluate(['held-1' => ['baseline' => [10.0, 0.7], 'treatment' => [8.0, 0.9]]],
            self::ledgerWith([['held-1', 900]]), ['held-1']);
        self::assertSame([], $result->decisions[0]->baselineRealisedRisk);
    }

    // ------------------------------------------------------------------- the tally

    public static function testEachVerdictIsCountedOnce(): void
    {
        $table = [
            'up' => ['baseline' => [10.0, 0.7], 'treatment' => [8.0, 0.9]],
            'down' => ['baseline' => [8.0, 0.9], 'treatment' => [10.0, 0.7]],
            'sideways' => ['baseline' => [10.0, 0.9], 'treatment' => [8.0, 0.7]],
        ];
        $result = self::evaluate($table, self::ledgerWith([['up', 900], ['down', 910], ['sideways', 920]]), ['up', 'down', 'sideways']);
        self::assertSame([1, 1, 1, 0], [$result->improved(), $result->regressed(), $result->tradedOff(), $result->unpackable()]);
    }

    public static function testTheEvaluationRecordsBothPinsItCompared(): void
    {
        $result = self::evaluate(['held-1' => ['baseline' => [10.0, 0.7], 'treatment' => [8.0, 0.9]]],
            self::ledgerWith([['held-1', 900]]), ['held-1']);
        self::assertSame(self::baselinePin(), $result->baselinePin);
        self::assertSame(self::treatmentPin(), $result->treatmentPin);
        self::assertSame(500, $result->splitAt);
    }

    // ------------------------------------------ the artifact carries what the validator reads

    private static function summary(): OrderRunResult
    {
        return new OrderRunResult('d1', true, ['cost' => 1.0]);
    }

    public static function testACompleteArtifactIsAccepted(): void
    {
        self::assertSame('d1', (new OrderEvaluationArtifact(self::summary(), ['a' => 1], ['b' => 2]))->run->orderId);
    }

    /** A run summary alone cannot be validated. Python's two parametrised cases, request then result. */
    public static function testAnArtifactWithoutThePairIsRefused(): void
    {
        self::assertThrowsMatching(\InvalidArgumentException::class, 'request/result pair',
            static fn() => new OrderEvaluationArtifact(self::summary(), null, ['b' => 2]));
        self::assertThrowsMatching(\InvalidArgumentException::class, 'request/result pair',
            static fn() => new OrderEvaluationArtifact(self::summary(), ['a' => 1], null));
    }
}
