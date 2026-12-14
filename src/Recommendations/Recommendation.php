<?php
declare(strict_types=1);
namespace Packvium\Recommendations;

/**
 * One reviewable proposal: which orders support it, what changed per metric, how confident
 * that evidence is, what bounds it and how to undo it. It is never itself a mutation; only
 * `Recommendations::approve*` can publish anything, and a proposal that cannot state how to
 * roll itself back cannot be constructed.
 */
final readonly class Recommendation
{
    /**
     * @param list<string>        $supportingOrderIds
     * @param list<ExpectedDelta> $expectedDeltas
     * @param list<string>        $constraints
     */
    public function __construct(
        public string $recommendationId,
        public string $proposal,
        public array $supportingOrderIds,
        public array $expectedDeltas,
        public float $confidence,
        public array $constraints,
        public string $rollbackPlan,
    ) {
        if ($recommendationId === '') { throw new \InvalidArgumentException('recommendation_id is required'); }
        if ($proposal === '') { throw new \InvalidArgumentException('proposal is required'); }
        if ($supportingOrderIds === []) {
            throw new \InvalidArgumentException('a recommendation must cite at least one supporting order');
        }
        if ($expectedDeltas === []) {
            throw new \InvalidArgumentException('a recommendation must report at least one expected delta');
        }
        if (!($confidence >= 0.0 && $confidence <= 1.0)) {
            throw new \InvalidArgumentException('confidence must be between 0 and 1');
        }
        if ($constraints === [] || \in_array('', $constraints, true)) {
            throw new \InvalidArgumentException('a recommendation must state at least one non-empty constraint');
        }
        if ($rollbackPlan === '') { throw new \InvalidArgumentException('a recommendation must state its rollback plan'); }
    }
}
