<?php
declare(strict_types=1);

namespace Packvium\Tests;

use Packvium\Serialization\ArrayCodec;

use function Packvium\Validation\validate;

/**
 * An order the effort budget cut while choosing among boxes is finished.
 *
 * The search spends its budget comparing container types, so units used to be left behind that
 * a few more placements would ship. The finishing step gets the budget once more, never touches
 * an answer that is whole, and never lifts a reported counter past its limit. Mirrors
 * `packvium-python/tests/test_finished_order.py`.
 */
final class FinishedOrderTest extends TestCase
{
    private const BUDGET = 200;

    private static function request(string $profile = 'fast', int $budget = self::BUDGET, array $configuration = []): array
    {
        $sizes = ['book' => [3, '180', '130', '40'], 'mug' => [3, '110', '100', '90'], 'lamp' => [2, '190', '110', '100']];
        $items = [];
        foreach ($sizes as $id => [$quantity, $length, $width, $height]) {
            $items[] = ['id' => $id, 'quantity' => $quantity, 'dimensions' => ['length' => $length, 'width' => $width, 'height' => $height]];
        }
        $containers = [];
        for ($index = 0; $index < 40; $index++) {
            $containers[] = ['id' => \sprintf('box-%02d', $index), 'quantity' => 4, 'inner_dimensions' => [
                'length' => (string)(200 + 6 * $index), 'width' => (string)(160 + 4 * $index), 'height' => (string)(120 + 3 * $index),
            ]];
        }
        return [
            'units' => ['length' => 'mm'],
            'configuration' => ['solver_profile' => $profile, 'time_limit_ms' => 60_000,
                'effort_budget' => ['max_search_nodes' => $budget]] + $configuration,
            'items' => $items,
            'containers' => $containers,
        ];
    }

    private static function placed(array $result): int
    {
        return \array_sum(\array_map(static fn(array $container): int => \count($container['placements']), $result['containers']));
    }

    public static function testABudgetSpentChoosingABoxLeavesNoUnitBehind(): void
    {
        foreach (['fast', 'balanced', 'quality'] as $profile) {
            $request = self::request($profile);
            $result = ArrayCodec::pack($request);

            self::assertSame([], $result['unpacked_items']);
            self::assertSame(8, self::placed($result));
            self::assertSame([], validate($request, $result));
        }
    }

    public static function testTheAnswerStillSaysTheBudgetStoppedItAndNoCounterPassesItsLimit(): void
    {
        foreach (['fast', 'quality'] as $profile) {
            $algorithm = ArrayCodec::pack(self::request($profile))['algorithm'];

            self::assertTrue($algorithm['effort_limit_reached']);
            self::assertTrue($algorithm['metrics']['search_nodes_expanded'] <= self::BUDGET);
        }
    }

    public static function testTwoRunsFinishTheOrderTheSameWay(): void
    {
        $first = ArrayCodec::pack(self::request('quality'));
        $second = ArrayCodec::pack(self::request('quality'));

        self::assertSame($first['containers'], $second['containers']);
    }

    public static function testABoxCountLimitStopsTheFinishingStep(): void
    {
        $result = ArrayCodec::pack(self::request('fast', self::BUDGET, ['max_containers' => 1]));

        self::assertCount(1, $result['containers']);
        self::assertSame(['effort_limit'], \array_values(\array_unique(\array_column($result['unpacked_items'], 'reason'))));
    }

    public static function testNoBoxIsOpenedPastItsStock(): void
    {
        $request = self::request();
        foreach (\array_keys($request['containers']) as $index) {
            $request['containers'][$index]['quantity'] = 1;
        }
        $result = ArrayCodec::pack($request);
        $opened = \array_column($result['containers'], 'container_type');

        self::assertSame([], $result['unpacked_items']);
        self::assertSame(\count($opened), \count(\array_unique($opened)));
    }

    public static function testABudgetThatStopsMidBoxDoesNotOpenASecondOne(): void
    {
        $request = self::request('fast', 5);
        $request['containers'] = [['id' => 'crate', 'inner_dimensions' => ['length' => '900', 'width' => '900', 'height' => '900']]];
        $result = ArrayCodec::pack($request);

        // The crate still has room. The step refills it first, and its own five nodes end there.
        self::assertCount(1, $result['containers']);
        self::assertTrue($result['unpacked_items'] !== []);
    }

    public static function testAnItemThatFitsNoBoxStaysExplainedAndTheRestShip(): void
    {
        $request = self::request();
        $request['items'][] = ['id' => 'mast', 'quantity' => 1, 'dimensions' => ['length' => '5000', 'width' => '10', 'height' => '10']];
        $result = ArrayCodec::pack($request);

        self::assertSame(
            [['mast#1', 'no_compatible_container_dimensions']],
            \array_map(static fn(array $unit): array => [$unit['item_id'], $unit['reason']], $result['unpacked_items']),
        );
    }
}
