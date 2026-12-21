# Packvium for PHP

Deterministic 3D bin packing and cartonization in pure PHP. No runtime dependencies, no
extensions, and exact integer geometry instead of floats.

Use it to pick the smallest carton for an order, build a pallet, load a shipping container,
or load a truck within its axle ratings and delivery-stop order. Every answer comes back as
coordinates and rotations for each item, with a reason for anything that did not fit.

> **Version 1.14.0: the public API is frozen.** Field names, status codes and the
> objective vector do not change without a major version. A minor release can still refuse a
> request an earlier one accepted, or return a different valid answer, so read
> [docs/UPGRADING.md](https://github.com/packvium/packvium-php/blob/main/docs/UPGRADING.md)
> before you upgrade.
> Read [docs/GUARANTEES.md](https://github.com/packvium/packvium-php/blob/main/docs/GUARANTEES.md)
> before relying on a result.

## Install

```bash
composer require packvium/packvium
```

The library runs on PHP 7.3 and newer. The quick start below and the shipped examples are
written for PHP 8.2 or newer; [Older PHP](#older-php-73-to-81) shows what changes below
that. It is framework-independent: no facades, no static state, no container bindings.
Construct a `Packer`, or call `ArrayCodec::pack`, from a Laravel job, a Symfony service or
a WordPress hook alike.

## Quick start

```php
<?php
use Packvium\Config\PackingConfig;
use Packvium\Domain\{Container, Dimensions, Item};
use Packvium\Packer;

$result = (new Packer(PackingConfig::balanced(timeLimitMs: 60000)))->pack(
    [Item::create('book', Dimensions::mm('210', '140', '30'), '450 g', quantity: 4)],
    [Container::create('box', Dimensions::mm('400', '300', '250'))],
);

echo $result->status->value, PHP_EOL;          // feasible
foreach ($result->containers as $container) {
    foreach ($container->placements as $placement) {
        echo $placement->instance->id(), ' ', $placement->rotation->value, PHP_EOL;
    }
}
```

The same request can be written as a plain array, the JSON document every Packvium
engine reads. This form works unchanged on every supported PHP version:

```php
use Packvium\Serialization\ArrayCodec;

$result = ArrayCodec::pack([
    'units' => ['length' => 'mm'],
    'configuration' => ['time_limit_ms' => 60000],
    'items' => [['id' => 'book', 'quantity' => 4, 'weight' => '450 g',
                 'dimensions' => ['length' => '210', 'width' => '140', 'height' => '30']]],
    'containers' => [['id' => 'box',
                      'inner_dimensions' => ['length' => '400', 'width' => '300', 'height' => '250']]],
]);
echo $result['status'], PHP_EOL;               // feasible
```

There is also a CLI that reads the same JSON request on standard input:

```bash
echo '{"items":[{"id":"box","quantity":8,"dimensions":{"length":"50","width":"50","height":"50"}}],
       "containers":[{"id":"carton","inner_dimensions":{"length":"100","width":"100","height":"100"}}]}' \
  | vendor/bin/packvium
```

## Using it in your project

Two examples are written the way application code is written, with your own product and
order records on one side and the library call in the middle. Start from the one closer to
what you are building.

| You are building | Start from | What it does |
| --- | --- | --- |
| A checkout or cart page | [`checkout.php`](https://github.com/packvium/packvium-php/blob/main/examples/checkout.php) | Maps a cart onto a request, picks the cheapest cartons, and reads the parcels back for the page. Two functions hold everything Packvium-specific. |
| A warehouse or fulfilment job | [`fulfilment.php`](https://github.com/packvium/packvium-php/blob/main/examples/fulfilment.php) | Runs an order from paid to labelled: a shipping rule picks the carrier service, the order is packed under its constraints, `validate` checks the plan, and every parcel is priced from a pinned tariff. |
| An HTTP endpoint that packs | [`errors.php`](https://github.com/packvium/packvium-php/blob/main/examples/errors.php) | Turns each kind of refused request into a 422 that names the item and the value. |
| A dock or driver screen | [`execution.php`](https://github.com/packvium/packvium-php/blob/main/examples/execution.php), [`trucking.php`](https://github.com/packvium/packvium-php/blob/main/examples/trucking.php) | Turns a result into numbered loading steps, and loads a van by stop and axle rating. |

Rules that most projects need on day one:

- An item that does not fit is not an error. The result lists it in `unpacked_items` with a
  reason, and everything else is still packed.
- Support is not required by default: `minimum_support_ratio` is 0, so an item may rest on
  nothing above the container floor, and the result then says so in `warnings`
  (`unsupported_placements: N placement(s) rest on nothing above the container floor; ...`).
  To require support, set it above 0: `'configuration' => ['minimum_support_ratio' => 0.75]`, or
  `new PackingConfig(minimumSupportRatio: 0.75)` in the object API.
- Set an `effort_budget` for any answer you store or show twice. See
  [Getting the same answer every time](#getting-the-same-answer-every-time).

## Errors

A request that no engine may answer throws `Packvium\Serialization\InvalidRequestException`,
an `InvalidArgumentException`, before anything is solved. It names the problem instead of
describing it:

```php
use Packvium\Serialization\ArrayCodec;
use Packvium\Serialization\InvalidRequestException;

try {
    $result = ArrayCodec::pack($request);
} catch (InvalidRequestException $e) {
    $e->errorCode();  // "invalid_request"
    $e->reason();     // "below_minimum"
    $e->field();      // "/items/0/quantity" -- a JSON Pointer into your request
    $e->detail();     // "must be at least 1"
    $e->getMessage(); // "invalid_request: /items/0/quantity: must be at least 1"
}
```

`reason()` is one of `missing_field`, `wrong_type`, `below_minimum`, `above_maximum`,
`negative_measure`, `invalid_unit`, `duplicate_id`, `not_allowed` or `invalid_value`.
Branch on `reason()` and `field()` in code, and show the message to a person. The message is
the same in every Packvium engine.

### Which error comes first

When a request breaks several rules, the first is reported, in a fixed order that does not
depend on how the request was written:

1. A field this engine does not implement yet.
2. `units`, then `output`, then `currency`.
3. `configuration`.
4. Each item in list order, then repeated item ids.
5. Each container in list order, then repeated container ids.
6. Fixed placements.

### Other refusals

- `Packvium\Validation\FixedPlacementException` extends `InvalidRequestException`, with
  code `invalid_fixed_placement`. Its reason is `malformed` (an entry is not the right
  shape), `cannot_hold` (the fixed items are not a valid packing on their own) or
  `invalid_value` (a signed orientation on an item that is not a hull, or a `placement_id`
  that is not the entry's own).
- `Packvium\Serialization\UnsupportedFeatureException` is a separate type for a field this
  engine has not implemented yet. Its message starts with `unsupported_feature`, and the
  request is refused instead of the field being ignored.
- A request built from objects is refused with the same type and reason. A constructor
  refuses with an empty `field()`, since the object is not part of a request yet.
- Three older types stay on the object path: `Packvium\Objective\UnknownObjectiveException`,
  `Packvium\Algorithm\UnknownSolverException` and `Packvium\Sequence\InvalidDirectionError`
  (code `invalid_direction`). In a JSON request the same values are `not_allowed`.
- `Packvium\Commerce\CommerceInputException` means a commerce document or request is
  malformed. A quote the tariff cannot answer is a result with `status: "rejected"`.
- `Packvium\Revisions\PlanRevisionException` refuses a revision. See
  [Revising a plan](#revising-a-plan).

Since 1.8.0, `keep_upright`, `stackable`, `must_be_on_floor` and
`require_placement_coordinates` must be JSON booleans: `"no"`, `0` or `1` is `wrong_type`.
Since 1.10.0, a `units` key other than `length` is `not_allowed` at `/units/<key>`, and so
is a `rate_table.currency` that differs from the request's `currency`.

A request that is valid but does not fit completely is not an error. The result lists what
was left out, and why, in `unpacked_items`.
[`errors.php`](https://github.com/packvium/packvium-php/blob/main/examples/errors.php) turns
each kind of refusal into the answer a web handler would send.

[docs/ERRORS.md](https://github.com/packvium/packvium-php/blob/main/docs/ERRORS.md) lists
every reason and detail, and
[docs/UPGRADING.md](https://github.com/packvium/packvium-php/blob/main/docs/UPGRADING.md)
lists the refusals each release added.

## Checking a result

*New in 1.7.0.*

`Packvium\Validation\validate` checks a result against the request it answers, from the decoded
JSON alone: geometry, support and load, accounting, the result's facts and its score. It is the
same reference validator every Packvium package exports, so it returns the same issues, code and
detail:

```php
use Packvium\Serialization\ArrayCodec;
use function Packvium\Validation\validate;

$issues = validate($request, ArrayCodec::pack($request)); // [] -- valid
foreach ($issues as $issue) {
    echo "{$issue->code}: {$issue->detail}\n"; // e.g. collision: cube#1 with cube#2 in box#1
}
```

It shares no code with the engine, so it judges any engine's result, not only this package's. A
result without the documented shape throws `Packvium\Validation\MalformedResult`, whose `kind`
is `contract` or `shape`.

## Units

Every length is an integer number of ticks of 1/16000 mm, and every weight an integer
number of 1/8 µg. Nothing on the path from request to score is a float, so no placement
decision depends on rounding, and an imperial spec sheet and a metric container agree
without a tolerance:

```php
Dimensions::inches('12 3/8', '8 1/2', '3/4');  // exact: fractions, mixed fractions, decimals
Dimensions::mm('210', '140', '30');
Item::create('mug', Dimensions::mm('100', '100', '120'), '12 oz');
```

Lengths accept `mm`, `cm`, `m`, `in`, `ft` and ticks, and weights `mg`, `g`, `kg`, `oz` and
`lb`.
Pass numbers as strings or integers. The API has no float parameters for a measure. Round
item exteriors outward and container interiors inward before building the request.
Volumes that exceed `PHP_INT_MAX` are handled in exact decimal-string arithmetic, so no
precision is lost.

A JSON request's `units` sets only the length unit. A weight takes its unit from the measure,
or is grams. Any other `units` key, `weight` included, is refused. See
[docs/UNITS-AND-NUMERICS.md](https://github.com/packvium/packvium-php/blob/main/docs/UNITS-AND-NUMERICS.md)
and [`units.php`](https://github.com/packvium/packvium-php/blob/main/examples/units.php).

## Getting the same answer every time

The same request, seed and budget give the same result. The one thing that can break that
is the wall clock: `time_limit_ms` (`timeLimitMs`) stops the search when time runs out, and
how far a search gets in that time depends on the machine and its load. A search that
finishes inside its limit is reproducible; one the clock stopped is not.

`effort_budget` bounds the search by counted work instead (candidates evaluated,
placements attempted, search nodes expanded, portfolio restarts), so it stops at the same
point everywhere. Keep `time_limit_ms` as a generous safety fuse beside it:

```php
$result = ArrayCodec::pack([
    'configuration' => [
        'effort_budget' => ['max_search_nodes' => 20000],
        'time_limit_ms' => 60000,
    ],
    // items, containers ...
]);
$result['termination']['code'];                // "complete", "effort_limit" or "time_limit"
```

`termination` says which one stopped the search; only `time_limit` is a result you cannot
replay. In the object API the budget is `new PackingConfig(effortBudget: new EffortBudget(...))`,
with `Packvium\Config\EffortBudget`, part of the frozen API since 1.6.0.
[`reproducibility.php`](https://github.com/packvium/packvium-php/blob/main/examples/reproducibility.php)
shows all three outcomes.

`effort_limit` means the budget stopped work the search still had: a search that finishes on
exactly its budget reads `complete`, and under a budget `time_limit_ms` is one fuse for the
whole solve, not a slice per start. `termination.any_start_truncated` says whether the budget
cut a start that might have won.

## Solver profiles

A profile sets how hard the search tries. Each named constructor of
`Packvium\Config\PackingConfig` brings its own defaults:

| Constructor | `timeLimitMs` | Alternatives (`topK`) | Orderings (`multiStartOrders`) |
| --- | --- | --- | --- |
| `PackingConfig::fast()` | 200 | 1 | 1 |
| `PackingConfig::balanced()` or `new PackingConfig()` | 1000 | 3 | 8 |
| `PackingConfig::quality()` | 5000 | 5 | 24 |
| `PackingConfig::exactSmall()` | 10000 | 3 | 8 |

`quality()` also raises the candidates per item and the container-plan beam width to 16.
Only the named constructors set these values.
`new PackingConfig(profile: SolverProfile::Quality)` keeps the balanced numbers. `exactSmall()` searches exhaustively
for orders up to `exactItemLimit` items (7 by default).

In a JSON request, `configuration.solver_profile` is `fast`, `balanced`, `quality` or
`exact_small`, and `balanced` when left out. The other values keep their JSON defaults
(`time_limit_ms` 1000, `alternatives` 3) under every profile, except that `quality` raises
the candidates per item and the beam width to 16. Raise them in the request for more search.

[docs/GUIDE.md](https://github.com/packvium/packvium-php/blob/main/docs/GUIDE.md#choosing-a-solver-profile)
says what each profile runs.

## Pricing a shipment

Packvium prices a shipment in two separate ways, and nothing converts one tariff shape into
the other. A checkout often uses both. It packs with a rate table to choose the boxes, then
quotes the chosen parcels to show the price.

### Quoting a parcel

`Packvium\Commerce\quote($document, $request)` prices one parcel against a tariff document:
a rate per dimensional kilogram per zone, a minimum charge, a fuel surcharge and
accessorials. The request names exactly one of `tariff_version` or `as_of`.

```php
use function Packvium\Commerce\quote;

$pinned = quote($document, [
    'carrier_id' => 'acme',
    'service_id' => 'ground',
    'tariff_version' => 1,
    'zone' => 'zone-a',
    'actual_weight_g' => 1200,
    'volume_mm3' => 6000000,
    'requested_accessorials' => ['liftgate'],
]);
$pinned['quote']['total_minor'];               // 1258
```

A zone the tariff does not price comes back as `status: "rejected"` with the code
`unavailable_zone`. A malformed document or request throws `CommerceInputException`.

[`commerce.php`](https://github.com/packvium/packvium-php/blob/main/examples/commerce.php)
builds the document, and
[docs/COMMERCE-API.md](https://github.com/packvium/packvium-php/blob/main/docs/COMMERCE-API.md)
describes every result shape.

### Choosing boxes by carrier charge

Give each container a `RateTable` of weight brackets in grams and prices in minor units, and
pack under `lowest_landed_cost`. The packing with the lowest carrier charge wins, and the
charge is reported in `score[1]`:

```php
use Packvium\Config\PackingConfig;
use Packvium\Domain\{Container, Dimensions, Item, RateTable};
use Packvium\Packer;

$widgets = [Item::create('widget', Dimensions::mm('100', '100', '100'), '500 g', quantity: 8)];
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
    timeLimitMs: 60000,
);
$result = (new Packer($byMoney))->pack($widgets, [$dearPerGram, $cheapPerGram]);
$result->containers[0]->container->id;         // roomy
json_encode($result->score);                   // [0,1500,1,875000,250000]
```

The roomy box bills 12,800 g of dimensional weight against the snug box's 5,400 g, and still
costs less, because the snug box's carrier charges a steep first bracket. Name the divisor's
units: the PHP defaults are `in` and `lb`. A billed weight above the last bracket throws
`Packvium\Domain\UnratedWeightException` instead of charging the top price.

[`objectives.php`](https://github.com/packvium/packvium-php/blob/main/examples/objectives.php)
runs this beside `lowest_cost` and `shipping_cost`, which rank by box cost and billed weight.
[docs/GUIDE.md](https://github.com/packvium/packvium-php/blob/main/docs/GUIDE.md#pricing-a-shipment)
compares the two pricing models and states the money ceiling.

## Packaging that is not a rigid box

Three container features change what fits. Each is a JSON field and a `Container`
constructor argument.

[`packaging.php`](https://github.com/packvium/packvium-php/blob/main/examples/packaging.php)
shows all three, and
[`revisions.php`](https://github.com/packvium/packvium-php/blob/main/examples/revisions.php)
offers a box already cut to measure back as stock. The full rules are in
[docs/GUIDE.md](https://github.com/packvium/packvium-php/blob/main/docs/GUIDE.md#packaging-that-is-not-a-rigid-box).

### Pallet overhang

`pallet_overhang_limit` lets a load pass the deck by `length` at each end and `width` at
each side. In PHP it is `palletOverhangLimit: new OverhangLimit($length, $width)` on
`new Container(...)`. Zero forbids overhang on that axis. Only the deck carries weight, so a
floor placement's support ratio is its overlap with the deck.

Overhang placements are measured from the corner of the overhang zone, not from the corner of
the deck. In `packaging.php` a 50 mm limit puts the deck at (50, 50), and a 1250 x 850 mm
crate sits at (25, 25) with 0.903529 of its base on the deck. The result's
`achieved_dimensions` is the deck grown by the overhang used, and
`PackedContainer::billedDimensions()` gives the billed size.

### Bags

`deformable_boundary` makes a container a bag. In PHP it is
`Container::create(..., deformableBoundary: 'flat_bag')`, or `'gusseted_bag'` with
`sideGussetDepth` or `bottomGussetDepth`. A bag with a bottom gusset may also take
`bagOrientation: 'standing'`.

A flat bag 150 mm wide admits a load whose width plus height is at most 150 mm. In
`packaging.php` it holds two of three books, and 25 mm side gussets let it hold the third.
The result's `achieved_dimensions` is the bounding box of the load, and billing uses it.

### Boxes cut to measure

`made_to_measure` makes a container a packaging machine. Its `inner_dimensions` is the
largest box it can cut, and each packed container is the box cut for its load. In PHP it is
`madeToMeasure: new MadeToMeasure($minimum, $increment, ...)` on `new Container(...)`, with
each axis in integer ticks.

The result reports the cut size, the outer size with its `outer_allowance`, and a
`made_to_measure` block with the box's `cost_minor` and `tare_weight`. In `packaging.php`
eight 100 mm cubes get a 210 mm box costing 305. With a `void_fill_reserve_ratio` of 0.5 the
box is cut to 260 mm and costs 446. A request with such a container states no optimality
bound.

## Revising a plan

A revision records what changed after a plan was approved, and derives the next request
from it. Each revision names its parent by SHA-256 digest, so the whole history can be
checked later. Five static methods of `Packvium\Revisions\PlanRevision` do the work:

- `root($request)` makes the first revision from the original request.
- `derive($parent, $approvedArtifact, $events)` applies events to the parent's request,
  against the artifact of the plan you used.
- `applyEvents($request, $events)` applies events without building a revision.
- `stockCutBoxes($request, $approvedArtifact, $revision)` turns boxes a made-to-measure
  machine already cut into stock containers named `<type>@<revision>#<instance>`.
- `verifyChain($revisions, $artifacts)` returns a list of `RevisionIssue`, empty when the
  chain is intact.

Each event has a `type` (`item_missing`, `container_substituted`, `placement_locked` or
`placement_verified`) and a `sequence` that continues the chain. The derived request is an
ordinary request, so any engine can solve it.

```php
use Packvium\Revisions\PlanRevision;

$root = PlanRevision::root($request);
$revision = PlanRevision::derive($root, $approved, $events);
PlanRevision::verifyChain([$root, $revision], [null, $approved]); // [], the chain is intact
```

`$approved` is the operational artifact of the plan you used, built with
`OperationalArtifact::build($request, ArrayCodec::pack($request))`. A refused revision throws
`PlanRevisionException`. Its `errorCode()` is `invalid_revision`, `invalid_event`,
`event_conflict`, `invalid_artifact`, `invalid_json` or a canonical-form code. An
`item_missing` event for an item the request never had is `event_conflict`.

A chain with a cut box needs the approved artifacts. Without them `verifyChain` reports
`artifact_required`.

[`revisions.php`](https://github.com/packvium/packvium-php/blob/main/examples/revisions.php)
runs a whole replan, and
[docs/GUIDE.md](https://github.com/packvium/packvium-php/blob/main/docs/GUIDE.md#revising-a-plan)
lists every event field.

## Comparing a change before you publish it

Six namespaces answer "is the new carton set actually better?" without returning one blended
number: a per-order Pareto report (`Packvium\Pareto`), version-pinned scenarios compared order
by order (`Packvium\Simulation`), a proposal built only from orders both arms answered, or none
when the evidence is too thin (`Packvium\Recommendations`), an append-only outcome ledger
(`Packvium\Outcomes`), a holdout replay that refuses to score a proposal on its own evidence
(`Packvium\Holdout`), and plan revisions recorded as ledger events
(`Packvium\Revisions\RevisionOutcomes`). You supply the measured runs, and nothing reads a
clock.
[`intelligence.php`](https://github.com/packvium/packvium-php/blob/main/examples/intelligence.php)
walks through it.

## Examples

Runnable, in [`examples/`](https://github.com/packvium/packvium-php/tree/main/examples). Each
one is a single file you can read top to bottom and execute without a project around it.
Every one of them is executed by the test suite on each release, so none of them can
quietly stop working. They are PHP 8.2 code (named arguments, enums); run them on 8.2 or
newer.

New here? Read `basic.php`, then `objectives.php`. Between them they cover what most
callers need, and `checkout.php` shows the same call inside a project. `units.php` and
`serialization.php` explain the two design choices that surprise people.

| File | What it shows |
| --- | --- |
| [`checkout.php`](https://github.com/packvium/packvium-php/blob/main/examples/checkout.php) | A shop's checkout: a cart mapped onto a request and the parcels read back, with the cheapest cartons chosen. |
| [`fulfilment.php`](https://github.com/packvium/packvium-php/blob/main/examples/fulfilment.php) | An order from paid to labelled: a policy rule picks the service, the order is packed under its constraints, `validate` checks the plan, and each parcel is priced from a pinned tariff. |
| [`basic.php`](https://github.com/packvium/packvium-php/blob/main/examples/basic.php) | The smallest useful call: items in, placements out, and the three details in it that are easy to miss. |
| [`objectives.php`](https://github.com/packvium/packvium-php/blob/main/examples/objectives.php) | All seven objectives on scenes where they disagree, including the rate card that makes the heavier shipment the cheaper one, the one large item `maximum_volume` keeps where `default` keeps two small ones, and the lower bound a result states, loose or attained. |
| [`constraints.php`](https://github.com/packvium/packvium-php/blob/main/examples/constraints.php) | Upright-only, floor-only, non-stackable, top-load limits, and tags that keep two items out of the same box, plus how to read the reason an item was refused, and what `ground_contact_rule` and `max_stack_density` cost. |
| [`stacking_groups.php`](https://github.com/packvium/packvium-php/blob/main/examples/stacking_groups.php) | `stacking_group` and `accepts_stacking_groups`: glass that carries only glass or cartons, the column the rule costs, an old plan the validator flags, a rule that holds per contact and not down the column, and an unclassified item refused. |
| [`policy.php`](https://github.com/packvium/packvium-php/blob/main/examples/policy.php) | The request's `policy` block: `separate_tags` and `require_container_tag` rules selected by `facility` and dated by `as_of`, and the `policy_rule` reason that cites a rule as id@version. |
| [`limits.php`](https://github.com/packvium/packvium-php/blob/main/examples/limits.php) | A courier's refrigerated van and cargo bikes: obstacles built from `additional_boxes`, `max_items`, `tag_limits`, `eligible_container_tags` and `max_containers`, and what each one costs. |
| [`units.php`](https://github.com/packvium/packvium-php/blob/main/examples/units.php) | Why there are no floats anywhere: fractional inches, exact ticks, and the one-tick difference between a fit and a refusal. |
| [`serialization.php`](https://github.com/packvium/packvium-php/blob/main/examples/serialization.php) | The same request as JSON, the result in full with its `currency` and each `placement_id`, runners-up via `alternatives`, the signed rotations only a hull may use, and exactly which mistakes are refused and which are silently ignored. |
| [`errors.php`](https://github.com/packvium/packvium-php/blob/main/examples/errors.php) | A web handler that turns every refusal into a 422 naming the item and the value: each `InvalidRequestException` reason, the fixed-placement refusals, and the oversize order that is not an error at all. |
| [`reproducibility.php`](https://github.com/packvium/packvium-php/blob/main/examples/reproducibility.php) | `effortBudget` against `timeLimitMs` on four simulated hosts: a clock-stopped search that answers differently on each, a budget that answers the same on all of them, and how to read `termination`. |
| [`trucking.php`](https://github.com/packvium/packvium-php/blob/main/examples/trucking.php) | A van with two axle ratings, a rear door and three stops: the route-legal plan, axle loads, the unloading and loading order, what the driver can reach at the first stop, and what goes wrong without `stopIndex`. |
| [`fixed_placements.php`](https://github.com/packvium/packvium-php/blob/main/examples/fixed_placements.php) | Pack a trailer that already has four pallets on board: packing around them, the cost of one left in the wrong place, and the refusals when the record is impossible. |
| [`shapes.php`](https://github.com/packvium/packvium-php/blob/main/examples/shapes.php) | Items that are not their box: complementary wedges sharing one crate as `convex_hull`, and a cushion that compresses under load until the crush limit refuses it. |
| [`nested.php`](https://github.com/packvium/packvium-php/blob/main/examples/nested.php) | Units into cartons, cartons onto a pallet, in one call. |
| [`rebalancing.php`](https://github.com/packvium/packvium-php/blob/main/examples/rebalancing.php) | `WeightRebalancer::rebalance` after packing: two pallets of 294 and 120 kg evened out to 198 and 216 kg, each move checked by the independent validator, and nothing moved when there is nothing to balance. |
| [`packaging.php`](https://github.com/packvium/packvium-php/blob/main/examples/packaging.php) | Packaging that is not a rigid box: a crate overhanging its pallet deck, a gusseted mailer that holds a layer a flat one cannot, a box cut to measure that keeps room for void fill, `new NestedPacker(2)` letting the outer level choose the cartons, and a pouch standing on its bottom gusset. |
| [`intelligence.php`](https://github.com/packvium/packvium-php/blob/main/examples/intelligence.php) | Prove a carton change is worth publishing: two scenarios compared order by order, a proposal that refuses to exist on thin evidence, and a replay against held-out history where a cheaper packing your validator rejects still counts as a regression. |
| [`extensions.php`](https://github.com/packvium/packvium-php/blob/main/examples/extensions.php) | Rules the request has no field for: a custom placement constraint and container selector through `ExtensionRegistry`, a custom solution scorer, and why a rule everyone must obey belongs in the request instead. |
| [`commerce.php`](https://github.com/packvium/packvium-php/blob/main/examples/commerce.php) | Rate a shipment, apply an eligibility rule, and pin a catalog version. |
| [`execution.php`](https://github.com/packvium/packvium-php/blob/main/examples/execution.php) | Turn a result into dock instructions: solver facts kept apart from screen text, and a step order that is injected or absent. Byte-identical to the other three engines. |
| [`artifacts.php`](https://github.com/packvium/packvium-php/blob/main/examples/artifacts.php) | Hand a result to a system with no engine: one document with the plan, geometry and the request that produced it, exported as CSV and a printable HTML work order. Byte-identical to the other three engines. |
| [`revisions.php`](https://github.com/packvium/packvium-php/blob/main/examples/revisions.php) | Replan a half-loaded job: a missing item and a placement locked by its `placement_id`, a replan that keeps the locked item in place, a hash-chained record that notices an edit (the same digests as the other three engines), and a box already cut to measure offered back as stock. |

```bash
php examples/objectives.php
```

`limits.php`, `fixed_placements.php`, `nested.php` and `shapes.php` print byte for byte
what their [Python counterparts](https://github.com/packvium/packvium-python/tree/main/examples)
print. `trucking.php`, `errors.php`, `reproducibility.php` and `constraints.php` differ only
where a line names a PHP spelling (`stopIndex`, `allowedRotations`, `true`) or a
language's own exception class.

That is the cross-language contract this port is held to: identical placements for the
same request. The other examples print PHP values (`[0,1,180]` where Python prints
`(0, 1, 180)`), so their text differs even where their answers agree.

## What it covers

- Exact arithmetic. Length is measured in ticks of 1/16000 mm and weight in 1/8 µg, so no
  coordinate is a float and no placement depends on rounding.
- Constraints: weight and payload limits, permitted rotations, keep-upright, floor-only,
  non-stackable, top-load limits, minimum support ratio, tag incompatibility and
  per-container tag limits, item-count limits, clearance, obstacles built from unions of
  boxes, two-axle load limits, delivery stops and door access.
- Packaging that is not a rigid box: flat and gusseted bags, boxes cut to measure (with a
  void-fill reserve if you ask for one), pallets a load may overhang by a stated margin,
  and convex-hull items in all 24 orientations.
- Several solvers, chosen by problem shape and profile: regular-grid, layer, extreme-point,
  maximal-space and bounded exact search.
- Every solution is re-validated by logic independent of the search. Unplaced items come
  back with a reason code.
- A proof, or the distance to one. Under every built-in objective a result states
  `optimality.lower_bound`, except for a made-to-measure container. A complete result
  that attains it reports `optimal`, which proves no packing obeying the request's rules
  scores better; any other carries the gap to the bound (`gap_key`, `absolute_gap`,
  `relative_gap`).
- Deterministic. The same input, seed and effort budget produce the same result, and the
  result says when a clock, not the budget, stopped the search.
- Multi-container and nested packing. `new NestedPacker(K)` carries the K best carton sets
  up a level, so the pallet decides between them.
- Your own constraints, item orderings, candidate scorers, container selectors or complete
  solvers, registered through `ExtensionRegistry`.
- Loading and unloading order. `Packvium\Sequence` answers which placements a door can
  reach right now and gives a safe loading order, or an unloading order that empties each
  stop before the next.
- Work orders and portable artifacts. `Packvium\Execution\Plan` turns a result into an
  operator's step list; decode a result read from JSON with `json_decode($json, false)`, so
  an empty object stays an object and a malformed `score` is refused. `Packvium\Artifacts\OperationalArtifact` wraps that plan with
  geometry, display values and the request that produced it, and `ArtifactExports` writes
  it as canonical JSON, CSV or a self-contained HTML work order, byte for byte what the
  Python, Rust and JavaScript packages write.
- Items already in place, and replanning around them. A request's `fixed_placements` pins
  items to known positions before the solve: they keep their place, carry weight and
  support, and come back marked `fixed: true`. Every placement carries a `placement_id`,
  the same in every engine, which a fixed placement or a lock may quote.
  `Packvium\Revisions\PlanRevision` records what changed on the dock (a missing item, a
  substituted container, a lock, a verification) as an append-only chain linked by
  SHA-256, and derives the request the next plan solves.
- Carrier quotes, shipping rules and catalog versions through `Packvium\Commerce`.

## Documentation

| Document | Covers |
| --- | --- |
| [docs/GUARANTEES.md](https://github.com/packvium/packvium-php/blob/main/docs/GUARANTEES.md) | What is promised and what is not. Start here. |
| [docs/PUBLIC-API.md](https://github.com/packvium/packvium-php/blob/main/docs/PUBLIC-API.md) | Inputs, outputs and status semantics. |
| [docs/UNITS-AND-NUMERICS.md](https://github.com/packvium/packvium-php/blob/main/docs/UNITS-AND-NUMERICS.md) | Units, accepted input forms, rounding policy. |
| [docs/COMMERCE-API.md](https://github.com/packvium/packvium-php/blob/main/docs/COMMERCE-API.md) | Carrier rating, policy evaluation and catalog versions. |
| [docs/GUIDE.md](https://github.com/packvium/packvium-php/blob/main/docs/GUIDE.md) | Solver profiles, pricing, non-rigid packaging and plan revisions, by task. |
| [docs/ERRORS.md](https://github.com/packvium/packvium-php/blob/main/docs/ERRORS.md) | Every error a malformed request gets, and how to handle it. |
| [docs/UPGRADING.md](https://github.com/packvium/packvium-php/blob/main/docs/UPGRADING.md) | What can change for a caller in each 1.x release, and what to do. |

The constraint reference and the benchmarks are at [packvium.com](https://packvium.com).

## Requirements

PHP 7.3 or newer. No extensions required: `bcmath` and `gmp` are deliberately not
depended upon.

One package name covers the whole range. It carries two source trees, the canonical
PHP 8.2+ `src/` and `src-legacy/` generated from it by a pinned AST downgrade, and
`autoload.php` selects one by `PHP_VERSION_ID` before Composer's PSR-4 map gets a chance
to load the wrong one. PHP parses only what it loads.

There is no wrapper, no second package and nothing to configure. Namespaces, classes and
results are identical either way, and both trees are held to the same committed placement
results on every supported version.

PHP 7.3, 7.4, 8.0 and 8.1 are end-of-life and receive no upstream security fixes. Packvium
runs there so that an upgrade does not have to block your project, not so that it can be
postponed.

### Older PHP (7.3 to 8.1)

Two things differ from the quick start: one is PHP syntax your version does not have, the
other is how the downgraded tree represents enums.

- Named arguments need PHP 8.0. Pass arguments positionally, filling the defaults you
  skip: `Item::create('book', $dimensions, '450 g', 4)`.
- Enums are strings. Below 8.2 `PackingStatus`, `Rotation`, `SolverProfile`,
  `ShapeType` and `Rounding` are classes of string constants, so `$result->status` is the
  string `'feasible'` itself; there is no `->value`. `Rotation::LWH` is the string `'LWH'`.

```php
$result = (new Packer(PackingConfig::balanced(60000)))->pack(
    [Item::create('book', Dimensions::mm('210', '140', '30'), '450 g', 4)],
    [Container::create('box', Dimensions::mm('400', '300', '250'))]
);

echo $result->status, PHP_EOL;                 // feasible
foreach ($result->containers as $container) {
    foreach ($container->placements as $placement) {
        echo $placement->instance->id(), ' ', $placement->rotation, PHP_EOL;
    }
}
```

The array API (`ArrayCodec::pack`) takes and returns plain arrays of strings and integers,
so code written against it is the same on every version. The shipped examples are 8.2
code and are not meant to run below it.

### Rebuilding `src-legacy/`

The generator ships in this repository: `scripts/build_php74.py` (Python 3), the Rector
configuration in `tools/php-compat/rector.php`, and the Rector version pinned in
`tools/php-compat/composer.lock`. From a checkout of a release tag, with PHP 8.2+ and
Composer installed:

```bash
composer install --working-dir=tools/php-compat
python3 scripts/build_php74.py            # writes build/php-legacy/
python3 scripts/build_php74.py --verify   # checks the tree against its receipt
```

`build/php-legacy/src/` is then the tag's `src-legacy/`, byte for byte.

## The Packvium family

One request and result contract, implemented independently in four engines (Rust,
Python, PHP, JavaScript) and checked against each other on a shared fixture set. Python and
PHP are held to byte-identical canonical results; Rust and the JavaScript fallback are held
to independent validity and a per-fixture objective floor.
Pick the package for your stack; mixing them in one system is safe.

| Package | Install | Source |
| --- | --- | --- |
| Python: [`packvium`](https://pypi.org/project/packvium/) | `pip install packvium` | [packvium-python](https://github.com/packvium/packvium-python) |
| PHP: [`packvium/packvium`](https://packagist.org/packages/packvium/packvium) | `composer require packvium/packvium` | [packvium-php](https://github.com/packvium/packvium-php) |
| Rust: [`packvium`](https://crates.io/crates/packvium) | `packvium = "1.14"` | [packvium-rust](https://github.com/packvium/packvium-rust) |
| Node.js: [`@packvium/engine`](https://www.npmjs.com/package/@packvium/engine) | `npm install @packvium/engine` | [packvium-node](https://github.com/packvium/packvium-node) |
| Browser / WebAssembly: [`@packvium/browser`](https://www.npmjs.com/package/@packvium/browser) | `npm install @packvium/browser` | [packvium-wasm](https://github.com/packvium/packvium-wasm) |
| PHP FFI bridge: [`packvium/native-bridge`](https://packagist.org/packages/packvium/native-bridge) | `composer require packvium/native-bridge` | [packvium-php-bridge](https://github.com/packvium/packvium-php-bridge) |
| Python native selector: [`packvium-native`](https://pypi.org/project/packvium-native/) | `pip install 'packvium-native[native]'` | [packvium-python-adapter](https://github.com/packvium/packvium-python-adapter) |

## Contributing

See [CONTRIBUTING.md](https://github.com/packvium/packvium-php/blob/main/CONTRIBUTING.md).
Security reports go through the process in
[SECURITY.md](https://github.com/packvium/packvium-php/blob/main/SECURITY.md), not public
issues.

## Citation

If Packvium supports your research, cite it as software. GitHub's **Cite this repository**
button reads [`CITATION.cff`](https://github.com/packvium/packvium-php/blob/main/CITATION.cff), and
[`codemeta.json`](https://github.com/packvium/packvium-php/blob/main/codemeta.json) carries the same record in
CodeMeta form.

```bibtex
@software{packvium_php,
  author  = {{Packvium contributors}},
  title   = {Packvium for PHP},
  version = {1.14.0},
  license = {MIT},
  url     = {https://packvium.com}
}
```

## License

MIT. See [LICENSE](https://github.com/packvium/packvium-php/blob/main/LICENSE).
