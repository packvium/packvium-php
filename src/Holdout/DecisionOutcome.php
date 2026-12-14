<?php
declare(strict_types=1);
namespace Packvium\Holdout;

use Packvium\Support\PyFormat;

/**
 * What the replay found for one held-out decision, retained rather than summarised: the
 * validator codes behind each arm's verdict and the realised-risk events the baseline actually
 * incurred, sorted.
 */
final readonly class DecisionOutcome
{
    /**
     * @param string       $verdict one of the `Verdict` constants
     * @param list<string> $baselineCodes
     * @param list<string> $treatmentCodes
     * @param list<string> $baselineRealisedRisk
     */
    public function __construct(
        public string $decisionId,
        public string $verdict,
        public bool $baselineValid,
        public bool $treatmentValid,
        public array $baselineCodes = [],
        public array $treatmentCodes = [],
        public array $baselineRealisedRisk = [],
    ) {
        if ($decisionId === '') { throw new \InvalidArgumentException('decision_id is required'); }
        if (!\in_array($verdict, Verdict::ALL, true)) {
            throw new \InvalidArgumentException('unknown verdict ' . PyFormat::stringRepr($verdict));
        }
        if ($verdict === Verdict::IMPROVED && !$treatmentValid) {
            throw new \InvalidArgumentException('a packing the validator rejected can never be recorded as an improvement');
        }
    }
}
