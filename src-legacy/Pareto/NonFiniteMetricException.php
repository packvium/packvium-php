<?php
declare(strict_types=1);
namespace Packvium\Pareto;

/**
 * A metric is `NaN`, which cannot take part in a dominance comparison.
 *
 * `>` and `<` are both false for `NaN`, so an unguarded axis would count as equal and let a
 * candidate made of garbage onto the frontier. Infinities are allowed on purpose: they are the
 * ends of the number line, and a caller encoding "unpriceable" as an infinite cost gets the
 * dominance answer they mean.
 */
final class NonFiniteMetricException extends ParetoReportException {}
