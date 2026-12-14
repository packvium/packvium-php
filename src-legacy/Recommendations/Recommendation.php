<?php
declare(strict_types=1);
namespace Packvium\Recommendations;

/**
 * One reviewable proposal: which orders support it, what changed per metric, how confident
 * that evidence is, what bounds it and how to undo it. It is never itself a mutation; only
 * `Recommendations::approve*` can publish anything, and a proposal that cannot state how to
 * roll itself back cannot be constructed.
 */
final class Recommendation
{
    /**
     * @readonly
     * @var string
     */
    public $recommendationId;
    /**
     * @readonly
     * @var string
     */
    public $proposal;
    /**
     * @var list<string>
     * @readonly
     */
    public $supportingOrderIds;
    /**
     * @var list<ExpectedDelta>
     * @readonly
     */
    public $expectedDeltas;
    /**
     * @readonly
     * @var float
     */
    public $confidence;
    /**
     * @var list<string>
     * @readonly
     */
    public $constraints;
    /**
     * @readonly
     * @var string
     */
    public $rollbackPlan;
    /**
     * @param list<string>        $supportingOrderIds
     * @param list<ExpectedDelta> $expectedDeltas
     * @param list<string>        $constraints
     */
    public function __construct(
        string $recommendationId,
        string $proposal,
        array $supportingOrderIds,
        array $expectedDeltas,
        float $confidence,
        array $constraints,
        string $rollbackPlan
    ) {
        $this->recommendationId = $recommendationId;
        $this->proposal = $proposal;
        $this->supportingOrderIds = $supportingOrderIds;
        $this->expectedDeltas = $expectedDeltas;
        $this->confidence = $confidence;
        $this->constraints = $constraints;
        $this->rollbackPlan = $rollbackPlan;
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
