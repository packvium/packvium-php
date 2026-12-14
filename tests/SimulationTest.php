<?php
declare(strict_types=1);

namespace Packvium\Tests;

use Packvium\Pareto\ProfileReport;
use Packvium\Simulation\MismatchedOrderCorpusException;
use Packvium\Simulation\OrderRunResult;
use Packvium\Simulation\ScenarioException;
use Packvium\Simulation\ScenarioResult;
use Packvium\Simulation\ScenarioVersionPin;
use Packvium\Simulation\Simulation;

/**
 * Scenario runs and the order-by-order comparison built from them. Mirrors
 * `packvium-python/tests/test_simulation.py`.
 *
 * A scenario is compared per order, never as a blended delta: an aggregate would hide which
 * orders improved and which paid for it, which is what a caller needs before publishing.
 */
final class SimulationTest extends TestCase
{
    private const DIRECTIONS = ['cost' => false, 'utilisation' => true];

    private static function pin(): ScenarioVersionPin
    {
        return new ScenarioVersionPin(1);
    }

    /**
     * An evaluator replaying a table; null means the arm could not pack that order.
     *
     * @param array<string,?array{0:float,1:float}> $byOrder
     */
    private static function arm(array $byOrder): \Closure
    {
        return static function (string $orderId, ScenarioVersionPin $pin) use ($byOrder): OrderRunResult {
            $measured = $byOrder[$orderId];
            if ($measured === null) {
                return new OrderRunResult($orderId, false, [], 'no carton fits');
            }
            return new OrderRunResult($orderId, true, ['cost' => $measured[0], 'utilisation' => $measured[1]]);
        };
    }

    private static function succeeded(string $orderId): OrderRunResult
    {
        return new OrderRunResult($orderId, true, ['cost' => 1.0]);
    }

    // ---------------------------------------------------------------- running one

    public static function testEveryOrderIsEvaluatedInTheGivenSequence(): void
    {
        $seen = [];
        $result = Simulation::runScenario('s', self::pin(), ['b', 'a', 'c'], static function (string $orderId) use (&$seen): OrderRunResult {
            $seen[] = $orderId;
            return self::succeeded($orderId);
        });
        self::assertSame(['b', 'a', 'c'], $seen);
        self::assertSame(['b', 'a', 'c'], $result->orderIds);
    }

    /** A scenario replays from stored versions, so the pin is what the evaluator resolves against. */
    public static function testThePinReachesTheEvaluatorUnchanged(): void
    {
        $pin = self::pin();
        $seen = [];
        Simulation::runScenario('s', $pin, ['a'], static function (string $orderId, ScenarioVersionPin $versionPin) use (&$seen): OrderRunResult {
            $seen[] = $versionPin;
            return self::succeeded($orderId);
        });
        self::assertSame([$pin], $seen);
    }

    /** Reproducibility is this function's own determinism, not a separate mechanism. */
    public static function testTheSameArgumentsReproduceAnEqualResult(): void
    {
        $first = Simulation::runScenario('s', self::pin(), ['a', 'b'], self::arm(['a' => [10.0, 0.7], 'b' => [12.0, 0.8]]));
        $second = Simulation::runScenario('s', self::pin(), ['a', 'b'], self::arm(['a' => [10.0, 0.7], 'b' => [12.0, 0.8]]));
        self::assertEquals($first, $second);
        self::assertSame(serialize($first), serialize($second));
    }

    public static function testAFailedOrderIsCarriedRatherThanDropped(): void
    {
        $result = Simulation::runScenario('s', self::pin(), ['a', 'b'], self::arm(['a' => [10.0, 0.7], 'b' => null]));
        self::assertSame([true, false], array_map(static fn(OrderRunResult $run): bool => $run->succeeded, $result->runs));
        self::assertSame('no carton fits', $result->runs[1]->failureReason);
    }

    public static function testMetricsAreReadOnlyOnceTheRunExists(): void
    {
        $run = self::succeeded('a');
        self::assertThrows(\Error::class, static function () use ($run): void {
            $run->metrics['cost'] = 2.0;
        });
        self::assertSame(1.0, $run->metrics['cost']);
    }

