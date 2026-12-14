<?php
declare(strict_types=1);
namespace Packvium\Holdout;

/**
 * What a replay found for one held-out decision: Python's four module constants. Strings
 * rather than a PHP enum, so a decision prints and compares as the same word in every engine.
 */
final class Verdict
{
    public const IMPROVED = 'improved';
    public const REGRESSED = 'regressed';
    public const TRADED_OFF = 'traded_off';
    public const UNPACKABLE = 'unpackable';

    /** @var list<string> */
    public const ALL = [self::IMPROVED, self::REGRESSED, self::TRADED_OFF, self::UNPACKABLE];
}
