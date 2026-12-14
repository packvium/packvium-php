<?php
declare(strict_types=1);
namespace Packvium\Pareto;

use Packvium\Support\PyFormat;

/**
 * A Pareto report over results, one per profile. `packvium.pareto` is the reference.
 *
 * A single blended score hides the trade-off: a number that folds cost and utilisation
 * together can name a "winner" that is worse on the one axis a caller cares about. This never
 * computes one. A result dominates another only if it is no worse on every named axis and
 * strictly better on at least one; a profile's report is the set nothing dominates. When
 * exactly one result survives it is the named winner; when several do, the report says so and
 * names none.
 *
 * Report generation only: candidates arrive already validated by the caller, and the metrics
 * are the caller's. Identifiers are sorted by code point (`strcmp` over UTF-8), never by PHP's
 * default `sort()`, which compares numeric strings as numbers.
 */
final class Pareto
{
    /**
     * Whether `$a` dominates `$b` on the axes `$higherIsBetter` names. O(k) for k axes.
     *
     * @param array<string,int|float> $a
     * @param array<string,int|float> $b
     * @param array<string,bool>      $higherIsBetter
     * @throws InconsistentAxesException when either side is missing a named axis
     * @throws NonFiniteMetricException  when either side carries a `NaN`
     */
    public static function dominates(array $a, array $b, array $higherIsBetter): bool
    {
        $missing = \array_merge(
            \array_keys(\array_diff_key($higherIsBetter, $a)),
            \array_keys(\array_diff_key($higherIsBetter, $b)),
        );
        if ($missing !== []) {
            throw new InconsistentAxesException('missing metric axis/axes: ' . self::reprList($missing));
        }
        // Public and handed bare arrays, so it cannot rely on CandidateResult having checked them.
        MetricGuard::refuseNan($a, 'left candidate');
        MetricGuard::refuseNan($b, 'right candidate');
        $atLeastAsGood = true;
        $strictlyBetter = false;
        foreach ($higherIsBetter as $axis => $higherWins) {
            $left = $a[$axis];
            $right = $b[$axis];
            if ($higherWins ? $left < $right : $left > $right) {
                $atLeastAsGood = false;
            }
            if ($higherWins ? $left > $right : $left < $right) {
                $strictlyBetter = true;
            }
        }
        return $atLeastAsGood && $strictlyBetter;
    }

    /**
     * One report per distinct profile, sorted by profile. `$higherIsBetter` names every axis
     * compared and has no default direction, since guessing one would invert the report.
     *
     * O(c log c) per profile for two axes, O(c^2 * k) otherwise, for c candidates and k axes.
     *
     * @param list<CandidateResult> $candidates
     * @param array<string,bool>    $higherIsBetter
     * @return list<ProfileReport>
     */
    public static function generateReport(array $candidates, array $higherIsBetter): array
    {
        if ($higherIsBetter === []) {
            throw new \InvalidArgumentException('higher_is_better must name at least one metric axis');
        }
        /** @var array<string,list<CandidateResult>> $byProfile */
        $byProfile = [];
        foreach ($candidates as $candidate) {
            $byProfile[$candidate->profile][] = $candidate;
        }
        $profiles = \array_map('strval', \array_keys($byProfile));
        \usort($profiles, 'strcmp');

        $reports = [];
        foreach ($profiles as $profile) {
            $group = $byProfile[$profile];
            $engines = [];
            foreach ($group as $candidate) {
                if (isset($engines[$candidate->engine])) {
                    throw new ParetoReportException('profile ' . PyFormat::stringRepr($profile)
                        . ' has more than one result for the same engine');
                }
                $engines[$candidate->engine] = true;
            }
            [$optimal, $dominated] = self::frontier($group, $higherIsBetter);
            $winner = \count($optimal) === 1 ? $optimal[0] : null;
            $reports[] = new ProfileReport($profile, $optimal, $dominated, $winner);
        }
        return $reports;
    }