    // -------------------------------------------------------- a run guards its claims

    /** "It worked" with nothing measured is not a comparable result. */
    public static function testASucceededRunMustReportAMetric(): void
    {
        self::assertThrowsMatching(\InvalidArgumentException::class, 'at least one metric',
            static fn() => new OrderRunResult('a', true, []));
    }

    public static function testAFailedRunMustSayWhy(): void
    {
        self::assertThrowsMatching(\InvalidArgumentException::class, 'failure_reason',
            static fn() => new OrderRunResult('a', false));
    }

    /**
     * Stricter than the Pareto report, which accepts infinities: a measured infinite cost is a
     * broken evaluator, not a caller's encoding of "unpriceable". Python's three parametrised
     * values, one case each.
     */
    public static function testANonFiniteMetricIsRefusedAtTheRun(): void
    {
        foreach ([NAN, INF, -INF] as $value) {
            self::assertThrowsMatching(\InvalidArgumentException::class, 'finite',
                static fn() => new OrderRunResult('a', true, ['cost' => $value]));
        }
    }

    /** PHP's `true` is not an `int`, but the run still refuses it rather than coercing it. */
    public static function testABooleanIsNotAMetric(): void
    {
        self::assertThrowsMatching(\InvalidArgumentException::class, 'finite',
            static fn() => new OrderRunResult('a', true, ['cost' => true]));
    }

    // ------------------------------------------------------ comparing two scenarios

    /**
     * @param array<string,?array{0:float,1:float}> $baseline
     * @param array<string,?array{0:float,1:float}> $treatment
     * @param list<string> $orders
     * @return array<string,ProfileReport>
     */
    private static function compare(array $baseline, array $treatment, array $orders = ['a', 'b']): array
    {
        $reports = Simulation::compareScenarios(
            Simulation::runScenario('base', self::pin(), $orders, self::arm($baseline)),
            Simulation::runScenario('treat', self::pin(), $orders, self::arm($treatment)),
            self::DIRECTIONS,
        );
        $byProfile = [];
        foreach ($reports as $report) {
            $byProfile[$report->profile] = $report;
        }
        return $byProfile;
    }

    public static function testOneReportPerOrder(): void
    {
        $reports = self::compare(['a' => [10.0, 0.7], 'b' => [12.0, 0.8]], ['a' => [8.0, 0.9], 'b' => [11.0, 0.85]]);
        self::assertSame(['a', 'b'], array_keys($reports));
    }

    public static function testADominantArmIsNamedPerOrder(): void
    {
        $reports = self::compare(['a' => [10.0, 0.7], 'b' => [12.0, 0.8]], ['a' => [8.0, 0.9], 'b' => [14.0, 0.6]]);
        self::assertSame('treatment', $reports['a']->winner);
        self::assertSame('baseline', $reports['b']->winner);
    }

    /** Order `b` trades cost for density, and no single number can report that without deciding it. */
    public static function testARealTradeOffOnOneOrderLeavesThatOrderWithoutAWinner(): void
    {
        $reports = self::compare(['a' => [10.0, 0.7], 'b' => [12.0, 0.8]], ['a' => [8.0, 0.9], 'b' => [14.0, 0.9]]);
        self::assertSame('treatment', $reports['a']->winner);
        self::assertNull($reports['b']->winner);
        self::assertSame(['baseline', 'treatment'], $reports['b']->paretoOptimal);
    }

    public static function testAnOrderOnlyOneArmCouldPackReportsThatArmAlone(): void
    {
        $reports = self::compare(['a' => [10.0, 0.7], 'b' => [12.0, 0.8]], ['a' => [8.0, 0.9], 'b' => null]);
        self::assertSame(['baseline'], $reports['b']->paretoOptimal);
        // Named winner, and not a win: there was only one candidate to be optimal.
        self::assertSame('baseline', $reports['b']->winner);
    }

    public static function testAnOrderNeitherArmCouldPackProducesNoReport(): void
    {
        $reports = self::compare(['a' => [10.0, 0.7], 'b' => null], ['a' => [8.0, 0.9], 'b' => null]);
        self::assertSame(['a'], array_keys($reports));
    }

