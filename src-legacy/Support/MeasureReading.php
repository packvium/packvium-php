<?php
declare(strict_types=1);
namespace Packvium\Support;

use ArithmeticError;
use InvalidArgumentException;
use Packvium\Support\Internal\MeasureOverflow;
use Packvium\Unit\Length;
use Packvium\Unit\Weight;
use TypeError;
use ValueError;

/**
 * Whether a decoded JSON value reads as a length or weight, judged the way
 * `Length.parse` / `Weight.parse` judge it in the reference.
 *
 * The unit parsers take `int|string|array` and cast an object's `value` to a string, so a
 * float, a nested array or a null would reach them as a `TypeError` or an "Array to string"
 * warning. Everything is normalised here first, so a refusal is always a verdict and never a
 * notice on stdout. O(length of the value's text).
 */
final class MeasureReading
{
    public const READABLE = 'readable';
    public const NEGATIVE = 'negative';
    public const UNREADABLE = 'unreadable';
    /** A measure the reference reads whose tick count is past every engine's integers. */
    public const TOO_LARGE = 'too_large';

    /**
     * @param mixed $value
     * @param class-string<Length>|class-string<Weight> $kind
     * @return self::READABLE|self::NEGATIVE|self::UNREADABLE|self::TOO_LARGE
     */
    public static function verdict($value, string $kind, string $unit): string
    {
        $normalised = self::normalised($value);
        if ($normalised === null) {
            return self::UNREADABLE;
        }
        try {
            $kind::parse($normalised, $unit);
        } catch (InvalidArgumentException $error) {
            if (strpos($error->getMessage(), 'exceeds integer range') !== false) {
                return MeasureOverflow::beyondNativeInteger($normalised, $kind, $unit);
            }
            return strpos($error->getMessage(), 'cannot be negative') !== false ? self::NEGATIVE : self::UNREADABLE;
        } catch (TypeError | ValueError | ArithmeticError $error) {
            return self::UNREADABLE;
        }
        return self::READABLE;
    }

    /**
     * A JSON number past 2^53 - 1 is a whole number to the caller, whether `json_decode` kept it
     * an `int` or made it a float, and its ticks are past the ceiling in every unit a bare
     * number can carry.
     *
     * @param mixed $value
     */
    public static function isWholeBeyondExact($value): bool
    {
        $whole = \is_int($value) || (\is_float($value) && \is_finite($value) && \floor($value) === $value);
        return $whole && \abs($value) > JsonValue::MAX_EXACT_MAGNITUDE;
    }

    /**
     * The ticks of a value `verdict` already found readable, for a rule that compares measures.
     * An unreadable one reaches the parser as null and is refused there as a `TypeError`.
     *
     * @param mixed $value
     * @param class-string<Length>|class-string<Weight> $kind
     */
    public static function ticks($value, string $kind, string $unit): int
    {
        return $kind::parse(self::normalised($value), $unit)->ticks;
    }

    /**
     * The ticks of a fixed placement's coordinate `coordinateVerdict` found readable or too
     * large, at most 2^53. Every container is at most 2^53 - 1 ticks on a side, so admission
     * finds a coordinate past that outside its container, as the reference does with its exact
     * integers (docs/ERRORS.md), and no sum of a position and a side overflows.
     *
     * @param mixed $value
     */
    public static function coordinateTicks($value, string $unit): int
    {
        $beyond = JsonValue::MAX_EXACT_MAGNITUDE + 1;
        return self::coordinateVerdict($value, $unit) === self::TOO_LARGE
            ? $beyond
            : \min(self::ticks($value, Length::class, $unit), $beyond);
    }

    /**
     * `verdict` for a fixed placement's coordinate, where a whole JSON number past 2^53 - 1 is
     * too large whether `json_decode` kept it an `int` or made it a float.
     *
     * @param mixed $value
     * @return self::READABLE|self::NEGATIVE|self::UNREADABLE|self::TOO_LARGE
     */
    public static function coordinateVerdict($value, string $unit): string
    {
        if (self::isWholeBeyondExact($value)) {
            return $value < 0 ? self::NEGATIVE : self::TOO_LARGE;
        }
        return self::verdict($value, Length::class, $unit);
    }

    /** @param class-string<Length>|class-string<Weight> $kind */
    public static function knowsUnit(string $kind, string $unit): bool
    {
        try {
            $kind::multiplier($unit);
        } catch (InvalidArgumentException $error) {
            return false;
        }
        return true;
    }

    /**
     * What the parser can be handed, or null when the reference could not read it either.
     *
     * @param mixed $value
     * @return int|string|array{value:int|string,unit?:string}|null
     */
    private static function normalised($value)
    {
        if (\is_int($value) || \is_string($value)) {
            return $value;
        }
        if (\is_float($value)) {
            // An integral float is the integer JavaScript sends for `100`; a fraction in
            // binary floating point is not the decimal the caller wrote.
            return JsonValue::integer($value);
        }
        if (!JsonValue::isObject($value) || !JsonValue::has($value, 'value')) {
            return null;
        }
        $amount = self::amount(JsonValue::get($value, 'value'));
        if ($amount === null) {
            return null;
        }
        if (!JsonValue::has($value, 'unit')) {
            return ['value' => $amount];
        }
        $unit = JsonValue::get($value, 'unit');
        return \is_string($unit) ? ['value' => $amount, 'unit' => $unit] : null;
    }

    /**
     * An object measure's `value`, which the reference reads through `str()`: a boolean is the
     * integer it is in Python, and a fractional float its shortest decimal text.
     *
     * @param mixed $amount
     * @return int|string|null
     */
    private static function amount($amount)
    {
        if (\is_int($amount) || \is_string($amount)) {
            return $amount;
        }
        if (\is_bool($amount)) {
            return (int) $amount;
        }
        if (\is_float($amount) && \is_finite($amount)) {
            return JsonValue::integer($amount) ?? (string) $amount;
        }
        return null;
    }
}
