<?php
/**
 * Objectives: seven ways to be "best", and the scenes where they disagree.
 *
 * Run it:
 *
 *     php examples/objectives.php
 *
 * Every solve returns the arrangement that scores best -- but "best" is a choice, and it
 * is the one setting most likely to make the library look wrong when it is merely
 * answering a different question than you meant to ask. This example builds scenes where
 * two objectives genuinely pick different containers, so the difference is visible
 * rather than asserted.
 *
 * The score is always a lexicographic vector of exact integers, never a float. Its first
 * key is what was left behind: the unpacked count, or under `maximum_volume` the
 * unpacked share of the volume. No objective will ever leave an item behind to save
 * money. Every line below prints the whole vector, so each objective's key order is on
 * the page.
 */
declare(strict_types=1);

require dirname(__DIR__) . '/autoload.php';

use Packvium\Config\PackingConfig;
use Packvium\Domain\{Container, Dimensions, Item, RateTable};
use Packvium\Domain\UnratedWeightException;
use Packvium\Packer;
use Packvium\Result\PackingResult;

// An example must not change answer merely because the host was busy. These solves need
// a fraction of the budget; the generous wall-clock value is only a safety fuse, so a
// loaded machine cannot cut the multi-start portfolio short and let a different start win.
const SAFETY_FUSE_MS = 60_000;

$widgets = [Item::create('widget', Dimensions::mm('100', '100', '100'), '500 g', quantity: 8)];

$solve = static function (PackingConfig $config, array $containers) use ($widgets): string {
    $result = (new Packer($config))->pack($widgets, $containers);
    $chosen = $result->containers === [] ? 'none' : $result->containers[0]->container->id;
    return sprintf('%-6s score=%s', $chosen, json_encode($result->score));
};

// -----------------------------------------------------------------------------------
// `default` -- fewest containers, then tightest fit. What you want when the boxes are
// interchangeable and you are simply trying not to open another one.
// -----------------------------------------------------------------------------------
$snug = Container::create('snug', Dimensions::mm('300', '300', '300'), maxPayload: '20 kg', costMinor: 500);
$roomy = Container::create('roomy', Dimensions::mm('400', '400', '400'), maxPayload: '20 kg', costMinor: 150);

printf("%-18s %s\n", 'default', $solve(PackingConfig::balanced(timeLimitMs: SAFETY_FUSE_MS), [$snug, $roomy]));

// -----------------------------------------------------------------------------------
// `lowest_cost` -- the cheapest *packaging*. `costMinor` is what the box costs you, so
// this is the objective for a warehouse buying cartons, not for a shipper paying a
// carrier.
// -----------------------------------------------------------------------------------
printf("%-18s %s\n", 'lowest_cost', $solve(new PackingConfig(objective: 'lowest_cost', timeLimitMs: SAFETY_FUSE_MS), [$snug, $roomy]));

// -----------------------------------------------------------------------------------
// `shipping_cost` -- carrier-billable *weight*: the greater of actual gross weight and
// dimensional weight. A big light box can bill more than a small heavy one, which is why
// this is not the same objective as `lowest_cost`.
//
// It needs a divisor, and refuses rather than guessing one: a wrong divisor silently
// misprices every shipment.
// -----------------------------------------------------------------------------------
$byWeight = new PackingConfig(
    objective: 'shipping_cost',
    dimensionalWeightDivisor: 5000,
    dimensionalWeightLengthUnit: 'cm',
    dimensionalWeightWeightUnit: 'kg',
    timeLimitMs: SAFETY_FUSE_MS,
);
printf("%-18s %s\n", 'shipping_cost', $solve($byWeight, [$snug, $roomy]));

// -----------------------------------------------------------------------------------
// `lowest_landed_cost` -- carrier-billable *money*, with the rate card arriving as
// request data. It exists because weight and money do not always agree: a bracket step,
// or a minimum charge, can make the cheaper shipment the heavier one.
//
// Below the roomy box bills heavier (12,800 g of dimensional weight against the snug
// box's 5,400) and still costs less, because the snug box's carrier charges a steep
// first bracket. Rank by weight and you pick the wrong box.
// -----------------------------------------------------------------------------------
$dearPerGram = Container::create(
    'snug', Dimensions::mm('300', '300', '300'), maxPayload: '20 kg',
    rateTable: new RateTable([6000, 20000], [2400, 3100]),
);
$cheapPerGram = Container::create(
    'roomy', Dimensions::mm('400', '400', '400'), maxPayload: '20 kg',
    rateTable: new RateTable([6000, 20000], [900, 1500]),
);
$byMoney = new PackingConfig(
    objective: 'lowest_landed_cost',
    dimensionalWeightDivisor: 5000,
    dimensionalWeightLengthUnit: 'cm',
    dimensionalWeightWeightUnit: 'kg',
    timeLimitMs: SAFETY_FUSE_MS,
);
printf("%-18s %s\n", 'lowest_landed_cost', $solve($byMoney, [$dearPerGram, $cheapPerGram]));

