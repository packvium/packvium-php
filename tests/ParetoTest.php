<?php
declare(strict_types=1);

namespace Packvium\Tests;

use Packvium\Pareto\CandidateResult;
use Packvium\Pareto\InconsistentAxesException;
use Packvium\Pareto\NonFiniteMetricException;
use Packvium\Pareto\Pareto;
use Packvium\Pareto\ParetoReportException;
use Packvium\Pareto\ProfileReport;

/**
 * Dominance and the report built from it. Mirrors `packvium-python/tests/test_pareto.py`.
 *
 * The module's one job: never collapse a trade-off into a single number. A result dominates
 * another only when it is no worse on every named axis and strictly better on at least one,
 * and when two results survive that, the report says so instead of picking.
 */
final class ParetoTest extends TestCase
{
    /** Cost is cheaper-is-better, utilisation higher-is-better; both are always stated. */
    private const DIRECTIONS = ['cost' => false, 'utilisation' => true];

    private static function candidate(string $engine, float $cost, float $utilisation, string $profile = 'balanced'): CandidateResult
    {
        return new CandidateResult($profile, $engine, ['cost' => $cost, 'utilisation' => $utilisation]);
    }

    // ------------------------------------------------------------------- dominance

    public static function testBetterOnBothAxesDominates(): void
    {
        self::assertTrue(Pareto::dominates(['cost' => 8.0, 'utilisation' => 0.9], ['cost' => 10.0, 'utilisation' => 0.7], self::DIRECTIONS));
    }

    public static function testWorseOnBothAxesDoesNot(): void
    {
        self::assertFalse(Pareto::dominates(['cost' => 12.0, 'utilisation' => 0.6], ['cost' => 10.0, 'utilisation' => 0.7], self::DIRECTIONS));
    }

    /** Cheaper but sparser: ranking these is a claim about the caller's priorities. */
    public static function testAGenuineTradeOffDominatesInNeitherDirection(): void
    {
        $cheap = ['cost' => 8.0, 'utilisation' => 0.6];
        $dense = ['cost' => 12.0, 'utilisation' => 0.9];
        self::assertFalse(Pareto::dominates($cheap, $dense, self::DIRECTIONS));
        self::assertFalse(Pareto::dominates($dense, $cheap, self::DIRECTIONS));
    }

    public static function testIdenticalMetricsDominateInNeitherDirection(): void
    {
        $same = ['cost' => 10.0, 'utilisation' => 0.8];
        self::assertFalse(Pareto::dominates($same, $same, self::DIRECTIONS));
    }

    public static function testEqualOnOneAxisAndBetterOnTheOtherDominates(): void
    {
        self::assertTrue(Pareto::dominates(['cost' => 10.0, 'utilisation' => 0.9], ['cost' => 10.0, 'utilisation' => 0.8], self::DIRECTIONS));
    }

    /** The same two candidates with `cost` inverted: the map, not the numbers, says which way is better. */
    public static function testDirectionIsReadFromTheMapRatherThanGuessed(): void
    {
        $low = ['cost' => 8.0];
        $high = ['cost' => 12.0];
        self::assertTrue(Pareto::dominates($low, $high, ['cost' => false]));
        self::assertTrue(Pareto::dominates($high, $low, ['cost' => true]));
    }

    public static function testAnAxisMissingFromEitherSideIsRefused(): void
    {
        self::assertThrowsMatching(InconsistentAxesException::class, "missing metric axis/axes: ['utilisation']",
            static fn() => Pareto::dominates(['cost' => 8.0], ['cost' => 10.0, 'utilisation' => 0.7], self::DIRECTIONS));
        self::assertThrowsMatching(InconsistentAxesException::class, 'utilisation',
            static fn() => Pareto::dominates(['cost' => 8.0, 'utilisation' => 0.9], ['cost' => 10.0], self::DIRECTIONS));
    }

    /** Extra metrics are data the caller did not ask to rank on, not an error. */
    public static function testAnAxisAbsentFromTheDirectionMapIsSimplyNotCompared(): void
    {
        self::assertTrue(Pareto::dominates(['cost' => 8.0, 'weight' => 99.0], ['cost' => 10.0, 'weight' => 1.0], ['cost' => false]));
    }

