<?php
declare(strict_types=1);
namespace Packvium\Simulation;

use Packvium\Support\PyFormat;

/**
 * The complete, immutable record of one scenario run: which version pin, which orders (the
 * corpus itself, not just its length) and every order's raw outcome, retained in full.
 */
final readonly class ScenarioResult
{
    /** @var list<string> */
    public array $orderIds;

    /** @var list<OrderRunResult> */
    public array $runs;

    /**
     * @param list<string>         $orderIds
     * @param list<OrderRunResult> $runs
     */
    public function __construct(
        public string $scenarioId,
        public ScenarioVersionPin $versionPin,
        array $orderIds,
        array $runs,
    ) {
        $this->orderIds = \array_values($orderIds);
        $this->runs = \array_values($runs);
        if ($scenarioId === '') { throw new \InvalidArgumentException('scenario_id is required'); }
        if ($this->orderIds === []) { throw new \InvalidArgumentException('order_ids cannot be empty'); }
        $ran = \array_map(static fn(OrderRunResult $run): string => $run->orderId, $this->runs);
        if ($ran !== $this->orderIds) {
            throw new \InvalidArgumentException('runs must correspond 1:1 to order_ids, in the same order');
        }
    }

    /** O(o) for o orders. */
    public function succeededCount(): int
    {
        return \count(\array_filter($this->runs, static fn(OrderRunResult $run): bool => $run->succeeded));
    }

    /** O(o) for o orders. */
    public function failedCount(): int
    {
        return \count($this->runs) - $this->succeededCount();
    }

    /**
     * The share of orders that produced a usable outcome, always computed rather than left for
     * each caller to derive (: "confidence and invalid-run counts are visible"). O(o).
     */
    public function confidence(): float
    {
        return $this->succeededCount() / \count($this->runs);
    }

    /** One order's run, refused by name when the scenario has none. O(o). */
    public function rawArtifact(string $orderId): OrderRunResult
    {
        foreach ($this->runs as $run) {
            if ($run->orderId === $orderId) {
                return $run;
            }
        }
        throw new ScenarioException('no run recorded for order ' . PyFormat::stringRepr($orderId));
    }
}
