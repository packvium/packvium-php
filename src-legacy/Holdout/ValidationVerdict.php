<?php
declare(strict_types=1);
namespace Packvium\Holdout;

/**
 * An independent validator's answer about one packing. It carries no score and no metric: the
 * callback that produces it is never handed one, which is what keeps a learned number from
 * reaching the verdict.
 */
final class ValidationVerdict
{
    /**
     * @readonly
     * @var bool
     */
    public $valid;
    /**
     * @var list<string>
     * @readonly
     */
    public $codes = [];
    /** @param list<string> $codes the rules a rejected packing failed */
    public function __construct(
        bool $valid,
        array $codes = []
    ) {
        $this->valid = $valid;
        $this->codes = $codes;
        if ($valid && $codes !== []) {
            throw new \InvalidArgumentException('a valid verdict cannot carry rejection codes');
        }
        if (!$valid && $codes === []) {
            throw new \InvalidArgumentException('a rejection must say which rules it failed');
        }
    }
}
