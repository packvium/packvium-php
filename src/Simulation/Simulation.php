<?php
declare(strict_types=1);
namespace Packvium\Simulation;

use Packvium\Pareto\CandidateResult;
use Packvium\Pareto\Pareto;
use Packvium\Pareto\ProfileReport;

/**
 * Scenario simulation and what-if comparison. `packvium.simulation` is the reference.
 *
 * A scenario runs a fixed order corpus against one version pin and records what happened,
 * order by order, without mutating any registry. Pricing, policy and packing stay outside:
 * `runScenario` takes the caller's evaluator, `callable(string $orderId, ScenarioVersionPin
 * $pin): OrderRunResult`. Two scenarios compare only when they ran the identical corpus, and
 * the comparison is a Pareto report per order, never one blended number.
 */
final class Simulation
{
    /**
     * Every order through `$evaluator` under `$versionPin`, in order. Given a deterministic
     * evaluator, the same arguments reproduce an equal result: reproducibility is this
     * function's own determinism. O(o) evaluator calls for o orders.
     *
     * @param list<string> $orderIds
     * @param callable(string, ScenarioVersionPin): OrderRunResult $evaluator
     */
    public static function runScenario(
        string $scenarioId,
        ScenarioVersionPin $versionPin,
        array $orderIds,
        callable $evaluator,
    ): ScenarioResult {
        $runs = [];
        foreach ($orderIds as $orderId) {
            $runs[] = $evaluator($orderId, $versionPin);
        }
        return new ScenarioResult($scenarioId, $versionPin, $orderIds, $runs);
    }

    /**
     * One report per order, with "baseline" and "treatment" as the two engines compared within
     * it. An arm that failed an order has no metrics and is left out of that order's report;
     * an order neither arm packed has no report. O(o) to pair the arms, plus the report.
     *
     * @param array<string,bool> $higherIsBetter
     * @return list<ProfileReport>
     * @throws MismatchedOrderCorpusException when the arms ran different corpora or orders
     */
    public static function compareScenarios(ScenarioResult $baseline, ScenarioResult $treatment, array $higherIsBetter): array
    {
        self::requireSameCorpus($baseline, $treatment);
        $candidates = [];
        // Both arms' runs follow their identical order_ids, so they pair by position.
        foreach ($baseline->runs as $index => $baselineRun) {
            $treatmentRun = $treatment->runs[$index];
            if ($baselineRun->succeeded) {
                $candidates[] = new CandidateResult($baselineRun->orderId, 'baseline', $baselineRun->metrics);
            }
            if ($treatmentRun->succeeded) {
                $candidates[] = new CandidateResult($treatmentRun->orderId, 'treatment', $treatmentRun->metrics);
            }
        }
        return Pareto::generateReport($candidates, $higherIsBetter);
    }

    /**
     * Refuses two scenarios that did not run the identical corpus in the same order. O(o).
     *
     * @throws MismatchedOrderCorpusException
     */
    public static function requireSameCorpus(ScenarioResult $baseline, ScenarioResult $treatment): void
    {
        if ($baseline->orderIds !== $treatment->orderIds) {
            throw new MismatchedOrderCorpusException(
                'baseline and treatment must have run the identical order corpus, in the same order',
            );
        }
    }
}
