<?php
declare(strict_types=1);
namespace Packvium\Simulation;

/**
 * One order's outcome under one version pin. `$metrics` are Pareto axes (material cost,
 * shipping cost, utilisation, a damage-risk proxy, runtime, ...) supplied by the caller's
 * evaluator; nothing here computes or invents them. `$artifact` is retained in full.
 */
final readonly class OrderRunResult
{
    /** @param array<string,int|float> $metrics */
    public function __construct(
        public string $orderId,
        public bool $succeeded,
        public array $metrics = [],
        public ?string $failureReason = null,
        public mixed $artifact = null,
    ) {
        if ($orderId === '') { throw new \InvalidArgumentException('order_id is required'); }
        if ($succeeded && $metrics === []) {
            throw new \InvalidArgumentException('a succeeded run must report at least one metric');
        }
        if (!$succeeded && ($failureReason === null || $failureReason === '')) {
            throw new \InvalidArgumentException('a failed run must record a failure_reason');
        }
        foreach ($metrics as $name => $_) {
            if ((string) $name === '') { throw new \InvalidArgumentException('metric names must be non-empty'); }
        }
        foreach ($metrics as $value) {
            if (!(\is_int($value) || \is_float($value)) || !\is_finite((float) $value)) {
                throw new \InvalidArgumentException('metric values must be finite');
            }
        }
    }
}
