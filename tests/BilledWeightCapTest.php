<?php
declare(strict_types=1);

namespace Packvium\Tests;

use Packvium\Config\PackingConfig;
use Packvium\Config\SolverProfile;
use Packvium\Domain\Container;
use Packvium\Domain\Dimensions;
use Packvium\Domain\Item;
use Packvium\Packer;
use Packvium\Serialization\ArrayCodec;
use Packvium\Serialization\InvalidRequestException;
use Packvium\Support\RequestRules;

/**
 * `max_containers` caps the boxes the billed-weight ceiling charges. Mirrors
 * `packvium-python/tests/test_billed_weight_cap.py`.
 *
 * Three 1,000 mm boxes bill past 2^63 - 1 weight ticks together (divisor 1, in mm and lb). Only
 * as many boxes as `max_containers` can open, so the charge is that many of the dearest boxes.
 * Every case is one request as objects and as JSON; both paths must agree.
 */
final class BilledWeightCapTest extends TestCase
{
    private const BILLED = ['above_maximum', '/containers',
        'must bill at most 9223372036854775807 weight ticks in all across the containers the items can open'];
    private const UNLIMITED = -1;

    public static function testALimitBelowTheBoxesTheStockCouldOpenIsAdmittedOnBothPaths(): void
    {
        foreach ([1, 2] as $limit) {
            foreach (['shipping_cost', 'lowest_landed_cost'] as $objective) {
                RequestRules::check(self::json([[1000, 3]], $objective, $limit));
                $result = ArrayCodec::pack(self::json([[1000, 3]], $objective, $limit));
                self::assertSame(1, \count($result['containers']), "$objective at $limit");
            }
            self::objects([[1000, 3]], 'shipping_cost', $limit)();
        }
        $one = ArrayCodec::pack(self::json([[1000, 3]], 'shipping_cost', 1));
        self::assertSame('3628738960000000000', (string) $one['score'][1]);
    }

    public static function testALimitThatLetsThreeBoxesOpenIsStillRefusedOnBothPaths(): void
    {
        foreach (['shipping_cost', 'lowest_landed_cost'] as $objective) {
            foreach ([3, 5, null] as $limit) {
                self::assertRefused(self::json([[1000, 3]], $objective, $limit), "json $objective $limit");
                self::assertRefused(self::objects([[1000, 3]], $objective, $limit), "objects $objective $limit");
            }
        }
    }

    public static function testUnlimitedStockIsChargedOnlyUpToTheLimit(): void
    {
        RequestRules::check(self::json([[1000, self::UNLIMITED]], 'shipping_cost', 1));
        self::objects([[1000, self::UNLIMITED]], 'shipping_cost', 1)();
        foreach ([3, null] as $limit) {
            self::assertRefused(self::json([[1000, self::UNLIMITED]], 'shipping_cost', $limit), "json $limit");
            self::assertRefused(self::objects([[1000, self::UNLIMITED]], 'shipping_cost', $limit), "objects $limit");
        }
    }

    public static function testTheDearestTypesAreChargedFirstWhateverTheCatalogueOrder(): void
    {
        foreach ([[[1300, 1], [1000, 3]], [[1000, 3], [1300, 1]]] as $order) {
            RequestRules::check(self::json($order, 'shipping_cost', 1));
            self::objects($order, 'shipping_cost', 1)();
            self::assertRefused(self::json($order, 'shipping_cost', 2), 'json two');
            self::assertRefused(self::objects($order, 'shipping_cost', 2), 'objects two');
        }
        self::assertRefused(self::json([[1000, 3], [2000, 1]], 'shipping_cost', 1), 'dearest listed last');
        self::assertRefused(self::json([[2000, 3]], 'shipping_cost', 1), 'one box over the ceiling');
        self::assertRefused(self::objects([[2000, 3]], 'shipping_cost', 1), 'objects one box over the ceiling');
    }