// A rate card that stops short of the shipment is a refusal, never a silent clamp to the
// top bracket -- you would otherwise be quoted a price the carrier never published.
$tooNarrow = Container::create(
    'roomy', Dimensions::mm('400', '400', '400'), maxPayload: '20 kg',
    rateTable: new RateTable([2000], [900]),
);
try {
    $solve($byMoney, [$tooNarrow]);
} catch (UnratedWeightException $refusal) {
    printf("%-18s refused: %s\n", 'lowest_landed_cost*', $refusal->getMessage());
}

// -----------------------------------------------------------------------------------
// `open_dimension_height` -- pack into the shortest stack, for a lidless container or a
// pallet that has to clear a doorway.
// -----------------------------------------------------------------------------------
printf("%-18s %s\n", 'open_dimension_height',
    $solve(new PackingConfig(objective: 'open_dimension_height', timeLimitMs: SAFETY_FUSE_MS), [$snug, $roomy]));

// -----------------------------------------------------------------------------------
// `maximum_value` -- when not everything fits, leave the *cheap* things behind. Note the
// honest limitation: this orders by value, it does not solve the knapsack problem to
// optimality. `quantity: 1` on the container is what makes it a choice at all -- with an
// unlimited supply the packer simply opens another box.
// -----------------------------------------------------------------------------------
$tiny = [Container::create('tiny', Dimensions::mm('200', '100', '100'), maxPayload: '20 kg', quantity: 1)];
$mixed = [
    Item::create('gold', Dimensions::mm('100', '100', '100'), '500 g', quantity: 2, value: 90000),
    Item::create('gravel', Dimensions::mm('100', '100', '100'), '500 g', quantity: 2, value: 10),
];
/** Which item types a result shipped and which it left behind, sorted. */
$keptAndLeft = static function (PackingResult $result): string {
    $kept = [];
    foreach ($result->containers as $container) {
        foreach ($container->placements as $placement) {
            $kept[] = $placement->instance->item->id;
        }
    }
    $left = array_map(static fn ($u) => $u->instance->item->id, $result->unpacked);
    sort($kept);
    sort($left);
    return sprintf('packed=%s left behind=%s', json_encode($kept), json_encode($left));
};
$result = (new Packer(new PackingConfig(objective: 'maximum_value', timeLimitMs: SAFETY_FUSE_MS)))->pack($mixed, $tiny);
printf("%-18s %s\n", 'maximum_value', $keptAndLeft($result));

// -----------------------------------------------------------------------------------
// `maximum_volume` -- when not everything fits, ship the most *volume*. It is the one
// objective whose first key is not the unpacked count: it is the unpacked share of the
// requested volume, and the count comes second. One pillow fills the box; two mugs fill
// three fifths of it. `default` keeps the mugs, because two items beat one.
// `maximum_volume` keeps the pillow, because it ships more of the order by volume.
// -----------------------------------------------------------------------------------
$pillowOrMugs = [
    Item::create('pillow', Dimensions::mm('200', '100', '100'), '500 g', quantity: 1),
    Item::create('mug', Dimensions::mm('100', '100', '60'), '300 g', quantity: 2),
];
foreach (['default', 'maximum_volume'] as $objective) {
    $chosen = (new Packer(new PackingConfig(objective: $objective, timeLimitMs: SAFETY_FUSE_MS)))->pack($pillowOrMugs, $tiny);
    printf("%-18s %s score=%s\n", $objective, $keptAndLeft($chosen), json_encode($chosen->score));
}

// -----------------------------------------------------------------------------------
// Every objective's result also says how far it can be from the best possible answer:
// `optimality.lower_bound` is a
// score no packing that obeys the request can beat, computed from the request alone. A
// complete result that attains it reports `proven_optimal`; any other carries the gap,
// and one that leaves items behind says `best_found` even at a gap of 0.
// The bound is cheap and so it can be loose -- the shortest stack is bounded by the
// load's volume spread over the largest floor -- but no packing ever beats it.
// -----------------------------------------------------------------------------------
$bound = static function (PackingResult $result): string {
    $optimality = $result->toArray()['optimality'];
    return sprintf('%s score=%s bound=%s gap=%s', $optimality['code'], json_encode($result->score),
        json_encode($optimality['lower_bound']), json_encode($optimality['absolute_gap'] ?? 0));
};
echo "\n";
printf("%-18s %s\n", 'open_dimension_height', $bound((new Packer(
    new PackingConfig(objective: 'open_dimension_height', timeLimitMs: SAFETY_FUSE_MS)
))->pack($widgets, [$snug, $roomy])));
printf("%-18s %s\n", 'maximum_value', $bound($result));
printf("%-18s %s\n", 'maximum_volume', $bound((new Packer(
    new PackingConfig(objective: 'maximum_volume', timeLimitMs: SAFETY_FUSE_MS)
))->pack($widgets, [$snug, $roomy])));
