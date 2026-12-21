<?php
declare(strict_types=1);

namespace Packvium\Tests;

use Packvium\Config\PackingConfig;
use Packvium\Domain\Container;
use Packvium\Domain\Dimensions;
use Packvium\Domain\Item;
use Packvium\Packer;
use Packvium\Serialization\ArrayCodec;
use Packvium\Serialization\InvalidRequestException;
use Packvium\Support\RequestObjects;
use Packvium\Support\RequestRules;

/**
 * The 1,000,000-unit ceiling, checked at admission and never by expanding units.
 * Mirrors `packvium-python/tests/test_units_ceiling_boundary.py`.
 *
 * Nothing here packs a million units: the admitting tests stop at `RequestRules::check` and
 * `RequestObjects::check`, and the refusing tests run the whole entry point to show the refusal
 * comes before any `Item::instances()`, because a million instances do not fit the memory bound.
 */
final class UnitsCeilingBoundaryTest extends TestCase
{
    private const CEILING = 1_000_000;
    private const REFUSED = ['above_maximum', '/items', 'must hold at most 1000000 units in all'];
    /** What one million instances would cost many times over. */
    private const EXPANSION_FLOOR_BYTES = 64 * 1024 * 1024;

    public static function testATotalAtOrBelowTheCeilingIsAdmittedOnBothPaths(): void
    {
        foreach ([self::CEILING - 1, self::CEILING] as $total) {
            foreach ([1, 2, 3] as $lines) {
                $quantities = self::split($total, $lines);
                RequestRules::check(self::json($quantities));
                RequestObjects::check(self::items($quantities), [Container::create('box', Dimensions::mm(200, 200, 200))],
                    PackingConfig::fast());
            }
        }
        self::assertTrue(true);
    }

    public static function testATotalOnePastTheCeilingIsRefusedOnBothPathsBeforeExpansion(): void
    {
        foreach ([1, 2, 3] as $lines) {
            $quantities = self::split(self::CEILING + 1, $lines);
            $before = \memory_get_peak_usage();
            self::assertRefused(static fn() => ArrayCodec::pack(self::json($quantities)), "json $lines lines");
            self::assertRefused(static fn() => (new Packer(PackingConfig::fast()))->pack(self::items($quantities),
                [Container::create('box', Dimensions::mm(200, 200, 200))]), "objects $lines lines");
            self::assertLessThanOrEqual(self::EXPANSION_FLOOR_BYTES, \memory_get_peak_usage() - $before, "memory $lines lines");
        }
    }

    public static function testTheV1130PairThatWasAdmittedIsRefusedAtItems(): void
    {
        self::assertRefused(static fn() => RequestRules::check(self::json([600_000, 400_001])), 'json');
    }

    public static function testTheScanStopsAtTheFirstRowThatPassesTheCeiling(): void
    {
        // A float or a string after the tipping row would fail a later read; the scan never gets there.
        self::assertRefused(static fn() => RequestRules::totalItemUnits([600_000, 400_001, \PHP_INT_MAX]), 'stops early');
        RequestRules::totalItemUnits([self::CEILING]);
        self::assertTrue(true);
    }

    public static function testTheUnitsCeilingFollowsTheTotalWeightAndPrecedesTheBilledWeight(): void
    {
        $heavy = self::json([600_000, 400_001]);
        $heavy['items'][0]['weight'] = ['value' => '4611686018427387904', 'unit' => 'ticks'];
        $heavy['items'][1]['weight'] = ['value' => '4611686018427387904', 'unit' => 'ticks'];
        try {
            RequestRules::check($heavy);
            self::fail('the total weight was admitted');
        } catch (InvalidRequestException $error) {
            self::assertSame(['above_maximum', '/items'], [$error->reason(), $error->field()]);
            self::assertSame('must weigh at most 9223372036854775807 ticks in all, with the heaviest tare', $error->detail());
        }
        $billed = self::json([600_000, 400_001]);
        $billed['containers'][0]['quantity'] = 1;
        $billed['containers'][0]['inner_dimensions'] = ['length' => '2000', 'width' => '2000', 'height' => '2000'];
        $billed['configuration'] += ['objective' => 'shipping_cost', 'dimensional_weight_divisor' => 1,
            'dimensional_weight_length_unit' => 'mm', 'dimensional_weight_weight_unit' => 'lb'];
        self::assertRefused(static fn() => RequestRules::check($billed), 'units before billed weight');
    }

    private static function assertRefused(callable $call, string $name): void
    {
        try {
            $call();
        } catch (InvalidRequestException $error) {
            self::assertSame(self::REFUSED, [$error->reason(), $error->field(), $error->detail()], $name);
            return;
        }
        self::fail("$name was admitted");
    }

    /** @return list<int> */
    private static function split(int $total, int $lines): array
    {
        $quantities = [];
        for ($line = 0; $line < $lines; $line++) {
            $quantities[] = \intdiv($total, $lines) + ($line < $total % $lines ? 1 : 0);
        }
        return $quantities;
    }

    /**
     * @param list<int> $quantities
     * @return array<string,mixed>
     */
    private static function json(array $quantities): array
    {
        $items = [];
        foreach ($quantities as $index => $quantity) {
            $items[] = ['id' => "cube-$index", 'quantity' => $quantity, 'weight' => '1000',
                'dimensions' => ['length' => '100', 'width' => '100', 'height' => '100']];
        }
        return ['items' => $items,
            'containers' => [['id' => 'box', 'inner_dimensions' => ['length' => '200', 'width' => '200', 'height' => '200']]],
            'configuration' => ['solver_profile' => 'fast']];
    }

    /**
     * @param list<int> $quantities
     * @return list<Item>
     */
    private static function items(array $quantities): array
    {
        return \array_map(static fn(int $quantity, int $index): Item => Item::create("cube-$index",
            Dimensions::mm(100, 100, 100), quantity: $quantity), $quantities, \array_keys($quantities));
    }
}