    public static function testTheItemWeightTheOuterSizeAndTheOverhangStillCountUnderALimit(): void
    {
        $heavy = self::json([[1300, 1]], 'shipping_cost', 1);
        $heavy['items'][0]['weight'] = ['value' => '500000000000000000', 'unit' => 'ticks'];
        self::assertRefused($heavy, 'item weight');
        $outer = self::json([[1000, 3]], 'shipping_cost', 1);
        $outer['containers'][0]['outer_dimensions'] = ['length' => '1400', 'width' => '1400', 'height' => '1400'];
        self::assertRefused($outer, 'outer size');
        $overhang = self::json([[1000, 3]], 'shipping_cost', 1);
        $overhang['containers'][0]['pallet_overhang_limit'] = ['length' => '300', 'width' => '300'];
        self::assertRefused($overhang, 'overhang');
    }

    public static function testTheTotalStopsExactlyAtTheCeiling(): void
    {
        $ceiling = '9223372036854775807';
        RequestRules::totalBilledWeight(3, '0', [[null, $ceiling]], 1);
        RequestRules::totalBilledWeight(3, '0', [[3, '4611686018427387903']], 2);
        self::assertRefused(static fn() => RequestRules::totalBilledWeight(3, '1', [[null, $ceiling]], 1), 'one tick more');
        self::assertRefused(static fn() => RequestRules::totalBilledWeight(3, '0', [[3, '4611686018427387904']], 2), 'two halves plus one');
        self::assertRefused(static fn() => RequestRules::totalBilledWeight(3, '0', [[3, '4611686018427387904']]), 'no cap');
    }

    /** @param array<string,mixed>|callable $request */
    private static function assertRefused(array|callable $request, string $name): void
    {
        try {
            \is_array($request) ? RequestRules::check($request) : $request();
        } catch (InvalidRequestException $error) {
            self::assertSame(self::BILLED, [$error->reason(), $error->field(), $error->detail()], $name);
            return;
        }
        self::fail("$name was admitted");
    }

    /**
     * @param list<array{0:int,1:int}> $boxes side in mm and stock, `UNLIMITED` for none
     * @return array<string,mixed>
     */
    private static function json(array $boxes, string $objective, ?int $limit): array
    {
        $containers = [];
        foreach ($boxes as $index => [$side, $stock]) {
            $entry = ['id' => "box-$index", 'inner_dimensions' => ['length' => (string) $side, 'width' => (string) $side, 'height' => (string) $side]];
            if ($stock !== self::UNLIMITED) {
                $entry['quantity'] = $stock;
            }
            if ($objective === 'lowest_landed_cost') {
                $entry['rate_table'] = ['weight_brackets_g' => [1000, 500000000000], 'prices_minor' => [500, 900]];
            }
            $containers[] = $entry;
        }
        return ['items' => [['id' => 'cube', 'quantity' => 3, 'weight' => '1000',
                'dimensions' => ['length' => '100', 'width' => '100', 'height' => '100']]],
            'containers' => $containers,
            'configuration' => ['solver_profile' => 'fast', 'objective' => $objective, 'dimensional_weight_divisor' => 1,
                'dimensional_weight_length_unit' => 'mm', 'dimensional_weight_weight_unit' => 'lb', 'max_containers' => $limit]];
    }

    /** @param list<array{0:int,1:int}> $boxes */
    private static function objects(array $boxes, string $objective, ?int $limit): callable
    {
        $containers = [];
        foreach ($boxes as $index => [$side, $stock]) {
            $containers[] = Container::create("box-$index", Dimensions::mm($side, $side, $side),
                quantity: $stock === self::UNLIMITED ? null : $stock);
        }
        $config = new PackingConfig(SolverProfile::Fast, objective: $objective, dimensionalWeightDivisor: 1,
            dimensionalWeightLengthUnit: 'mm', dimensionalWeightWeightUnit: 'lb', maxContainers: $limit);
        return static fn() => (new Packer($config))->pack([Item::create('cube', Dimensions::mm(100, 100, 100), quantity: 3)], $containers);
    }
}
