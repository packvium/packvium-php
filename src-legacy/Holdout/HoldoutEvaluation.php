<?php
declare(strict_types=1);
namespace Packvium\Holdout;

use Packvium\Simulation\ScenarioVersionPin;

/**
 * The complete record of one holdout evaluation: the split, both pins and every per-decision
 * verdict, not just the counts, so the run can be argued with rather than merely believed.
 * Each counter is O(d) over the held-out decisions.
 */
final class HoldoutEvaluation
{
    /**
     * @readonly
     * @var string
     */
    public $recommendationId;
    /**
     * @readonly
     * @var int
     */
    public $splitAt;
    /**
     * @readonly
     * @var \Packvium\Simulation\ScenarioVersionPin
     */
    public $baselinePin;
    /**
     * @readonly
     * @var \Packvium\Simulation\ScenarioVersionPin
     */
    public $treatmentPin;
    /**
     * @var list<string>
     * @readonly
     */
    public $trainingDecisionIds;
    /**
     * @var list<string>
     * @readonly
     */
    public $holdoutDecisionIds;
    /**
     * @var list<DecisionOutcome>
     * @readonly
     */
    public $decisions = [];
    /**
     * @param list<string>          $trainingDecisionIds
     * @param list<string>          $holdoutDecisionIds
     * @param list<DecisionOutcome> $decisions
     */
    public function __construct(string $recommendationId, int $splitAt, ScenarioVersionPin $baselinePin, ScenarioVersionPin $treatmentPin, array $trainingDecisionIds, array $holdoutDecisionIds, array $decisions = [])
    {
        $this->recommendationId = $recommendationId;
        $this->splitAt = $splitAt;
        $this->baselinePin = $baselinePin;
        $this->treatmentPin = $treatmentPin;
        $this->trainingDecisionIds = $trainingDecisionIds;
        $this->holdoutDecisionIds = $holdoutDecisionIds;
        $this->decisions = $decisions;
    }

    public function improved(): int
    {
        return $this->count(Verdict::IMPROVED);
    }

    public function regressed(): int
    {
        return $this->count(Verdict::REGRESSED);
    }

    public function tradedOff(): int
    {
        return $this->count(Verdict::TRADED_OFF);
    }

    public function unpackable(): int
    {
        return $this->count(Verdict::UNPACKABLE);
    }

    private function count(string $verdict): int
    {
        return \count(\array_filter(
            $this->decisions,
            static function (DecisionOutcome $decision) use ($verdict): bool {
                return $decision->verdict === $verdict;
            },
        ));
    }
}