    /** `NaN > x` and `NaN < x` are both false, so an unguarded axis would read as a tie. */
    public static function testANanOnEitherSideIsRefusedRatherThanCountedEqual(): void
    {
        self::assertThrowsMatching(NonFiniteMetricException::class, "left candidate: metric 'cost' is NaN",
            static fn() => Pareto::dominates(['cost' => NAN], ['cost' => 1.0], ['cost' => false]));
        self::assertThrowsMatching(NonFiniteMetricException::class, "right candidate: metric 'cost' is NaN",
            static fn() => Pareto::dominates(['cost' => 1.0], ['cost' => NAN], ['cost' => false]));
    }

    /**
     *, the owner's decision of 2026-12-19: every finite metric is admitted. Replaces 's
     * `testAFloatOutsideTheExactRangeIsRefused`, which pinned the refusal of 2^53, 1e300 and the one-box float.
     */
    public static function testEveryFiniteMetricIsAdmittedAsGiven(): void
    {
        $score = self::oneBoxScore()[1];
        self::assertSame(3628738960000000000, $score);
        foreach ([9007199254740992, -9007199254740992, 9007199254740993, -9007199254740993, $score, $score + 1,
                  \PHP_INT_MAX, \PHP_INT_MIN, 9007199254740992.0, -9007199254740992.0, 1e300, (float) $score,
                  9007199254740991, -9007199254740991, 0.5, INF, -INF] as $value) {
            self::assertSame($value, (new CandidateResult('fast', 'test', ['cost' => $value]))->metrics['cost']);
        }
    }

    /** Replaces `testAnExactIntegerPastTheRangeStaysUsable`'s ordering half and 's mixed refusal. */
    public static function testValuesAreOrderedByExactValueAcrossIntAndFloat(): void
    {
        $lowerIsBetter = ['cost' => false];
        $score = 3628738960000000000;
        foreach ([[9007199254740991, 9007199254740992], [9007199254740992, 9007199254740993],
                  [-9007199254740993, -9007199254740992], [$score, $score + 1],
                  [9007199254740991, $score], [\PHP_INT_MAX - 1, \PHP_INT_MAX], [\PHP_INT_MIN, \PHP_INT_MIN + 1],
                  // An int against a float: the order is the mathematical one, which PHP's own int <=> float rounds away.
                  [9007199254740992.0, 9007199254740993], [-9007199254740993, -9007199254740992.0],
                  [(float) $score, $score + 1], [$score - 1, (float) $score + 1024.0],
                  [\PHP_INT_MAX, 9.2233720368547758E18], [-9.2233720368547758E18 - 2048.0, \PHP_INT_MIN],
                  [2.5, 9007199254740993], [9007199254740993, INF], [-INF, \PHP_INT_MIN], [0.5, 1], [1, 1.5]] as [$smaller, $larger]) {
            self::assertTrue(Pareto::dominates(['cost' => $smaller], ['cost' => $larger], $lowerIsBetter), \var_export([$smaller, $larger], true));
            self::assertFalse(Pareto::dominates(['cost' => $larger], ['cost' => $smaller], $lowerIsBetter));
            self::assertFalse(Pareto::dominates(['cost' => $larger], ['cost' => $larger], $lowerIsBetter));
        }
    }

    /** A float equal to an int ties it; the exact comparison does not invent a difference. */
    public static function testAFloatEqualToAnIntegerTiesIt(): void
    {
        foreach ([[1 << 60, (float) (1 << 60)], [3628738960000000000, 3628738960000000000.0], [5, 5.0], [-(1 << 53), -9007199254740992.0],
                  [0, -0.0], [\PHP_INT_MIN, -9.2233720368547758E18]] as [$integer, $number]) {
            self::assertFalse(Pareto::dominates(['cost' => $integer], ['cost' => $number], ['cost' => false]));
            self::assertFalse(Pareto::dominates(['cost' => $number], ['cost' => $integer], ['cost' => false]));
        }
    }

    /** `PHP_INT_MAX` is below 2^63 as a float, though PHP's own comparison calls them equal. */
    public static function testPhpIntMaxIsBelowTheFloatThatRoundsToIt(): void
    {
        self::assertTrue(Pareto::dominates(['cost' => \PHP_INT_MAX], ['cost' => 9.2233720368547758E18], ['cost' => false]));
        self::assertFalse(Pareto::dominates(['cost' => 9.2233720368547758E18], ['cost' => \PHP_INT_MAX], ['cost' => false]));
        self::assertSame(-1, \Packvium\Support\JsonValue::compareNumbers(\PHP_INT_MAX, 9.2233720368547758E18));
        self::assertSame(1, \Packvium\Support\JsonValue::compareNumbers(9.2233720368547758E18, \PHP_INT_MAX));
        self::assertSame(0, \Packvium\Support\JsonValue::compareNumbers(\PHP_INT_MIN, -9.2233720368547758E18));
    }

