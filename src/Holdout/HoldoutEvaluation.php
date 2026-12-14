<?php
declare(strict_types=1);
namespace Packvium\Holdout;

use Packvium\Simulation\ScenarioVersionPin;

/**
 * The complete record of one holdout evaluation: the split, both pins and every per-decision
 * verdict, not just the counts, so the run can be argued with rather than merely believed.
 * Each counter is O(d) over the held-out decisions.
 */
final readonly class HoldoutEvaluation
{
    /**
     * @param list<string>          $trainingDecisionIds
     * @param list<string>          $holdoutDecisionIds
     * @param list<DecisionOutcome> $decisions
     */
    public function __construct(
        public string $recommendationId,
        public int $splitAt,
        public ScenarioVersionPin $baselinePin,
        public ScenarioVersionPin $treatmentPin,
        public array $trainingDecisionIds,
        public array $holdoutDecisionIds,
        public array $decisions = [],
    ) {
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
            static fn(DecisionOutcome $decision): bool => $decision->verdict === $verdict,
        ));
    }
}