    /**
     * @param list<CandidateResult> $candidates
     * @param array<string,bool>    $higherIsBetter
     * @return array{0:list<string>,1:list<string>}
     */
    private static function frontier(array $candidates, array $higherIsBetter): array
    {
        if (\count($candidates) < 2) {
            return [[$candidates[0]->engine], []];
        }
        if (self::firstMissingAnAxis($candidates, $higherIsBetter) !== null) {
            // Python's pairwise scan, run only for its refusal: the candidate missing an axis
            // meets every other one in its own turn, so the scan always reaches a comparison
            // that refuses -- the same comparison, naming the same axes. O(c^2 * k).
            foreach ($candidates as $index => $candidate) {
                foreach ($candidates as $otherIndex => $other) {
                    if ($otherIndex !== $index && self::dominates($other->metrics, $candidate->metrics, $higherIsBetter)) {
                        break;
                    }
                }
            }
        }
        $vectors = [];
        foreach ($candidates as $candidate) {
            $vector = [];
            foreach ($higherIsBetter as $axis => $higher) {
                $vector[] = $higher ? -$candidate->metrics[$axis] : $candidate->metrics[$axis];
            }
            $vectors[] = $vector;
        }
        $optimal = \count($higherIsBetter) === 2 ? self::twoAxisFrontier($vectors) : self::vectorFrontier($vectors);
        $onFrontier = [];
        $dominated = [];
        foreach ($candidates as $index => $candidate) {
            if (isset($optimal[$index])) {
                $onFrontier[] = $candidate->engine;
            } else {
                $dominated[] = $candidate->engine;
            }
        }
        return [self::sorted($onFrontier), self::sorted($dominated)];
    }

    /**
     * The first candidate missing an axis `$higherIsBetter` names, or null. O(c * k).
     *
     * @param list<CandidateResult> $candidates
     * @param array<string,bool>    $higherIsBetter
     */
    private static function firstMissingAnAxis(array $candidates, array $higherIsBetter): ?int
    {
        foreach ($candidates as $index => $candidate) {
            if (\array_diff_key($higherIsBetter, $candidate->metrics) !== []) {
                return $index;
            }
        }
        return null;
    }

    /**
     * O(c^2 * k): a vector survives unless another, different one is no larger on every axis.
     *
     * @param list<list<int|float>> $vectors
     * @return array<int,true> the surviving indices
     */
    private static function vectorFrontier(array $vectors): array
    {
        $optimal = [];
        foreach ($vectors as $index => $vector) {
            $dominated = false;
            foreach ($vectors as $other) {
                if (self::compareVectors($other, $vector) !== 0 && self::noLarger($other, $vector)) {
                    $dominated = true;
                    break;
                }
            }
            if (!$dominated) {
                $optimal[$index] = true;
            }
        }
        return $optimal;
    }

    /**
     * O(c log c): sort by the first axis, then one sweep keeps each run of equal first values
     * whose least second value beats everything before it.
     *
     * @param list<list<int|float>> $vectors
     * @return array<int,true> the surviving indices
     */
    private static function twoAxisFrontier(array $vectors): array
    {
        $order = \array_keys($vectors);
        // Equal vectors are interchangeable here, so the order among them cannot change the answer.
        \usort($order, static function (int $left, int $right) use ($vectors): int {
            return self::compareVectors($vectors[$left], $vectors[$right]);
        });
        $optimal = [];
        $bestY = null;
        $count = \count($order);
        $position = 0;
        while ($position < $count) {
            [$x, $y] = $vectors[$order[$position]];
            $survives = $bestY === null || $y < $bestY;
            $end = $position;
            while ($end < $count && $vectors[$order[$end]][0] == $x) {
                if ($survives && $vectors[$order[$end]][1] == $y) {
                    $optimal[$order[$end]] = true;
                }
                $end++;
            }
            if ($survives) {
                $bestY = $y;
            }
            $position = $end;
        }
        return $optimal;
    }

    /**
     * Lexicographic, by value: `-0.0` equals `0`, as in Python's tuple comparison.
     *
     * @param list<int|float> $left
     * @param list<int|float> $right
     */
    private static function compareVectors(array $left, array $right): int
    {
        foreach ($left as $index => $value) {
            if ($value < $right[$index]) { return -1; }
            if ($value > $right[$index]) { return 1; }
        }
        return 0;
    }

    /**
     * @param list<int|float> $left
     * @param list<int|float> $right
     */
    private static function noLarger(array $left, array $right): bool
    {
        foreach ($left as $index => $value) {
            if ($value > $right[$index]) { return false; }
        }
        return true;
    }

    /**
     * Sorted by code point, which is UTF-8 byte order.
     *
     * @param list<string> $names
     * @return list<string>
     */
    private static function sorted(array $names): array
    {
        \usort($names, 'strcmp');
        return $names;
    }

    /**
     * Python's `repr(sorted(names))`.
     *
     * @param list<array-key> $names
     */
    private static function reprList(array $names): string
    {
        $names = \array_values(\array_unique(\array_map('strval', $names)));
        \usort($names, 'strcmp');
        return PyFormat::listOf(\array_map([PyFormat::class, 'stringRepr'], $names));
    }
}
