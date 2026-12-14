<?php
/**
 * Even out the weight across pallets after packing.
 *
 * Run it:
 *
 *     php examples/rebalancing.php
 *
 * The packer opens as few containers as it can and fills the first one tightly. For two
 * pallets on a forklift, that is the wrong shape of answer: one pallet near its weight
 * limit and one nearly empty, when two pallets of similar weight are safer to lift, wrap
 * and stack.
 *
 * `WeightRebalancer::rebalance` is a separate, opt-in step you run on a finished packing.
 * It moves one item at a time from the heaviest container to a lighter one, and keeps a
 * move only when the item has a real place in its new container and the whole packing
 * still passes the independent validator. It never adds a container, never drops an item,
 * and stops when no single move narrows the gap (or after `maxMoves`, 64 by default). It
 * is greedy, so the result is better, not necessarily the most even split possible.
 */
declare(strict_types=1);

require dirname(__DIR__) . '/autoload.php';

use Packvium\Algorithm\WeightRebalancer;
use Packvium\Config\{EffortBudget, PackingConfig, SolverProfile};
use Packvium\Domain\{Container, Dimensions, Item, PackedContainer, PackingRequest, Rotation};
use Packvium\Packer;
use Packvium\Validation\IndependentSolutionValidator;

// Counted work, not a clock, decides the plan (see reproducibility.php); the time limits
// here and in `rebalance` below are fuses far above what either step needs.
const SAFETY_FUSE_MS = 60_000;
const RULE = '==============================================================================';

// Eight restarts and no other limit: maxRestarts is the fourth argument.
$restarts = new EffortBudget(null, null, null, 8);
$config = new PackingConfig(SolverProfile::Balanced, timeLimitMs: SAFETY_FUSE_MS, effortBudget: $restarts);

$anyOrientation = [
    Rotation::LWH, Rotation::LHW, Rotation::WLH,
    Rotation::WHL, Rotation::HLW, Rotation::HWL,
];
$items = [
    Item::create('paint-20l', Dimensions::mm('300', '300', '380'), '24 kg', quantity: 16, allowedRotations: $anyOrientation, keepUpright: true),
    Item::create('brush-case', Dimensions::mm('400', '300', '200'), '3 kg', quantity: 10),
];
$pallet = Container::create('pallet', Dimensions::mm('1200', '800', '1000'), tareWeight: '25 kg', maxPayload: '300 kg');

function section(string $title): void
{
    echo "\n", RULE, "\n", $title, "\n", RULE, "\n";
}

/** @param list<PackedContainer> $containers */
function weights(array $containers): string
{
    return implode(', ', array_map(
        static fn (PackedContainer $packed): string => sprintf(
            '%s %s kg (%d items)', $packed->id(), $packed->payloadWeight()->decimal('kg', 1), count($packed->placements),
        ),
        $containers,
    ));
}

// --------------------------------------------------------------------------------------
section('1. As packed: as few pallets as possible, the first one full');

$result = (new Packer($config))->pack($items, [$pallet]);
echo '  ', weights($result->containers), "\n";

// --------------------------------------------------------------------------------------
section('2. Rebalanced');

// The request is what the validator checks the new packing against: every item that was
// asked for must still be accounted for, exactly once.
$request = new PackingRequest($items, [$pallet]);
$rebalanced = WeightRebalancer::rebalance($request, $result->containers, $result->unpacked, $config, timeLimitMs: SAFETY_FUSE_MS);
foreach ($rebalanced->moves as $move) {
    printf("  moved %s from %s to %s\n", $move->itemId, $move->fromContainerId, $move->toContainerId);
}
echo '  ', weights($rebalanced->containers), "\n";

$report = (new IndependentSolutionValidator())->validate(
    $request, $rebalanced->containers, $config->minimumSupportRatio, $config->clearance, $result->unpacked,
);
printf("  still a valid packing: %s\n", $report->valid ? 'true' : 'false');
echo <<<TEXT

  Heavy items move first, because each one narrows the gap most. The paint stays
  upright in its new place and nothing is left resting on a gap where a moved can
  used to be. A move that would do that is rejected, not made.

TEXT;

// --------------------------------------------------------------------------------------
section('3. When there is nothing to improve');

$brushes = [$items[1]];
$single = (new Packer($config))->pack($brushes, [$pallet]);
$unchanged = WeightRebalancer::rebalance(
    new PackingRequest($brushes, [$pallet]), $single->containers, $single->unpacked, $config, timeLimitMs: SAFETY_FUSE_MS,
);
printf("  %s  improved: %s\n", weights($unchanged->containers), $unchanged->improved() ? 'true' : 'false');
echo <<<TEXT

  One pallet has nothing to balance against, and the result says so rather than
  inventing a second pallet. The same holds when every candidate move would break a
  rule: `moves` is empty and the packing comes back as it was.

TEXT;
