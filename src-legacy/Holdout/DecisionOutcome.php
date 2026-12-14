<?php
declare(strict_types=1);
namespace Packvium\Holdout;

use Packvium\Support\PyFormat;

/**
 * What the replay found for one held-out decision, retained rather than summarised: the
 * validator codes behind each arm's verdict and the realised-risk events the baseline actually
 * incurred, sorted.
 */
final class DecisionOutcome
{
    /**
     * @readonly
     * @var string
     */
    public $decisionId;
    /**
     * @var string
     * @readonly
     */
    public $verdict;
    /**
     * @readonly
     * @var bool
     */
    public $baselineValid;
    /**
     * @readonly
     * @var bool
     */
    public $treatmentValid;
    /**
     * @var list<string>
     * @readonly
     */
    public $baselineCodes = [];
    /**
     * @var list<string>
     * @readonly
     */
    public $treatmentCodes = [];
    /**
     * @var list<string>
     * @readonly
     */
    public $baselineRealisedRisk = [];
    /**
     * @param string       $verdict one of the `Verdict` constants
     * @param list<string> $baselineCodes
     * @param list<string> $treatmentCodes
     * @param list<string> $baselineRealisedRisk
     */
    public function __construct(
        string $decisionId,
        string $verdict,
        bool $baselineValid,
        bool $treatmentValid,
        array $baselineCodes = [],
        array $treatmentCodes = [],
        array $baselineRealisedRisk = []
    ) {
        $this->decisionId = $decisionId;
        $this->verdict = $verdict;
        $this->baselineValid = $baselineValid;
        $this->treatmentValid = $treatmentValid;
        $this->baselineCodes = $baselineCodes;
        $this->treatmentCodes = $treatmentCodes;
        $this->baselineRealisedRisk = $baselineRealisedRisk;
        if ($decisionId === '') { throw new \InvalidArgumentException('decision_id is required'); }
        if (!\in_array($verdict, Verdict::ALL, true)) {
            throw new \InvalidArgumentException('unknown verdict ' . PyFormat::stringRepr($verdict));
        }
        if ($verdict === Verdict::IMPROVED && !$treatmentValid) {
            throw new \InvalidArgumentException('a packing the validator rejected can never be recorded as an improvement');
        }
    }
}
