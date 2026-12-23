<?php
declare(strict_types=1);

namespace Packvium\Tests;

use Packvium\Domain\Dimensions;
use Packvium\Domain\Item;
use Packvium\Domain\Nesting;
use Packvium\Domain\Placement;
use Packvium\Domain\Point;
use Packvium\Domain\Rotation;
use Packvium\Serialization\ArrayCodec;
use Packvium\Unit\Length;
use Packvium\Unit\Weight;

use function Packvium\Validation\validate;

/**
 * Nesting overlap accounting, checked against hand-computed values.
 *
 * A naive sum of each placement's own volume overstates how much space a nested
 * column actually fills, since neighbouring nested layers share part of the same
 * physical space. Every value here was worked out by hand first, not derived from
 * the code under test. The Python suite runs the same shape of test in
 * packvium-python/tests/test_nesting.py.
 */
final class NestingTest extends TestCase
{
    private static function placement(int $x, int $y, int $z, int $size, ?Item $item = null): Placement
    {
        $dims = new Dimensions(new Length($size), new Length($size), new Length($size));
        $item ??= Item::create('a', $dims, new Weight(0));
        [$instance] = $item->instances();
        $position = new Point($x, $y, $z);
        return new Placement($instance, $position, Rotation::LWH, $dims, $position, $dims);
    }

    public static function testALonePlacementHasNoOverlapToSubtract(): void
    {
        $p = self::placement(0, 0, 0, 100);
        self::assertSame((string)(100 ** 3), Nesting::usedVolume([$p]));
    }

    public static function testTwoNestedLayersDoNotDoubleCountTheSharedSlice(): void
    {
        $item = Item::create('crate', new Dimensions(new Length(100), new Length(100), new Length(100)), new Weight(0), nestingHeight: new Length(40));
        $lower = self::placement(0, 0, 0, 100, $item);
        $upper = self::placement(0, 0, 60, 100, $item);
        self::assertTrue(Nesting::isValidNesting($lower, $upper));
        // Union height is 100 + 60 = 160, not 200 -- the naive sum of two 100^3 cubes.
        self::assertSame((string)(100 * 100 * 160), Nesting::usedVolume([$lower, $upper]));
    }

    public static function testAThreeHighNestedColumnOnlySubtractsEachAdjacentPairOnce(): void
    {
        $item = Item::create('crate', new Dimensions(new Length(100), new Length(100), new Length(100)), new Weight(0), nestingHeight: new Length(40));
        $layers = [self::placement(0, 0, 0, 100, $item), self::placement(0, 0, 60, 100, $item), self::placement(0, 0, 120, 100, $item)];
        // Union height is 220 (100 + 60 + 60), matching the GridSolver placement test.
        self::assertSame((string)(100 * 100 * 220), Nesting::usedVolume($layers));
    }

    public static function testAnOverlapDeeperThanDeclaredIsNotTreatedAsAValidNest(): void
    {
        $item = Item::create('crate', new Dimensions(new Length(100), new Length(100), new Length(100)), new Weight(0), nestingHeight: new Length(40));
        $lower = self::placement(0, 0, 0, 100, $item);
        $upper = self::placement(0, 0, 50, 100, $item); // 50mm overlap, not 40
        self::assertFalse(Nesting::isValidNesting($lower, $upper));
        self::assertSame((string)(2 * 100 ** 3), Nesting::usedVolume([$lower, $upper]));
    }

    public static function testItemsWithoutNestingHeightAreSummedPlainly(): void
    {
        $a = self::placement(0, 0, 0, 100);
        $b = self::placement(100, 0, 0, 100);
        self::assertSame((string)(2 * 100 ** 3), Nesting::usedVolume([$a, $b]));
    }

    public static function testAnItemTurnedShorterThanItsNestingHeightIsNeverPlacedBelowTheFloor(): void
    {
        $crate = ['id' => 'crate', 'quantity' => 2, 'dimensions' => ['length' => '279.4', 'width' => '76.2', 'height' => '228.6'], 'nesting_height' => '152.4'];
        $tray = ['id' => 'tray', 'dimensions' => ['length' => '152.4', 'width' => '228.6', 'height' => '177.8'], 'nesting_height' => '50.8'];
        self::assertPacksValidly([$crate, $tray], ['length' => '508', 'width' => '558.8', 'height' => '381']);
    }

    /** The lattice sizes its columns per orientation, including the ones too low to sink into. */
    public static function testALatticeOfItemsTurnedNoTallerThanTheirNestingHeightStacksThemPlainly(): void
    {
        // Turned to stand 10 tall: below a nesting height of 15, and exactly one of 10.
        foreach (['15', '10'] as $nesting) {
            self::assertPacksValidly(
                [['id' => 'a', 'quantity' => 3, 'dimensions' => ['length' => '30', 'width' => '10', 'height' => '20'], 'nesting_height' => $nesting]],
                ['length' => '40', 'width' => '30', 'height' => '40'],
            );
        }
        self::assertPacksValidly(
            [['id' => 'crate', 'quantity' => 2, 'dimensions' => ['length' => '279.4', 'width' => '76.2', 'height' => '228.6'], 'nesting_height' => '152.4']],
            ['length' => '508', 'width' => '558.8', 'height' => '381'],
        );
    }

    /** @param list<array<string,mixed>> $items @param array<string,string> $inner */
    private static function assertPacksValidly(array $items, array $inner): void
    {
        $request = ['units' => ['length' => 'mm'], 'items' => $items, 'containers' => [['id' => 'box', 'inner_dimensions' => $inner]]];
        $result = ArrayCodec::pack($request);
        self::assertSame([], $result['unpacked_items']);
        self::assertSame([], validate($request, $result));
    }
}