    /** The overlap would let cohort mix manufacture a difference neither arm produced. */
    public static function testTwoDifferentCorporaAreRefusedRatherThanIntersected(): void
    {
        $base = Simulation::runScenario('base', self::pin(), ['a', 'b'], self::arm(['a' => [10.0, 0.7], 'b' => [12.0, 0.8]]));
        $treat = Simulation::runScenario('treat', self::pin(), ['a', 'c'], self::arm(['a' => [8.0, 0.9], 'c' => [9.0, 0.9]]));
        self::assertThrowsMatching(MismatchedOrderCorpusException::class, 'identical order corpus',
            static fn() => Simulation::compareScenarios($base, $treat, self::DIRECTIONS));
    }

    public static function testTheSameOrdersInADifferentSequenceAreRefused(): void
    {
        $base = Simulation::runScenario('base', self::pin(), ['a', 'b'], self::arm(['a' => [10.0, 0.7], 'b' => [12.0, 0.8]]));
        $treat = Simulation::runScenario('treat', self::pin(), ['b', 'a'], self::arm(['a' => [8.0, 0.9], 'b' => [11.0, 0.9]]));
        self::assertThrows(MismatchedOrderCorpusException::class,
            static fn() => Simulation::compareScenarios($base, $treat, self::DIRECTIONS));
    }

    /** That is the point of a comparison: one pin per arm, the same orders. */
    public static function testTheArmsMayBePinnedToDifferentCatalogVersions(): void
    {
        $base = Simulation::runScenario('base', self::pin(), ['a'], self::arm(['a' => [10.0, 0.7]]));
        $treat = new ScenarioResult('treat', new ScenarioVersionPin(2), ['a'],
            [new OrderRunResult('a', true, ['cost' => 8.0, 'utilisation' => 0.9])]);
        self::assertSame('treatment', Simulation::compareScenarios($base, $treat, self::DIRECTIONS)[0]->winner);
    }

    // ---------------------------------------------------- a scenario's own confidence

    private static function mixed(): ScenarioResult
    {
        return Simulation::runScenario('s', self::pin(), ['a', 'b', 'c', 'd'],
            self::arm(['a' => [10.0, 0.7], 'b' => null, 'c' => [12.0, 0.8], 'd' => [9.0, 0.9]]));
    }

    public static function testTheCountsPartitionTheRuns(): void
    {
        $result = self::mixed();
        self::assertSame([3, 1], [$result->succeededCount(), $result->failedCount()]);
        self::assertSame(count($result->runs), $result->succeededCount() + $result->failedCount());
    }

    public static function testConfidenceIsTheUsableShare(): void
    {
        self::assertSame(0.75, self::mixed()->confidence());
    }

    public static function testAWhollySuccessfulScenarioHasFullConfidence(): void
    {
        $result = Simulation::runScenario('s', self::pin(), ['a'], self::arm(['a' => [10.0, 0.7]]));
        self::assertSame(1.0, $result->confidence());
        self::assertSame(0, $result->failedCount());
    }

    public static function testAWhollyFailedScenarioHasNoConfidence(): void
    {
        $result = Simulation::runScenario('s', self::pin(), ['a'], self::arm(['a' => null]));
        self::assertSame(0.0, $result->confidence());
        self::assertSame(0, $result->succeededCount());
    }

    // --------------------------------------------------------- one order's raw run

    public static function testTheRunForAKnownOrderComesBack(): void
    {
        $result = Simulation::runScenario('s', self::pin(), ['a', 'b'], self::arm(['a' => [10.0, 0.7], 'b' => [12.0, 0.8]]));
        self::assertSame(12.0, $result->rawArtifact('b')->metrics['cost']);
    }

    /** Returning null would push the mistake downstream into a metrics lookup. */
    public static function testAnUnknownOrderIsRefusedByName(): void
    {
        $result = Simulation::runScenario('s', self::pin(), ['a'], self::arm(['a' => [10.0, 0.7]]));
        self::assertThrowsMatching(ScenarioException::class, "no run recorded for order 'zzz'",
            static fn() => $result->rawArtifact('zzz'));
    }
}
