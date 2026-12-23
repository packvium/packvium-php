<?php
declare(strict_types=1);

namespace Packvium\Tests;

use Packvium\Config\PackingConfig;
use Packvium\Domain\Container;
use Packvium\Domain\Dimensions;
use Packvium\Domain\Item;
use Packvium\Packer;

/**
 * The container-plan beam keeps one plan per trial container, so a plan may not carry
 * anything the size of the catalogue. With two maps per plan this request held 264 MB.
 */
final class ContainerPlanMemoryTest extends TestCase
{
    private const TYPES = 1000;
    private const ALLOWED_BYTES = 16 * 1024 * 1024;

    public static function testAPlanDoesNotCopyTheCatalogue(): void
    {
        $containers = [];
        for ($index = 0; $index < self::TYPES; $index++) {
            $containers[] = new Container("box-$index", Dimensions::mm(100, 100, 100 + $index % 50), quantity: 2);
        }
        $config = new PackingConfig(timeLimitMs: 60_000, multiStartOrders: 1, solvers: ['extreme_points'],
            containerPlanBeamWidth: 2, containerPlanNodeLimit: 3 * self::TYPES);
        // Without the reset an earlier test's peak hides this one's; PHP before 8.2 has none.
        if (\function_exists('memory_reset_peak_usage')) {
            \memory_reset_peak_usage();
        }
        $before = \memory_get_peak_usage();

        $result = (new Packer($config))->pack([Item::create('a', Dimensions::mm(80, 80, 80), quantity: 2)], $containers);

        self::assertSame(2, \count($result->containers));
        self::assertLessThanOrEqual(self::ALLOWED_BYTES, \memory_get_peak_usage() - $before);
    }
}