    /** The report ranks by exact value, for both directions and across int and float, including `PHP_INT_MIN`. */
    public static function testAReportRanksByExactValue(): void
    {
        $score = 3628738960000000000;
        foreach ([[false, [$score + 1, (float) $score, $score]], [true, [-$score - 1, -(float) $score, -$score]],
                  [true, [\PHP_INT_MIN + 1, -9.2233720368547758E18, \PHP_INT_MIN]]] as [$higher, [$worse, $tieA, $tieB]]) {
            $candidates = [new CandidateResult('p', 'a', ['m' => $worse]),
                new CandidateResult('p', 'b', ['m' => $tieA]), new CandidateResult('p', 'c', ['m' => $tieB])];
            $report = Pareto::generateReport($candidates, ['m' => $higher])[0];
            if ($higher && $worse === \PHP_INT_MIN + 1) {
                self::assertSame(['a'], $report->paretoOptimal);
                continue;
            }
            self::assertSame(['b', 'c'], $report->paretoOptimal);
            self::assertSame(['a'], $report->dominated);
        }
    }

    /** Deliberately allowed: "unpriceable" as an infinite cost gets the answer it means. */
    public static function testInfinitiesCompareAsTheEndsOfTheNumberLine(): void
    {
        self::assertTrue(Pareto::dominates(['cost' => 5.0], ['cost' => INF], ['cost' => false]));
        self::assertFalse(Pareto::dominates(['cost' => INF], ['cost' => 5.0], ['cost' => false]));
        self::assertFalse(Pareto::dominates(['cost' => INF], ['cost' => INF], ['cost' => false]));
    }

    // ---------------------------------------------------------------------- report

    public static function testOneDominantCandidateBecomesTheNamedWinner(): void
    {
        $reports = Pareto::generateReport([self::candidate('python', 10.0, 0.7), self::candidate('php', 8.0, 0.9)], self::DIRECTIONS);
        self::assertCount(1, $reports);
        self::assertSame('php', $reports[0]->winner);
        self::assertSame(['php'], $reports[0]->paretoOptimal);
        self::assertSame(['python'], $reports[0]->dominated);
    }

    public static function testATradeOffLeavesNoWinnerAndListsBoth(): void
    {
        $reports = Pareto::generateReport([self::candidate('python', 8.0, 0.6), self::candidate('php', 12.0, 0.9)], self::DIRECTIONS);
        self::assertNull($reports[0]->winner);
        self::assertSame(['php', 'python'], $reports[0]->paretoOptimal);
        self::assertSame([], $reports[0]->dominated);
    }

    /** Nothing can dominate it; easy to misread as evidence that it beat something. */
    public static function testASingleCandidateIsOptimalByDefault(): void
    {
        $reports = Pareto::generateReport([self::candidate('python', 10.0, 0.7)], self::DIRECTIONS);
        self::assertSame(['python'], $reports[0]->paretoOptimal);
        self::assertSame('python', $reports[0]->winner);
    }

    public static function testThreeCandidatesSplitIntoFrontierAndDominated(): void
    {
        $reports = Pareto::generateReport([
            self::candidate('cheap', 8.0, 0.6),
            self::candidate('dense', 12.0, 0.9),
            self::candidate('worse', 14.0, 0.5),
        ], self::DIRECTIONS);
        self::assertSame(['cheap', 'dense'], $reports[0]->paretoOptimal);
        self::assertSame(['worse'], $reports[0]->dominated);
        self::assertNull($reports[0]->winner);
    }

    public static function testEachProfileGetsItsOwnReportSortedByName(): void
    {
        $reports = Pareto::generateReport([
            self::candidate('python', 10.0, 0.7, 'quality'),
            self::candidate('php', 8.0, 0.9, 'fast'),
        ], self::DIRECTIONS);
        self::assertSame(['fast', 'quality'], array_map(static fn(ProfileReport $report): string => $report->profile, $reports));
    }

