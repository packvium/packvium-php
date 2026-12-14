<?php
declare(strict_types=1);
namespace Packvium\Pareto;

/** One engine's result on one profile, already validated by the caller. */
final class CandidateResult
{
    /**
     * @readonly
     * @var string
     */
    public $profile;
    /**
     * @readonly
     * @var string
     */
    public $engine;
    /**
     * @var array<string, int|float>
     * @readonly
     */
    public $metrics;
    /** @param array<string,int|float> $metrics */
    public function __construct(
        string $profile,
        string $engine,
        array $metrics
    ) {
        $this->profile = $profile;
        $this->engine = $engine;
        $this->metrics = $metrics;
        if ($profile === '') { throw new \InvalidArgumentException('profile is required'); }
        if ($engine === '') { throw new \InvalidArgumentException('engine is required'); }
        if ($metrics === []) { throw new \InvalidArgumentException('metrics cannot be empty'); }
        // At construction rather than at comparison: an invalid candidate then cannot exist,
        // so the frontier inherits the guarantee without paying for it once per pair.
        MetricGuard::refuseNan($metrics, "{$engine} on profile {$profile}");
    }
}
