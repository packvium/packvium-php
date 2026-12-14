<?php
declare(strict_types=1);
namespace Packvium\Pareto;

use Packvium\Support\PyFormat;

/**
 * The one check a Pareto comparison makes of a metric's value, shared by `CandidateResult`
 * and `Pareto::dominates` (Python's private `_refuse_nan`). Not meant to be called directly.
 */
final class MetricGuard
{
    /**
     * Refuses a value that is not a number, and a `NaN`, naming the candidate that carried it:
     * an evaluator producing one is a bug upstream, and a message that does not point at it
     * only moves the search. O(k) over the metrics.
     *
     * @param array<array-key,mixed> $metrics
     */
    public static function refuseNan(array $metrics, string $where): void
    {
        foreach ($metrics as $axis => $value) {
            $name = PyFormat::stringRepr((string) $axis);
            if (!\is_int($value) && !\is_float($value)) {
                throw new \InvalidArgumentException("{$where}: metric {$name} is not a number");
            }
            if (\is_nan((float) $value)) {
                throw new NonFiniteMetricException("{$where}: metric {$name} is NaN and cannot be compared");
            }
        }
    }
}
