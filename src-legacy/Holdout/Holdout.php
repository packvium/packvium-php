<?php
declare(strict_types=1);
namespace Packvium\Holdout;

use Packvium\Outcomes\OutcomeEvent;
use Packvium\Outcomes\OutcomeEventType;
use Packvium\Outcomes\OutcomeLedger;
use Packvium\Recommendations\Recommendation;
use Packvium\Simulation\OrderRunResult;
use Packvium\Simulation\ScenarioResult;
use Packvium\Simulation\ScenarioVersionPin;
use Packvium\Simulation\Simulation;
use Packvium\Support\PyFormat;

/**
 * Historical replay and holdout evaluation for a recommendation. `packvium.holdout` is the
 * reference and docs/INTELLIGENCE-API.md the contract.
 *
 * Three rules shape it. The split is by time: a decision is held out when its earliest event
 * is at or after `split_at`, and a recommendation citing a held-out decision is refused.
 * Damage, returns, repacks and operator overrides happened under the carton that shipped, so
 * they are reported against the baseline and never credited to the treatment. And the
 * independent validator runs on every arm before any metric is compared: an arm it rejects
 * has failed for that decision, whatever it cost. The aggregate is a count of decisions, never
 * a mean delta.
 */
final class Holdout
{
    /**
     * Score `$recommendation` against the decisions `$splitAt` holds out.
     *
     * `$evaluator` is `callable(string $decisionId, ScenarioVersionPin $pin):
     * OrderEvaluationArtifact`; `$validator` is `callable(mixed $request, mixed $result):
     * ValidationVerdict`, separate on purpose and handed no score. `$splitAt` has no default:
     * any default would be a claim about how much history is enough for a business this
     * library cannot see.
     *
     * O(d log d + e) plus two evaluator and two validator calls per held-out decision, for d
     * decisions and e ledger events among them.
     *
     * @param list<string>       $decisionIds
     * @param callable(string, ScenarioVersionPin): OrderEvaluationArtifact $evaluator
     * @param callable(mixed, mixed): ValidationVerdict $validator
     * @param array<string,bool> $higherIsBetter
     * @throws SupportingEvidenceInHoldoutException when the recommendation cites a held-out decision
     * @throws \InvalidArgumentException            when a decision has no recorded events
     */
    public static function evaluateOnHistory(
        Recommendation $recommendation,
        OutcomeLedger $ledger,
        array $decisionIds,
        ScenarioVersionPin $baselinePin,
        ScenarioVersionPin $treatmentPin,
        callable $evaluator,
        callable $validator,
        array $higherIsBetter,
        int $splitAt
    ): HoldoutEvaluation {
        if ($splitAt < 0) {
            throw new \InvalidArgumentException('split_at cannot be negative');
        }
        if ($decisionIds === []) {
            throw new \InvalidArgumentException('at least one decision id is required');
        }
        [$training, $holdout] = self::split($ledger, $decisionIds, $splitAt);
        self::refuseCitedHoldout($recommendation, $holdout);

        $outcomes = [];
        foreach ($holdout as $decisionId) {
            [$baselineRun, $baselineVerdict] = self::arm($decisionId, $baselinePin, $evaluator, $validator);
            [$treatmentRun, $treatmentVerdict] = self::arm($decisionId, $treatmentPin, $evaluator, $validator);
            $outcomes[] = new DecisionOutcome(
                $decisionId,
                self::verdictFor($decisionId, $baselineRun, $treatmentRun, $baselinePin, $treatmentPin, $higherIsBetter),
                $baselineVerdict->valid,
                $treatmentVerdict->valid,
                $baselineVerdict->codes,
                $treatmentVerdict->codes,
                self::realisedRisk($ledger, $decisionId),
            );
        }
        return new HoldoutEvaluation(
            $recommendation->recommendationId, $splitAt, $baselinePin, $treatmentPin, $training, $holdout, $outcomes,
        );
    }

    /**
     * Training and held-out ids, each in the given order, by each decision's earliest event.
     *
     * @param list<string> $decisionIds
     * @return array{0:list<string>,1:list<string>}
     */
    private static function split(OutcomeLedger $ledger, array $decisionIds, int $splitAt): array
    {
        $training = [];
        $holdout = [];
        foreach ($decisionIds as $decisionId) {
            $events = $ledger->eventsForDecision($decisionId);
            if ($events === []) {
                throw new \InvalidArgumentException('decision ' . PyFormat::stringRepr($decisionId)
                    . ' has no recorded events, so it cannot be split by time');
            }
            $earliest = \min(\array_map(static function (OutcomeEvent $event): int {
                return $event->recordedAt;
            }, $events));
            if ($earliest >= $splitAt) {
                $holdout[] = $decisionId;
            } else {
                $training[] = $decisionId;
            }
        }
        return [$training, $holdout];
    }

