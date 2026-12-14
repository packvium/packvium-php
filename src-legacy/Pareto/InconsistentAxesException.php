<?php
declare(strict_types=1);
namespace Packvium\Pareto;

/**
 * Two candidates being compared do not report every axis the direction map names. An axis
 * missing from one side would silently drop out of the dominance comparison, so it is refused.
 */
final class InconsistentAxesException extends ParetoReportException {}
