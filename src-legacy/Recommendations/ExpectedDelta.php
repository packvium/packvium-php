<?php
declare(strict_types=1);
namespace Packvium\Recommendations;

/**
 * One metric's change from baseline to treatment, averaged over the orders both scenarios
 * succeeded on: an order either arm failed contributes to neither mean.
 */
final class ExpectedDelta
{
    /**
     * @readonly
     * @var string
     */
    public $metric;
    /**
     * @readonly
     * @var float
     */
    public $baselineMean;
    /**
     * @readonly
     * @var float
     */
    public $treatmentMean;
    public function __construct(
        string $metric,
        float $baselineMean,
        float $treatmentMean
    ) {
        $this->metric = $metric;
        $this->baselineMean = $baselineMean;
        $this->treatmentMean = $treatmentMean;
        if ($metric === '') { throw new \InvalidArgumentException('metric is required'); }
    }

    /** Treatment minus baseline, signed: whether lower is better depends on the axis, which this type does not know. */
    public function delta(): float
    {
        return $this->treatmentMean - $this->baselineMean;
    }
}