    /** Report order cannot depend on input order, or two runs would print differently. */
    public static function testFrontierAndDominatedAreEachSorted(): void
    {
        $forward = Pareto::generateReport([self::candidate('zeta', 8.0, 0.6), self::candidate('alpha', 12.0, 0.9)], self::DIRECTIONS);
        $reverse = Pareto::generateReport([self::candidate('alpha', 12.0, 0.9), self::candidate('zeta', 8.0, 0.6)], self::DIRECTIONS);
        self::assertSame(['alpha', 'zeta'], $forward[0]->paretoOptimal);
        self::assertSame($forward[0]->paretoOptimal, $reverse[0]->paretoOptimal);
    }

    public static function testNoCandidatesProducesNoReports(): void
    {
        self::assertSame([], Pareto::generateReport([], self::DIRECTIONS));
    }

    public static function testTwoResultsForOneEngineInOneProfileAreRefused(): void
    {
        self::assertThrowsMatching(ParetoReportException::class, "profile 'balanced' has more than one result",
            static fn() => Pareto::generateReport([self::candidate('python', 10.0, 0.7), self::candidate('python', 8.0, 0.9)], self::DIRECTIONS));
    }

    /** With no axes there is no dominance, so every candidate would be "optimal". */
    public static function testAnEmptyDirectionMapIsRefused(): void
    {
        self::assertThrowsMatching(\InvalidArgumentException::class, 'at least one metric axis',
            static fn() => Pareto::generateReport([self::candidate('python', 10.0, 0.7)], []));
    }

    /**
     * A candidate missing a compared axis is refused by the comparison that meets it, even after
     * an earlier pair has already settled who dominates whom; one alone has nothing to meet.
     */
    public static function testACandidateMissingAnAxisIsRefusedInAReport(): void
    {
        self::assertThrowsMatching(InconsistentAxesException::class, "missing metric axis/axes: ['utilisation']",
            static fn() => Pareto::generateReport([
                self::candidate('slow', 10.0, 0.7),
                self::candidate('fast', 8.0, 0.9),
                new CandidateResult('balanced', 'partial', ['cost' => 9.0]),
            ], self::DIRECTIONS));
        $alone = Pareto::generateReport([new CandidateResult('balanced', 'partial', ['cost' => 9.0])], self::DIRECTIONS);
        self::assertSame(['partial'], $alone[0]->paretoOptimal);
    }

    /** Measured before the refusal existed: an all-`NaN` candidate came back optimal. */
    public static function testANanCandidateCannotReachTheFrontier(): void
    {
        self::assertThrows(NonFiniteMetricException::class,
            static fn() => Pareto::generateReport([self::candidate('python', 10.0, 0.7), self::candidate('broken', NAN, NAN)], self::DIRECTIONS));
    }

    // --------------------------------------------------------- the report's own guards

    public static function testAWinnerMustBeOnTheFrontier(): void
    {
        self::assertThrowsMatching(\InvalidArgumentException::class, 'must be one of the Pareto-optimal',
            static fn() => new ProfileReport('fast', ['php'], ['python'], 'python'));
    }

    public static function testAWinnerCannotBeNamedWhenTwoSurvive(): void
    {
        self::assertThrowsMatching(\InvalidArgumentException::class, 'exactly one candidate',
            static fn() => new ProfileReport('fast', ['php', 'python'], [], 'php'));
    }

    public static function testNoWinnerAlongsideAFrontierOfTwoIsWellFormed(): void
    {
        self::assertNull((new ProfileReport('fast', ['php', 'python'], []))->winner);
    }