    /** @param list<string> $holdout */
    private static function refuseCitedHoldout(Recommendation $recommendation, array $holdout): void
    {
        $held = \array_fill_keys($holdout, true);
        $cited = [];
        foreach ($recommendation->supportingOrderIds as $orderId) {
            if (isset($held[$orderId])) {
                $cited[$orderId] = true;
            }
        }
        if ($cited === []) {
            return;
        }
        $names = \array_map('strval', \array_keys($cited));
        \usort($names, 'strcmp');
        throw new SupportingEvidenceInHoldoutException(
            'recommendation ' . PyFormat::stringRepr($recommendation->recommendationId) . ' cites held-out decision(s) '
            . PyFormat::listOf(\array_map([PyFormat::class, 'stringRepr'], $names))
            . '; it may not be scored on its own evidence',
        );
    }

    /**
     * Run one arm and validate it. The verdict exists before any metric is read, and a
     * rejected arm's metrics are discarded rather than down-weighted.
     *
     * @return array{0:OrderRunResult,1:ValidationVerdict}
     */
    private static function arm(string $decisionId, ScenarioVersionPin $pin, callable $evaluator, callable $validator): array
    {
        /** @var OrderEvaluationArtifact $artifact */
        $artifact = $evaluator($decisionId, $pin);
        /** @var ValidationVerdict $verdict */
        $verdict = $validator($artifact->request, $artifact->result);
        if ($verdict->valid) {
            return [$artifact->run, $verdict];
        }
        $failed = new OrderRunResult(
            $decisionId, false, [], 'independent validation rejected the placement: ' . \implode(', ', $verdict->codes),
        );
        return [$failed, $verdict];
    }

    /**
     * @param array<string,bool> $higherIsBetter
     * @return string one of the `Verdict` constants
     */
    private static function verdictFor(
        string $decisionId,
        OrderRunResult $baselineRun,
        OrderRunResult $treatmentRun,
        ScenarioVersionPin $baselinePin,
        ScenarioVersionPin $treatmentPin,
        array $higherIsBetter
    ): string {
        if (!$baselineRun->succeeded && !$treatmentRun->succeeded) {
            return Verdict::UNPACKABLE;
        }
        if (!$treatmentRun->succeeded) {
            return Verdict::REGRESSED;
        }
        if (!$baselineRun->succeeded) {
            // The treatment packed what the baseline could not, and passed the validator.
            return Verdict::IMPROVED;
        }
        // Both arms are valid: the same per-decision Pareto report the forward path uses.
        $report = Simulation::compareScenarios(
            new ScenarioResult('baseline', $baselinePin, [$decisionId], [$baselineRun]),
            new ScenarioResult('treatment', $treatmentPin, [$decisionId], [$treatmentRun]),
            $higherIsBetter,
        )[0];
        if ($report->winner === 'treatment') {
            return Verdict::IMPROVED;
        }
        if ($report->winner === 'baseline') {
            return Verdict::REGRESSED;
        }
        return Verdict::TRADED_OFF;
    }

    /**
     * The baseline's realised bad outcomes as recorded, sorted. Negative evidence only.
     *
     * @return list<string>
     */
    private static function realisedRisk(OutcomeLedger $ledger, string $decisionId): array
    {
        $risk = [];
        foreach ($ledger->currentView($decisionId) as $event) {
            if (self::isNotCounterfactual($event->eventType)) {
                $risk[$event->eventType] = true;
            }
        }
        $names = \array_map('strval', \array_keys($risk));
        \usort($names, 'strcmp');
        return $names;
    }

    /**
     * Facts about something a human or the world did to the carton that actually shipped.
     * Under a different carton they may not have happened at all.
     */
    private static function isNotCounterfactual(string $type): bool
    {
        return \in_array($type, [
            OutcomeEventType::DAMAGE,
            OutcomeEventType::RETURN,
            OutcomeEventType::REPACK,
            OutcomeEventType::OPERATOR_OVERRIDE,
        ], true);
    }
}
