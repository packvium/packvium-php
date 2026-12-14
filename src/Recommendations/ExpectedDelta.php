<?php
declare(strict_types=1);
namespace Packvium\Recommendations;

/**
 * One metric's change from baseline to treatment, averaged over the orders both scenarios
 * succeeded on: an order either arm failed contributes to neither mean.
 */
final readonly class ExpectedDelta
{
    public function __construct(
        public string $metric,
        public float $baselineMean,
        public float $treatmentMean,
    ) {
        if ($metric === '') { throw new \InvalidArgumentException('metric is required'); }
    }

    /** Treatment minus baseline, signed: whether lower is better depends on the axis, which this type does not know. */
    public function delta(): float
    {
        return $this->treatmentMean - $this->baselineMean;
    }
}
