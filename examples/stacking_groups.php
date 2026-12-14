<?php
/**
 * Stacking groups: which kind of item may rest directly on which.
 *
 * Run it:
 *
 *     php examples/stacking_groups.php
 *
 * A warehouse rule often reads "glass pallets carry only glass or cartons, never drums".
 * `stackable`, `max_top_load` and tags cannot say that. `stackable: false` forbids
 * everything, and making glass and drums incompatible keeps them out of the same truck,
 * which is far stronger than "no drum on the glass".
 *
 * Two item fields say it:
 *
 * - `stacking_group` names the item's class.
 * - `accepts_stacking_groups` lists the classes it may carry directly on its top face.
 *   Empty means anything. A non-empty list is closed: an item with no class is refused.
 *
 * The rule is checked on every direct contact, not down the whole column. Every scene
 * below packs into a column one item wide, so items can only stack and the rule has
 * to decide.
 */
declare(strict_types=1);

require dirname(__DIR__) . '/autoload.php';

use Packvium\Serialization\ArrayCodec;

use function Packvium\Validation\validate;

// Counted work decides every answer below, not the clock (see reproducibility.php); the
// time limit is a fuse far above what these solves need.
const CONFIGURATION = ['effort_budget' => ['max_search_nodes' => 20000], 'time_limit_ms' => 60000];
const RULE = '==============================================================================';

function section(string $title): void
{
    echo "\n", RULE, "\n", $title, "\n", RULE, "\n";
}

/**
 * One 400 x 400 x 300 mm unit, kept upright, so every item fills the column's footprint.
 *
 * @param array<string,mixed> $rules
 * @return array<string,mixed>
 */
function unit(string $id, string $weight, array $rules = []): array
{
    return array_merge([
        'id' => $id, 'quantity' => 1, 'weight' => $weight, 'allowed_rotations' => ['LWH', 'WLH'],
        'dimensions' => ['length' => '400', 'width' => '400', 'height' => '300'],
    ], $rules);
}

/**
 * @param list<array<string,mixed>> $items
 * @return array<string,mixed>
 */
function request(array $items, string $height, ?int $columns = null): array
{
    $column = ['id' => 'column', 'max_payload' => '500 kg',
               'inner_dimensions' => ['length' => '400', 'width' => '400', 'height' => $height]];
    if ($columns !== null) {
        $column['quantity'] = $columns;
    }
    return ['units' => ['length' => 'mm'], 'configuration' => CONFIGURATION,
            'items' => $items, 'containers' => [$column]];
}

/** Each column from the floor up, then anything left behind. @param array<string,mixed> $result */
function report(array $result): void
{
    foreach ($result['containers'] as $column) {
        $placements = $column['placements'];
        usort($placements, static fn (array $a, array $b): int =>
            (int) $a['position']['z']['value'] <=> (int) $b['position']['z']['value']);
        $stack = array_map(static fn (array $placement): string => $placement['item_type'], $placements);
        printf("  %s, floor up: %s\n", $column['id'], implode(' / ', $stack));
    }
    foreach ($result['unpacked_items'] as $unpacked) {
        printf("  not packed: %s (%s, %s)\n", $unpacked['item_id'], $unpacked['reason'], $unpacked['proof']['level']);
    }
    printf("  status: %s\n", $result['status']);
}

// The glass pallet must stand on the floor, so whatever shares its column rests on it.
$glass = unit('glass', '40 kg', ['must_be_on_floor' => true]);
$drum = unit('drum', '60 kg');
$classifiedGlass = array_merge($glass, ['stacking_group' => 'glass', 'accepts_stacking_groups' => ['glass', 'carton']]);
$classifiedDrum = array_merge($drum, ['stacking_group' => 'drum']);

// --------------------------------------------------------------------------------------
section('1. No rule: the drum goes on the glass');

$unruled = ArrayCodec::pack(request([$glass, $drum], '600'));
report($unruled);

// --------------------------------------------------------------------------------------
section('2. Glass carries only glass or cartons');

$ruled = request([$classifiedGlass, $classifiedDrum], '600');
report(ArrayCodec::pack($ruled));
echo <<<TEXT

  The drum may not rest on the glass, and the glass must keep the floor, so the
  only legal place for the drum is the floor of a second column. Nothing was
  refused: the rule cost a column, which is the answer to watch for.

TEXT;

// --------------------------------------------------------------------------------------
section('3. The old plan, checked against the new rule');

// A plan made before the rule existed is not grandfathered in. `validate` re-derives the
// contacts from the placements alone and names the edge that breaks the rule.
foreach (validate($ruled, $unruled) as $issue) {
    printf("  %s: %s\n", $issue->code, $issue->detail);
}

// --------------------------------------------------------------------------------------
section('4. Per contact, not down the column');

report(ArrayCodec::pack(request([$classifiedGlass, unit('carton', '10 kg', ['stacking_group' => 'carton']), $classifiedDrum], '900')));
echo <<<TEXT

  The carton rests on the glass, which accepts cartons. The drum rests on the
  carton, which lists no classes and so accepts anything. The glass list says
  nothing about the drum two levels up; the weight of the whole column is what
  `max_top_load` is for.

TEXT;

// --------------------------------------------------------------------------------------
section('5. A forgotten class fails closed');

report(ArrayCodec::pack(request([$classifiedGlass, unit('sack', '20 kg')], '600')));
echo <<<TEXT

  The sack has no `stacking_group`, so it is in no list and the glass refuses it.
  A catalogue that forgets to classify a product gets an extra column, never a
  sack on the glass.

TEXT;

// --------------------------------------------------------------------------------------
section('6. One column only: what the refusal says');

report(ArrayCodec::pack(request([$classifiedGlass, $classifiedDrum], '600', 1)));
echo <<<TEXT

  The drum is left behind, and the reason names the exhausted inventory, not the
  stacking rule. Whether the rule leaves an item out depends on what else was
  packed, so the engine reports an inference about this search, not a proof about
  the request. Offer a second column and the drum ships, as in section 2.

TEXT;
