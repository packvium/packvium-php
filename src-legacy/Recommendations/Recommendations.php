<?php
declare(strict_types=1);
namespace Packvium\Recommendations;

use Packvium\Commerce\Catalog\CatalogRegistry;
use Packvium\Commerce\Catalog\Snapshot;
use Packvium\Commerce\Policy\PolicyAction;
use Packvium\Commerce\Policy\PolicyRegistry;
use Packvium\Commerce\Policy\PolicyScope;
use Packvium\Commerce\Policy\Predicate;
use Packvium\Simulation\ScenarioResult;
use Packvium\Simulation\Simulation;

/**
 * Carton-catalog and rule-change recommendations. `packvium.recommendations` is the
 * reference.
 *
 * A proposal is built from a baseline-versus-treatment comparison over a real order cohort and
 * is handed no registry, so it has no path to a mutation. Only `approve`, through a caller's
 * publisher, and `approveCatalog` / `approvePolicy`, through the append-only commerce
 * registries, can publish one. Evidence too thin to act on is a null, not an exception and
 * not a proposal carrying a low number.
 */
final class Recommendations
{
    /**
     * A recommendation from a baseline/treatment pair, or null when the paired cohort is
     * smaller than `$minimumCohortSize` or its share of the corpus is below
     * `$minimumConfidence`. Both floors are required: what counts as enough evidence is a
     * product decision this library does not make.
     *
     * Deltas and supporting ids use only orders both arms answered, so an asymmetric failure
     * cannot manufacture an improvement out of cohort mix. O(o * k) time and space for o
     * orders and at most k shared metrics per order, plus O(k log k) to order the deltas.
     *
     * @param list<string> $constraints
     * @throws \Packvium\Simulation\MismatchedOrderCorpusException when the arms ran different corpora
     */
    public static function proposeRecommendation(
        string $recommendationId,
        string $proposal,
        ScenarioResult $baseline,
        ScenarioResult $treatment,
        array $constraints,
        string $rollbackPlan,
        int $minimumCohortSize,
        float $minimumConfidence
    ): ?Recommendation {
        Simulation::requireSameCorpus($baseline, $treatment);
        if ($minimumCohortSize <= 0) {
            throw new \InvalidArgumentException('minimum_cohort_size must be positive');
        }
        if (!($minimumConfidence >= 0.0 && $minimumConfidence <= 1.0)) {
            throw new \InvalidArgumentException('minimum_confidence must be between 0 and 1');
        }
        /** @var array<string,array{0:list<int|float>,1:list<int|float>}> $paired */
        $paired = [];
        $supportingOrderIds = [];
        foreach ($baseline->runs as $index => $baselineRun) {
            $treatmentRun = $treatment->runs[$index];
            if (!$baselineRun->succeeded || !$treatmentRun->succeeded) {
                continue;
            }
            $supportingOrderIds[] = $baselineRun->orderId;
            foreach (\array_intersect_key($baselineRun->metrics, $treatmentRun->metrics) as $metric => $value) {
                $paired[$metric][0][] = $value;
                $paired[$metric][1][] = $treatmentRun->metrics[$metric];
            }
        }

        // Evidence is the paired cohort, never the orders either arm attempted.
        $comparable = \count($supportingOrderIds);
        $confidence = $comparable / \count($baseline->orderIds);
        if ($comparable < $minimumCohortSize || $confidence < $minimumConfidence || $paired === []) {
            return null;
        }
        $metrics = \array_map('strval', \array_keys($paired));
        \usort($metrics, 'strcmp');
        $deltas = [];
        foreach ($metrics as $metric) {
            [$baselineValues, $treatmentValues] = $paired[$metric];
            $deltas[] = new ExpectedDelta($metric, self::mean($baselineValues), self::mean($treatmentValues));
        }
        return new Recommendation(
            $recommendationId, $proposal, $supportingOrderIds, $deltas, $confidence, $constraints, $rollbackPlan,
        );
    }

    /**
     * The only path from a recommendation to a registry change: calls `$publish` exactly once
     * and records the version it returns. Nothing in `proposeRecommendation` can reach this.
     *
     * @param callable(): int $publish
     */
    public static function approve(Recommendation $recommendation, int $at, callable $publish): ApprovalRecord
    {
        self::requireApprovalTime($at);
        $publishedVersion = $publish();
        return new ApprovalRecord($recommendation->recommendationId, $at, $publishedVersion);
    }

    /** Publish an approved catalog proposal through the real append-only registry. O(1). */
    public static function approveCatalog(
        Recommendation $recommendation,
        CatalogRegistry $registry,
        Snapshot $snapshot,
        int $approvedAt,
        int $effectiveAt
    ): ApprovalRecord {
        self::requireApprovalTime($approvedAt);
        $version = $registry->publish(
            $snapshot, $effectiveAt, $approvedAt, "approved recommendation {$recommendation->recommendationId}",
        );
        return new ApprovalRecord($recommendation->recommendationId, $approvedAt, $version->number);
    }

    /**
     * Publish an approved policy proposal through the real append-only registry. O(h) over the
     * rule's history.
     *
     * @param list<Predicate> $predicates
     * @param mixed $scope
     * @param mixed $action
     */
    public static function approvePolicy(
        Recommendation $recommendation,
        PolicyRegistry $registry,
        string $ruleId,
        $scope,
        $action,
        array $predicates,
        int $priority,
        int $approvedAt,
        int $effectiveAt
    ): ApprovalRecord {
        self::requireApprovalTime($approvedAt);
        $rule = $registry->publish(
            $ruleId, $scope, $action, $predicates, $priority, $effectiveAt,
            "approved recommendation {$recommendation->recommendationId}",
        );
        return new ApprovalRecord($recommendation->recommendationId, $approvedAt, $rule->version);
    }

    /** A registry append cannot be taken back, so a time the record would refuse is refused first. */
    private static function requireApprovalTime(int $approvedAt): void
    {
        if ($approvedAt < 0) {
            throw new \InvalidArgumentException('approved_at cannot be negative');
        }
    }

    /**
     * Summed left to right, as Python's `sum` does, so the same values give the same double.
     *
     * @param list<int|float> $values
     */
    private static function mean(array $values): float
    {
        $total = 0;
        foreach ($values as $value) {
            $total += $value;
        }
        return $total / \count($values);
    }
}
