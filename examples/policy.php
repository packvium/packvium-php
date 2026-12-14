<?php
/**
 * Policy rules: named, dated restrictions that change where items may go.
 *
 * Run it:
 *
 *     php examples/policy.php
 *
 * Tags already say "keep hazmat away from food" and "frozen goods need a cold box". What
 * they cannot say is which rule did it, from when, and for which shipment. The request's
 * `policy` block adds exactly that:
 *
 * - `shipment` carries facts about the shipment, such as `facility`.
 * - each rule has an `id`, a `version`, an `effective_at` and a `priority`, an optional
 *   `applies_to` that selects shipments, and exactly one rule form.
 * - `as_of` is the instant the dates are read against. It is request data, never the
 *   host clock, so one request packs the same way on every day.
 *
 * Two of the three rule forms are shown here: `separate_tags` and
 * `require_container_tag`. The third, `limit_tag_per_container`, caps items of a tag
 * per container, as `tag_limits` does.
 */
declare(strict_types=1);

require dirname(__DIR__) . '/autoload.php';

use Packvium\Serialization\{ArrayCodec, InvalidRequestException};

// Counted work decides every answer below, not the clock (see reproducibility.php); the
// time limit is a fuse far above what these solves need.
const CONFIGURATION = [
    'objective' => 'lowest_cost',
    'effort_budget' => ['max_search_nodes' => 20000],
    'time_limit_ms' => 60000,
];
const RULE = '==============================================================================';
// 2025-01-01T00:00:00Z in epoch milliseconds.
const NEW_YEAR_2025 = 1735689600000;

function section(string $title): void
{
    echo "\n", RULE, "\n", $title, "\n", RULE, "\n";
}

/** @param list<string> $tags @return array<string,mixed> */
function product(string $id, array $tags): array
{
    return ['id' => $id, 'quantity' => 1, 'weight' => '1 kg', 'tags' => $tags,
            'dimensions' => ['length' => '100', 'width' => '100', 'height' => '100']];
}

/** @param list<string> $tags @return array<string,mixed> */
function box(string $id, array $tags, int $costMinor): array
{
    return ['id' => $id, 'tags' => $tags, 'cost_minor' => $costMinor,
            'inner_dimensions' => ['length' => '200', 'width' => '200', 'height' => '200']];
}

/**
 * The order shipped from `$facility`, with the rules read as of `$asOf`.
 *
 * @param array<string,mixed> $order @param list<array<string,mixed>> $rules
 * @return array<string,mixed>
 */
function shippedFrom(array $order, array $rules, string $facility, int $asOf): array
{
    $order['policy'] = ['as_of' => $asOf, 'shipment' => ['facility' => $facility], 'rules' => $rules];
    return $order;
}

/** @param array<string,mixed> $result */
function report(array $result): void
{
    foreach ($result['containers'] as $container) {
        $contents = array_map(static fn (array $placement): string => $placement['item_type'], $container['placements']);
        sort($contents);
        printf("  %-9s %s\n", $container['id'], implode(', ', $contents));
    }
    foreach ($result['unpacked_items'] as $unpacked) {
        printf("  not packed: %s, %s (%s)\n", $unpacked['item_id'], $unpacked['reason'], $unpacked['proof']['level']);
        foreach ($unpacked['details'] as $detail) {
            printf("    %s\n", $detail);
        }
    }
    printf("  packaging cost: %d\n", $result['score'][1]);
}

// A plain carton is cheap; the insulated cooler costs four times as much. Under
// `lowest_cost` nothing goes in the cooler unless a rule sends it there.
$order = [
    'units' => ['length' => 'mm'],
    'configuration' => CONFIGURATION,
    'items' => [product('bleach', ['hazmat']), product('flour', ['food']), product('peas', ['frozen'])],
    'containers' => [box('carton', [], 100), box('cooler', ['cold'], 400)],
];

$rules = [
    ['id' => 'hazmat-food', 'version' => 1, 'effective_at' => 0, 'priority' => 100,
     'separate_tags' => ['tag' => 'hazmat', 'from_tag' => 'food']],
    // Only the Seattle warehouse ships frozen goods in coolers, from 2025 on.
    ['id' => 'cold-chain', 'version' => 2, 'effective_at' => NEW_YEAR_2025, 'priority' => 50,
     'applies_to' => ['facility' => 'SEA1'],
     'require_container_tag' => ['item_tag' => 'frozen', 'container_tag' => 'cold']],
];

// --------------------------------------------------------------------------------------
section('1. No policy: everything in one carton');

report(ArrayCodec::pack($order));

// --------------------------------------------------------------------------------------
section('2. From SEA1 in 2025: both rules apply');

report(ArrayCodec::pack(shippedFrom($order, $rules, 'SEA1', NEW_YEAR_2025)));
echo <<<TEXT

  `cold-chain` sends the peas to the cooler, and `hazmat-food` keeps the bleach
  and the flour apart. One of them rides with the peas, because the cooler has
  room and a third container would cost more.

TEXT;

// --------------------------------------------------------------------------------------
section('3. The same order from PDX1, and from SEA1 in 2024');

// `applies_to` names a fact the shipment must match. From another facility the rule
// does not take part at all, and neither does it before its `effective_at`.
report(ArrayCodec::pack(shippedFrom($order, $rules, 'PDX1', NEW_YEAR_2025)));
echo "\n";
report(ArrayCodec::pack(shippedFrom($order, $rules, 'SEA1', NEW_YEAR_2025 - 86400000)));
echo <<<TEXT

  Both times only `hazmat-food` takes part: the peas go in a carton, and the
  bleach still gets a carton of its own.

TEXT;

// --------------------------------------------------------------------------------------
section('4. No cooler offered: the rule is named');

$noCooler = shippedFrom($order, $rules, 'SEA1', NEW_YEAR_2025);
$noCooler['containers'] = [box('carton', [], 100)];
report(ArrayCodec::pack($noCooler));
echo <<<TEXT

  The peas carry the tag, and no offered container carries the one the rule
  requires. That is a fact about the request, whatever the search does, so the
  reason is `policy_rule`, proven, and the detail cites the rule as id@version.
  Only `require_container_tag` is ever cited this way. When `separate_tags` leaves
  an item out, that depends on what else was packed, so the engine does not claim
  a proof.

TEXT;

// --------------------------------------------------------------------------------------
section('5. Rules without as_of are refused');

$undated = $order;
$undated['policy'] = ['shipment' => ['facility' => 'SEA1'], 'rules' => $rules];
try {
    ArrayCodec::pack($undated);
} catch (InvalidRequestException $refusal) {
    printf("  %s\n", $refusal->getMessage());
}
echo <<<TEXT

  There is no default instant. A guessed one would switch a restriction on or off
  without anyone deciding it.

TEXT;
