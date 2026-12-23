<?php
declare(strict_types=1);

namespace Packvium\Tests;

use Packvium\Support\MeasureReading;
use Packvium\Unit\Length;
use Packvium\Unit\Weight;

/**
 * A measure past a native int is read exactly, to tell a negative one from one past the
 * admission ceiling. Python reads every one of these without overflowing; each verdict here is
 * the one its request check gives.
 */
final class MeasureReadingTest extends TestCase
{
    private const VAST = '10000000000000000000000000000000000000000';

    public static function testAVastLengthIsPastTheCeilingAndANegativeOneIsNegative(): void
    {
        self::assertSame(MeasureReading::TOO_LARGE, MeasureReading::verdict(self::VAST, Length::class, 'mm'));
        self::assertSame(MeasureReading::NEGATIVE, MeasureReading::verdict('-' . self::VAST, Length::class, 'mm'));
        self::assertSame(MeasureReading::NEGATIVE, MeasureReading::verdict('-' . self::VAST, Weight::class, 'g'));
    }

    public static function testAMixedFractionWhoseWholePartIsTheSmallestIntIsNegative(): void
    {
        // abs(PHP_INT_MIN) is a float equal to PHP_INT_MAX: it once passed the range check and
        // failed later as a type error, read as unreadable where Python says negative.
        foreach (['-9223372036854775808 0/1', '-9223372036854775808 1/2'] as $text) {
            self::assertSame(MeasureReading::NEGATIVE, MeasureReading::verdict($text, Length::class, 'ticks'), $text);
            self::assertSame(MeasureReading::NEGATIVE, MeasureReading::verdict($text, Weight::class, 'g'), $text);
        }
    }

    public static function testEverySpellingOfAVastLengthIsReadExactly(): void
    {
        foreach (['100000000000000000000 1/2', '922337203685477.5808', self::VAST . '/3', self::VAST . ' cm', self::VAST . 'ticks'] as $text) {
            self::assertSame(MeasureReading::TOO_LARGE, MeasureReading::verdict($text, Length::class, 'mm'), $text);
        }
        self::assertSame(MeasureReading::TOO_LARGE, MeasureReading::verdict(['value' => self::VAST, 'unit' => 'ticks'], Length::class, 'mm'));
        // Its numerator fits `int`, but 922337203685477.5807 mm is 1.47e19 ticks; it once read
        // as readable only because the exact path was handed the cancelled multiplier.
        self::assertSame(MeasureReading::TOO_LARGE, MeasureReading::verdict('922337203685477.5807', Length::class, 'mm'));
        self::assertSame(MeasureReading::READABLE, MeasureReading::verdict('562949953421.3119', Length::class, 'mm'));
    }

    public static function testAVastNumberInAnotherSpellingIsUnreadableNotPastTheCeiling(): void
    {
        foreach ([self::VAST . ' furlongs', '1e' . self::VAST] as $text) {
            self::assertSame(MeasureReading::UNREADABLE, MeasureReading::verdict($text, Length::class, 'mm'), $text);
        }
    }

    public static function testAVanishingFractionIsNotPastTheCeiling(): void
    {
        foreach (['1/' . self::VAST, '0/' . self::VAST, '1/' . self::VAST . ' m', '-1/' . self::VAST] as $text) {
            self::assertSame(MeasureReading::READABLE, MeasureReading::verdict($text, Length::class, 'mm'), $text);
        }
        self::assertSame(MeasureReading::UNREADABLE, MeasureReading::verdict(self::VAST . '/0', Length::class, 'mm'));
        // A zero with more fraction digits than the grammar allows is not a measure, as in Python.
        self::assertSame(MeasureReading::UNREADABLE, MeasureReading::verdict('0.' . \str_repeat('0', 26), Length::class, 'mm'));
        self::assertSame(MeasureReading::NEGATIVE, MeasureReading::verdict('-' . self::VAST . '/3', Length::class, 'mm'));
    }

    public static function testAWholeNumberPastTheLargestExactIntegerIsWholeHoweverItWasDecoded(): void
    {
        self::assertTrue(MeasureReading::isWholeBeyondExact(9_007_199_254_740_992));
        self::assertTrue(MeasureReading::isWholeBeyondExact(1e20));
        self::assertTrue(MeasureReading::isWholeBeyondExact(-1e20));
        self::assertFalse(MeasureReading::isWholeBeyondExact(9_007_199_254_740_991));
        self::assertFalse(MeasureReading::isWholeBeyondExact('100000000000000000000'));
        self::assertFalse(MeasureReading::isWholeBeyondExact(1.5));
        self::assertFalse(MeasureReading::isWholeBeyondExact(\INF));
    }

    public static function testTheMeasureGrammarIsTheReferences(): void
    {
        // K1: optional sign, ASCII digits, a point only with digits on both sides, a fraction or
        // a mixed fraction, at most 18 fractional digits, and a unit in any case.
        $readable = ['100', '100.0', '0.5', '+5', '1/2', '1 1/2', '1.' . \str_repeat('1', 18), '1.5 MM', '1.5 Cm', '5 '];
        foreach ($readable as $text) {
            self::assertSame(MeasureReading::READABLE, MeasureReading::verdict($text, Length::class, 'mm'), $text);
        }
        $unreadable = ['100.', '.5', '0x64', '1e2', '1_0', '1/0', '- 5', '1.5/2', '1 -1/2', '1.' . \str_repeat('1', 19)];
        foreach ($unreadable as $text) {
            self::assertSame(MeasureReading::UNREADABLE, MeasureReading::verdict($text, Length::class, 'mm'), $text);
        }
        self::assertSame(MeasureReading::NEGATIVE, MeasureReading::verdict('-5', Length::class, 'mm'));
        foreach (['1 g', '1 G', '1 kg', '1 KG', '1 lb', '1 LB'] as $text) {
            self::assertSame(MeasureReading::READABLE, MeasureReading::verdict($text, Weight::class, 'g'), $text);
        }
        self::assertSame(MeasureReading::UNREADABLE, MeasureReading::verdict('1 gg', Weight::class, 'g'));
    }

    public static function testABooleanAmountIsTheIntegerItIsInTheReference(): void
    {
        self::assertSame(MeasureReading::ticks(1, Length::class, 'mm'), MeasureReading::ticks(['value' => true], Length::class, 'mm'));
    }
}