    /**
     * The sorted-vector frontier against the plain pairwise rule, over seeded groups with ties,
     * signed zeros and infinities in one to five axes. Engines are named `'0'..'n'`, numeric
     * strings, so a sort or a key that treated them as numbers would show here.
     */
    public static function testPreparedFrontiersMatchIndependentPairwiseComparison(): void
    {
        // The exact range's own edges: an integral metric past them is refused (D-6).
        $values = [-INF, -9007199254740991, -1, -0.0, 0, 1, 9007199254740991, INF];
        $state = 914;
        $next = static function (int $bound) use (&$state): int {
            // A 31-bit linear congruential generator: deterministic on every PHP build.
            $state = ($state * 1103515245 + 12345) & 0x7fffffff;
            return intdiv($state, 65536) % $bound;
        };
        foreach ([1, 2, 3, 5] as $dimension) {
            for ($scene = 0; $scene < 30; $scene++) {
                $directions = [];
                for ($axis = 0; $axis < $dimension; $axis++) {
                    $directions["axis{$axis}"] = $next(2) === 1;
                }
                $candidates = [];
                for ($index = 0; $index < 2 + $scene * 2; $index++) {
                    $metrics = [];
                    foreach ($directions as $axis => $_) {
                        $metrics[$axis] = $values[$next(count($values))];
                    }
                    $candidates[] = new CandidateResult('p', (string) $index, $metrics);
                }
                $expected = [];
                $dominated = [];
                foreach ($candidates as $candidate) {
                    $beaten = false;
                    foreach ($candidates as $other) {
                        if ($other !== $candidate && Pareto::dominates($other->metrics, $candidate->metrics, $directions)) {
                            $beaten = true;
                        }
                    }
                    if ($beaten) {
                        $dominated[] = $candidate->engine;
                    } else {
                        $expected[] = $candidate->engine;
                    }
                }
                usort($expected, 'strcmp');
                usort($dominated, 'strcmp');
                [$report] = Pareto::generateReport($candidates, $directions);
                self::assertSame($expected, $report->paretoOptimal);
                self::assertSame($dominated, $report->dominated);
                self::assertEquals([$report], Pareto::generateReport(array_reverse($candidates), $directions));
            }
        }
    }

    /**
     * A metric that is not a number is the `InvalidArgumentException` v1.13.0 threw, not a
     * `ParetoReportException` (a `RuntimeException`), so a caller's unchanged catch still handles it. The
     * catch below is the v1.13.0 caller's; it is not widened. The shared diagnostic is a probe's affair.
     */
    public static function testANonNumericMetricStaysAnInvalidArgumentException(): void
    {
        $handled = [];
        try {
            new CandidateResult('fast', 'test', ['cost' => 'bad']);
        } catch (\InvalidArgumentException $error) {
            $handled[] = $error;
        }
        try {
            Pareto::dominates(['cost' => 'bad'], ['cost' => 1.0], ['cost' => false]);
        } catch (\InvalidArgumentException $error) {
            $handled[] = $error;
        }
        try {
            Pareto::dominates(['cost' => 1.0], ['cost' => true], ['cost' => false]);
        } catch (\InvalidArgumentException $error) {
            $handled[] = $error;
        }
        self::assertSame(3, \count($handled), 'the v1.13.0 catch handled each call');
        self::assertSame("test on profile fast: metric 'cost' is not a number", $handled[0]->getMessage());
        self::assertSame("left candidate: metric 'cost' is not a number", $handled[1]->getMessage());
        self::assertSame("right candidate: metric 'cost' is not a number", $handled[2]->getMessage());
        foreach ($handled as $error) {
            self::assertSame(\InvalidArgumentException::class, $error::class);
            self::assertFalse($error instanceof ParetoReportException);
            self::assertFalse($error instanceof \RuntimeException);
        }
    }

    /**: NaN keeps the Pareto hierarchy, apart from the non-number. */
    public static function testNanStaysUnderParetoReportException(): void
    {
        foreach ([NAN] as $value) {
            try {
                new CandidateResult('fast', 'test', ['cost' => $value]);
                self::assertTrue(false, 'refused');
            } catch (NonFiniteMetricException $error) {
                self::assertTrue($error instanceof ParetoReportException);
                self::assertTrue($error instanceof \RuntimeException);
                self::assertFalse($error instanceof \InvalidArgumentException);
            }
        }
    }

    /** A big int beside a non-number: the first axis in code-point order names the refusal. */
    public static function testABigIntegerBesideANonNumberNamesTheNonNumber(): void
    {
        self::assertThrowsMatching(\InvalidArgumentException::class, "metric 'a' is not a number",
            static fn() => new CandidateResult('p', 'e', ['b' => 3628738960000000000, 'a' => 'bad']));
        self::assertThrowsMatching(NonFiniteMetricException::class, "metric 'a' is NaN",
            static fn() => new CandidateResult('p', 'e', ['b' => 'bad', 'a' => NAN]));
    }

    /** With more than one bad axis the refusal names the first in code-point order, whatever order the array was built in. */
    public static function testTheRefusalNamesTheFirstAxisInCodePointOrder(): void
    {
        self::assertThrowsMatching(NonFiniteMetricException::class, "left candidate: metric '10' is NaN",
            static fn() => Pareto::dominates(['b' => NAN, '2' => NAN, '10' => NAN], ['b' => 1, '2' => 1, '10' => 1], ['b' => true]));
    }
}
