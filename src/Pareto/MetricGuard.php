<?php
declare(strict_types=1);
namespace Packvium\Pareto;

use Packvium\Support\JsonValue;
use Packvium\Support\PyFormat;

/**
 * The one check a Pareto comparison makes of a metric's value, shared by `CandidateResult`
 * and `Pareto::dominates` (Python's private `_refuse_nan`). Not meant to be called directly.
 */
final class MetricGuard
{
    /**
     * Refuses a value that is not a number and a `NaN`, naming the candidate that carried it:
     * an evaluator producing one is a bug upstream, and a message that does not point at it only
     * moves the search. Every finite `int` and `float` is admitted, whatever its magnitude, and
     * compared by exact value (the owner's decision of 2026-12-19). O(k) over the metrics.
     *
     * A value that is not a number is an `\InvalidArgumentException`, the class v1.13.0 threw and
     * a caller may catch; `NaN` stays `NonFiniteMetricException`, a
     * `ParetoReportException`, because PHP's single inheritance cannot give one class both
     * parents. The shared diagnostic reads both as `non_finite_metric` at the probe boundary.
     *
     * @throws \InvalidArgumentException  a value that is not an `int` or a `float`
     * @throws NonFiniteMetricException  a `NaN`
     *
     * @param array<array-key,mixed> $metrics
     */
    public static function refuseNan(array $metrics, string $where): void
    {
        // Axes in code-point order (byte order of UTF-8), so the axis named is the same however
        // the array was built and in every engine. PHP turns a key like "2" into an
        // int, so every key is compared as the string it was.
        $axes = \array_map('strval', \array_keys($metrics));
        \usort($axes, 'strcmp');
        foreach ($axes as $axis) {
            $value = $metrics[$axis];
            $name = PyFormat::stringRepr($axis);
            if (!\is_int($value) && !\is_float($value)) {
                throw new \InvalidArgumentException("{$where}: metric {$name} is not a number");
            }
            if (\is_nan((float) $value)) {
                throw new NonFiniteMetricException("{$where}: metric {$name} is NaN and cannot be compared");
            }
        }
    }
}
