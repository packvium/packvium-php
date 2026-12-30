<?php
declare(strict_types=1);
namespace Packvium\Support;

use Packvium\Domain\FlatBag;
use Packvium\Domain\HullShape;
use Packvium\Domain\MadeToMeasure;
use Packvium\Domain\Orientations;
use Packvium\Serialization\InvalidRequestException;
use Packvium\Unit\Length;
use Packvium\Unit\Weight;
use Packvium\Support\Internal\RareRequestRules;
use stdClass;

/**
 * The request schema's rules, walked over the decoded JSON before any model is built.
 *
 * Held to `packvium.request_errors.check_request`: the first violation wins, in the order every
 * engine follows -- units, output, currency, configuration, items, containers -- and is refused with the same
 * reason, JSON Pointer and message the reference raises.
 *
 * The request arrives from `json_decode(..., true)`, where `{}` and `[]` are the same empty
 * array, so an empty array is accepted wherever an object or a list is expected; a non-empty
 * list where an object is expected is the wrong type. O(size of the request).
 */
final class RequestRules
{
    public const SOLVER_PROFILES = ['fast', 'balanced', 'quality', 'exact_small'];
    public const OBJECTIVES = ['default', 'lowest_cost', 'shipping_cost', 'lowest_landed_cost', 'open_dimension_height', 'maximum_value', 'maximum_volume'];
    public const ACCESS_DIRECTIONS = ['+x', '-x', '+y', '-y', '+z', '-z'];
    /** The schema's closed vocabularies, each refused as `not_allowed` like the two above. */
    public const SOLVERS = ['grid', 'extreme_points', 'homogeneous_blocks', 'layer', 'maximal_spaces', 'exact_small'];
    public const LENGTH_UNITS = ['mm', 'cm', 'm', 'in', 'ft'];
    public const WEIGHT_UNITS = ['mg', 'g', 'kg', 'oz', 'lb'];
    public const GROUND_CONTACT_RULES = ['free', 'covered', 'single', 'multiple'];
    public const SHAPE_TYPES = ['rigid_cuboid', 'convex_hull', 'compressible'];

    /** Shared with `RequestObjects`, which walks the same fields over a request of objects. */
    public const CONFIGURATION_INTEGERS = [
        'time_limit_ms' => 1, 'alternatives' => 1, 'max_containers' => 1, 'exact_item_limit' => 1,
        'multi_start_orders' => 1, 'max_candidates_per_item' => 1, 'max_candidate_points' => 16,
        'container_plan_beam_width' => 1, 'container_plan_node_limit' => 1, 'dimensional_weight_divisor' => 1,
        // D-5: a seed is any exact integer, so its floor is the range's own.
        'seed' => -CanonicalJson::MAX_EXACT_MAGNITUDE,
    ];
    public const EFFORT_LIMITS = ['max_candidates_evaluated', 'max_placement_attempts', 'max_search_nodes', 'max_restarts'];
    /** Every key the request schema's `configuration` declares; it sets `additionalProperties: false`. */
    private const CONFIGURATION_FIELDS = [
        'alternatives', 'clearance', 'container_plan_beam_width', 'container_plan_node_limit',
        'dimensional_weight_divisor', 'dimensional_weight_length_unit', 'dimensional_weight_weight_unit',
        'effort_budget', 'exact_item_limit', 'max_candidate_points', 'max_candidates_per_item', 'max_containers',
        'minimum_support_ratio', 'multi_start_orders', 'objective', 'require_placement_coordinates', 'seed',
        'solver_profile', 'solvers', 'time_limit_ms',
    ];
    public const SIDES = ['length', 'width', 'height'];
    /** The item fields the request schema types `boolean`, in schema order. */
    private const ITEM_TAG_LISTS = ['tags', 'incompatible_tags', 'eligible_container_tags'];
    private const ITEM_BOOLEANS = ['keep_upright', 'stackable', 'must_be_on_floor'];
    /** Container fields a flat bag refuses, in reporting order (docs/DEFORMABLE-CONTAINERS.md). */
    public const BAG_EXCLUSIONS = ['obstacles', 'axles', 'access_directions', 'max_stack_density',
        'outer_dimensions', 'void_fill_reserve_ratio', 'made_to_measure', 'pallet_overhang_limit'];
    public const WEIGHT_UNIT = 'g';
    /**
     * The admission ceiling every engine refuses past: a length is a tick count
     * every engine holds exactly, JavaScript's `Number` included, and a box encloses no more than
     * the bound path can sum, so `volume x 10^6` stays inside Rust's `i128`.
     */
    public const MAX_LENGTH_TICKS = JsonValue::MAX_EXACT_MAGNITUDE;
    public const MAX_VOLUME_TICKS3 = '1000000000000000000000000000000';
    /**
     * A weight, and every item's weight times its quantity plus the heaviest tare, fit a signed
     * 64-bit integer, which is how this engine and Rust add a container's payload (R19-01).
     */
    public const MAX_WEIGHT_TICKS = \PHP_INT_MAX;
    /**
     * Every engine solves one instance per unit and lists each unpacked one, so the request's
     * units in all are capped where every engine can still answer (owner decision, 2026-12-16).
     */
    public const MAX_ITEM_UNITS = 1000000;

    /**
     * Refuse the request with its first violation, or return.
     *
     * @param mixed $data
     * @throws InvalidRequestException
     */
    public static function check($data): void
    {
        $request = self::objectAt($data, '');
        $unit = self::units(JsonValue::get($request, 'units'));
        self::output(JsonValue::get($request, 'output'));
        $currency = self::requestCurrency(JsonValue::get($request, 'currency'));
        self::configuration(JsonValue::get($request, 'configuration'), $unit);
        $items = self::requiredList($request, 'items', '');
        foreach ($items as $index => $raw) {
            self::item($raw, "/items/{$index}", $unit);
        }
        self::requireUniqueIds(self::identifiers($items), 'items');
        $containers = self::requiredList($request, 'containers', '');
        foreach ($containers as $index => $raw) {
            self::container($raw, "/containers/{$index}", $unit, $currency);
        }
        self::requireUniqueIds(self::identifiers($containers), 'containers');
        self::totalWeight(\array_map(
            static function ($item): array {
                return [self::weightOf($item, 'weight'), (int) (JsonValue::get($item, 'quantity') ?? 1)];
            },
            $items,
        ), \array_map(static function ($container) use ($unit): string {
            return self::heaviestTare($container, $unit);
        }, $containers));
        self::totalMoney($items, $containers, $unit);
        self::totalItemUnits(\array_map(static function ($item): int {
            return (int) (JsonValue::get($item, 'quantity') ?? 1);
        }, $items));
        self::totalBilled(JsonValue::get($request, 'configuration'), $items, $containers, $unit);
    }

    /** The objectives whose score bills a container at its dimensional weight. */
    public const BILLING_OBJECTIVES = ['shipping_cost', 'lowest_landed_cost'];

    /**
     * The largest box a carrier can measure for one container, in ticks: per axis the larger of
     * its declared outer size and its inner size, a pallet's footprint widened by twice its
     * overhang limit. Shared with `RequestObjects`. O(1).
     *
     * @param array{0:int,1:int,2:int} $inner
     * @param array{0:int,1:int,2:int}|null $outer
     * @param array{0:int,1:int} $overhang
     * @return array{0:string,1:string,2:string}
     */
    public static function billableBox(array $inner, ?array $outer, array $overhang): array
    {
        $frame = [
            BigInt::add((string) $inner[0], BigInt::multiply(2, $overhang[0])),
            BigInt::add((string) $inner[1], BigInt::multiply(2, $overhang[1])),
            (string) $inner[2],
        ];
        if ($outer === null) {
            return $frame;
        }
        $box = [];
        foreach ($frame as $axis => $side) {
            $box[] = BigInt::compare((string) $outer[$axis], $side) > 0 ? (string) $outer[$axis] : $side;
        }
        return $box;
    }

    /**
     * A box's dimensional weight in ticks, rounded down as `Dimensions::dimensionalWeight` rounds.
     *
     * @param array{0:string,1:string,2:string} $box
     */
    public static function dimensionalWeightTicks(array $box, int $divisor, string $lengthUnit, string $weightUnit): string
    {
        $perLength = Length::multiplier($lengthUnit);
        $numerator = BigInt::multiply(BigInt::multiply(BigInt::multiply($box[0], $box[1]), $box[2]), Weight::multiplier($weightUnit));
        return BigInt::divide($numerator, BigInt::multiply(BigInt::multiply(BigInt::multiply($perLength, $perLength), $perLength), $divisor));
    }

    /**
     * The most weight a billing score can sum, against `MAX_WEIGHT_TICKS`. Each container is
     * `[quantity or null, its billable box's dimensional weight plus its tare]`; an opened
     * container bills at most that or its tare plus what it carries, so every item's weight is
     * added once. At most `$itemCount` containers open, and at most `$maxContainers` when the
     * request sets one, the dearest types first, up to their quantity. Shared with
     * `RequestObjects`. O(c log c) for c containers, O(1) extra space for the cap.
     *
     * @param list<array{0:?int,1:string}> $containers
     */
    public static function totalBilledWeight(int $itemCount, string $itemWeight, array $containers, ?int $maxContainers = null): void
    {
        \usort($containers, static function (array $left, array $right): int {
            return BigInt::compare($right[1], $left[1]);
        });
        $remaining = $maxContainers === null ? $itemCount : \min($itemCount, $maxContainers);
        $total = $itemWeight;
        foreach ($containers as [$quantity, $billed]) {
            if ($remaining <= 0) {
                break;
            }
            $opened = $quantity === null ? $remaining : \min($quantity, $remaining);
            $total = BigInt::add($total, BigInt::multiply((string) $opened, $billed));
            $remaining -= $opened;
        }
        if (BigInt::compare($total, self::MAX_WEIGHT_TICKS) > 0) {
            throw self::refuse('above_maximum', '/containers', 'must bill at most ' . self::MAX_WEIGHT_TICKS
                . ' weight ticks in all across the containers the items can open');
        }
    }

    /**
     * @param list<mixed> $items
     * @param list<mixed> $containers
     */
    private static function totalBilled($configuration, array $items, array $containers, string $unit): void
    {
        $divisor = $configuration === null ? null : JsonValue::get($configuration, 'dimensional_weight_divisor');
        $objective = $configuration === null ? null : JsonValue::get($configuration, 'objective');
        if ($divisor === null || !\in_array($objective, self::BILLING_OBJECTIVES, true)) {
            return;
        }
        $lengthUnit = JsonValue::get($configuration, 'dimensional_weight_length_unit') ?? 'in';
        $weightUnit = JsonValue::get($configuration, 'dimensional_weight_weight_unit') ?? 'lb';
        $itemCount = 0;
        $itemWeight = '0';
        foreach ($items as $item) {
            $quantity = (int) (JsonValue::get($item, 'quantity') ?? 1);
            $itemCount += $quantity;
            $itemWeight = BigInt::add($itemWeight, BigInt::multiply(self::weightOf($item, 'weight'), $quantity));
        }
        $stock = [];
        foreach ($containers as $container) {
            $outer = JsonValue::get($container, 'outer_dimensions');
            $limit = JsonValue::get($container, 'pallet_overhang_limit');
            $overhang = $limit === null ? [0, 0] : [
                MeasureReading::ticks(JsonValue::get($limit, 'length'), Length::class, $unit),
                MeasureReading::ticks(JsonValue::get($limit, 'width'), Length::class, $unit),
            ];
            $box = self::billableBox(self::sideTicks(JsonValue::get($container, 'inner_dimensions'), $unit),
                $outer === null ? null : self::sideTicks($outer, $unit), $overhang);
            $quantity = JsonValue::get($container, 'quantity');
            $stock[] = [$quantity === null ? null : (int) $quantity, BigInt::add(
                self::dimensionalWeightTicks($box, (int) $divisor, $lengthUnit, $weightUnit),
                self::heaviestTare($container, $unit),
            )];
        }
        $cap = JsonValue::get($configuration, 'max_containers');
        self::totalBilledWeight($itemCount, $itemWeight, $stock, $cap === null ? null : (int) $cap);
    }

    /**
     * The items' quantities in all against `MAX_ITEM_UNITS`, checked before any solver makes one
     * instance per unit. Stops at the first quantity that passes it, so the running total never
     * leaves an `int`. Shared with `RequestObjects`. O(items).
     *
     * @param list<int> $quantities
     */
    public static function totalItemUnits(array $quantities): void
    {
        $total = 0;
        foreach ($quantities as $quantity) {
            $total += $quantity;
            if ($total > self::MAX_ITEM_UNITS) {
                throw self::refuse('above_maximum', '/items', 'must hold at most ' . self::MAX_ITEM_UNITS . ' units in all');
            }
        }
    }

    /**
     * M3: the most money the containers `$itemCount` items can open could sum to in a packing
     * score, against `MAX_EXACT_MAGNITUDE` -- container cost first, then the landed charge. Each
     * container is `[quantity or null, dearest cost_minor string, dearest landed charge string]`.
     * Shared with `RequestObjects`. O(c log c) for c containers.
     *
     * @param list<array{0:?int,1:string,2:string}> $containers
     */
    public static function totalMoneyMinor(int $itemCount, array $containers): void
    {
        foreach ([1 => 'must cost', 2 => 'must bill'] as $position => $message) {
            $ordered = $containers;
            \usort($ordered, static function (array $left, array $right) use ($position): int {
                return BigInt::compare($right[$position], $left[$position]);
            });
            $remaining = $itemCount;
            $total = '0';
            foreach ($ordered as $entry) {
                if ($remaining <= 0) {
                    break;
                }
                $quantity = $entry[0];
                $opened = $quantity === null ? $remaining : \min($quantity, $remaining);
                $total = BigInt::add($total, BigInt::multiply((string) $opened, $entry[$position]));
                $remaining -= $opened;
            }
            if (BigInt::compare($total, CanonicalJson::MAX_EXACT_MAGNITUDE) > 0) {
                throw self::refuse('above_maximum', '/containers', "{$message} at most "
                    . CanonicalJson::MAX_EXACT_MAGNITUDE
                    . ' minor units in all across the containers the items can open');
            }
        }
    }

    /**
     * @param list<mixed> $items
     * @param list<mixed> $containers
     */
    private static function totalMoney(array $items, array $containers, string $unit): void
    {
        $itemCount = 0;
        foreach ($items as $item) {
            $itemCount += (int) (JsonValue::get($item, 'quantity') ?? 1);
        }
        $stock = [];
        foreach ($containers as $container) {
            $fee = (int) (JsonValue::get($container, 'cost_minor') ?? 0);
            $machine = JsonValue::get($container, 'made_to_measure');
            $cost = $machine === null
                ? (string) $fee
                : MadeToMeasure::boxCostFor(
                    (int) (JsonValue::get($machine, 'cost_per_square_metre_minor') ?? 0),
                    $fee,
                    self::sideTicks(JsonValue::get($container, 'inner_dimensions'), $unit),
                );
            $table = JsonValue::get($container, 'rate_table');
            $prices = $table === null ? null : JsonValue::get($table, 'prices_minor');
            $landed = !\is_array($prices) || $prices === []
                ? '0'
                : self::topBracketLandedMinor(
                    \array_map('intval', $prices),
                    (int) (JsonValue::get($table, 'minimum_charge_minor') ?? 0),
                    (int) (JsonValue::get($table, 'fuel_surcharge_permille') ?? 0),
                );
            $quantity = JsonValue::get($container, 'quantity');
            $stock[] = [$quantity === null ? null : (int) $quantity, $cost, $landed];
        }
        self::totalMoneyMinor($itemCount, $stock);
    }

    /**
     * Every item's weight times its quantity, plus the heaviest tare, against `MAX_WEIGHT_TICKS`:
     * no container's gross weight can pass it. A made-to-measure container's tare is its largest
     * box's. Shared with `RequestObjects`. O(items + containers).
     *
     * @param list<array{0:int,1:int}> $itemWeights weight ticks and quantity
     * @param list<string> $tares
     */
    public static function totalWeight(array $itemWeights, array $tares): void
    {
        $total = '0';
        foreach ($tares as $tare) {
            $total = BigInt::compare($tare, $total) > 0 ? $tare : $total;
        }
        foreach ($itemWeights as [$weight, $quantity]) {
            $total = BigInt::add($total, BigInt::multiply($weight, $quantity));
        }
        if (BigInt::compare($total, self::MAX_WEIGHT_TICKS) > 0) {
            throw self::refuse('above_maximum', '/items', 'must weigh at most ' . self::MAX_WEIGHT_TICKS . ' ticks in all, with the heaviest tare');
        }
    }

    /**
     * The most one container of this type can weigh empty, in ticks: its declared tare, and with a
     * machine the board of its largest box as well. O(1).
     *
     * @param mixed $container
     */
    private static function heaviestTare($container, string $unit): string
    {
        $declared = self::weightOf($container, 'tare_weight');
        $machine = JsonValue::get($container, 'made_to_measure');
        return $machine === null ? (string) $declared : self::largestBoxTare(self::weightOf($machine, 'tare_per_square_metre'),
            $declared, self::sideTicks(JsonValue::get($container, 'inner_dimensions'), $unit));
    }

    /**
     * What the largest box a machine cuts weighs empty: the declared tare plus its board at `$rate`
     * ticks per square metre, rounded up. Weight grows with every side, so the machine maximum
     * bounds every box it cuts. Shared with `RequestObjects`. O(1).
     *
     * @param array{0:int,1:int,2:int} $largest
     */
    public static function largestBoxTare(int $rate, int $declaredTare, array $largest): string
    {
        return BigInt::add((string) $declaredTare, MadeToMeasure::perSquareMetre($rate, MadeToMeasure::surfaceArea($largest)));
    }

    /** @param mixed $holder */
    private static function weightOf($holder, string $name): int
    {
        $value = JsonValue::get($holder, $name);
        return $value === null ? 0 : MeasureReading::ticks($value, Weight::class, self::WEIGHT_UNIT);
    }

    /** The RFC 6901 pointer to one member, escaping `~` and `/` in its name. */
    public static function pointer(string $base, string $name): string
    {
        return $base . '/' . \str_replace(['~', '/'], ['~0', '~1'], $name);
    }

    // -------------------------------------------------------------------------- the rules

    /** @param mixed $raw */
    private static function units($raw): string
    {
        if ($raw === null) {
            return 'mm';
        }
        $units = self::objectAt($raw, '/units');
        // `{"length": "cm", "weight": "kg"}` used to read every bare weight as grams.
        self::knownFields($units, '/units', ['length']);
        $length = JsonValue::get($units, 'length');
        if ($length === null) {
            return 'mm';
        }
        if (!\is_string($length) || !MeasureReading::knowsUnit(Length::class, $length)) {
            throw self::refuse('invalid_unit', '/units/length', 'has an unknown unit ' . CanonicalJson::spelling($length));
        }
        return $length;
    }

    /** @param mixed $raw */
    private static function output($raw): void
    {
        if ($raw === null) {
            return;
        }
        $output = self::objectAt($raw, '/output');
        self::optionalOneOf($output, 'length_unit', '/output', self::LENGTH_UNITS);
        self::optionalOneOf($output, 'weight_unit', '/output', self::WEIGHT_UNITS);
    }

    /** @param mixed $raw */
    private static function configuration($raw, string $unit): void
    {
        if ($raw === null) {
            return;
        }
        $where = '/configuration';
        $configuration = self::objectAt($raw, $where);
        self::knownFields($configuration, $where, self::CONFIGURATION_FIELDS);
        self::optionalOneOf($configuration, 'solver_profile', $where, self::SOLVER_PROFILES);
        self::optionalOneOf($configuration, 'objective', $where, self::OBJECTIVES);
        self::optionalEachOneOf($configuration, 'solvers', $where, self::SOLVERS);
        self::optionalOneOf($configuration, 'dimensional_weight_length_unit', $where, self::LENGTH_UNITS);
        self::optionalOneOf($configuration, 'dimensional_weight_weight_unit', $where, self::WEIGHT_UNITS);
        foreach (self::CONFIGURATION_INTEGERS as $name => $minimum) {
            self::optionalInteger($configuration, $name, $where, $minimum);
        }
        self::optionalRatio($configuration, 'minimum_support_ratio', $where, 1);
        self::optionalMeasure($configuration, 'clearance', $where, Length::class, $unit);
        self::optionalBoolean($configuration, 'require_placement_coordinates', $where);
        $effort = JsonValue::get($configuration, 'effort_budget');
        if ($effort !== null) {
            $budget = self::objectAt($effort, "{$where}/effort_budget");
            self::knownFields($budget, "{$where}/effort_budget", self::EFFORT_LIMITS);
            foreach (self::EFFORT_LIMITS as $name) {
                self::optionalInteger($budget, $name, "{$where}/effort_budget", 1);
            }
        }
    }

    /**
     * A nested copy sinks by less than its own height, or it would vanish into the one below
     *. Both measures have passed their own rules already. O(1).
     *
     * @param stdClass|array<array-key,mixed> $item
     */
    private static function nestingBelowHeight($item, string $where, string $unit): void
    {
        $nesting = JsonValue::get($item, 'nesting_height');
        if ($nesting === null) {
            return;
        }
        $height = JsonValue::get(JsonValue::get($item, 'dimensions'), 'height');
        if (MeasureReading::ticks($nesting, Length::class, $unit) >= MeasureReading::ticks($height, Length::class, $unit)) {
            throw self::refuse('invalid_value', "{$where}/nesting_height", "must be less than the item's height");
        }
    }

    /** @param mixed $raw */
    private static function item($raw, string $where, string $unit): void
    {
        $item = self::objectAt($raw, $where);
        self::requiredString($item, 'id', $where);
        self::optionalInteger($item, 'quantity', $where, 1);
        self::dimensions(self::required($item, 'dimensions', $where), "{$where}/dimensions", $unit);
        self::optionalMeasure($item, 'weight', $where, Weight::class, self::WEIGHT_UNIT);
        self::optionalMeasure($item, 'max_top_load', $where, Weight::class, self::WEIGHT_UNIT);
        self::optionalMeasure($item, 'nesting_height', $where, Length::class, $unit);
        self::nestingBelowHeight($item, $where, $unit);
        self::optionalInteger($item, 'max_stacked_items', $where, 1);
        self::optionalInteger($item, 'stop_index', $where, 0);
        self::optionalInteger($item, 'value', $where, 0);
        self::optionalInteger($item, 'max_compression_pressure_kpa', $where, 0);
        self::optionalRatio($item, 'minimum_support_ratio', $where, 1);
        self::optionalRatio($item, 'compression_ratio', $where, null);
        $stackingGroup = JsonValue::get($item, 'stacking_group');
        if ($stackingGroup !== null) {
            self::stackingGroupName($stackingGroup, "{$where}/stacking_group");
        }
        $accepts = JsonValue::get($item, 'accepts_stacking_groups');
        if ($accepts !== null) {
            foreach (self::listAt($accepts, "{$where}/accepts_stacking_groups") as $index => $name) {
                self::stackingGroupName($name, "{$where}/accepts_stacking_groups/{$index}");
            }
        }
        self::optionalAllowedRotations($item, $where);
        self::optionalOneOf($item, 'ground_contact_rule', $where, self::GROUND_CONTACT_RULES);
        self::optionalOneOf($item, 'shape_type', $where, self::SHAPE_TYPES);
        self::optionalHullVertexCount($item, $where);
        foreach (self::ITEM_TAG_LISTS as $name) {
            self::optionalTagList($item, $name, $where);
        }
        foreach (self::ITEM_BOOLEANS as $name) {
            self::optionalBoolean($item, $name, $where);
        }
        $listed = JsonValue::get($item, 'allowed_rotations');
        if ($listed !== null) {
            $upright = JsonValue::get($item, 'keep_upright') === true;
            foreach ($listed as $code) {
                if (!$upright || \in_array($code, Orientations::UPRIGHT_CODES, true)) {
                    return;
                }
            }
            throw self::refuse('invalid_value', "{$where}/allowed_rotations", 'must allow at least one rotation after keep_upright');
        }
    }

    /**
     * A list of tags, each a string; an empty tag is a tag like any other. O(len(list)).
     *
     * @param stdClass|array<array-key,mixed> $owner
     */
    private static function optionalTagList($owner, string $name, string $where): void
    {
        $tags = JsonValue::get($owner, $name);
        if ($tags === null) {
            return;
        }
        foreach (self::listAt($tags, "{$where}/{$name}") as $index => $tag) {
            if (!\is_string($tag)) {
                throw self::refuse('wrong_type', "{$where}/{$name}/{$index}", 'must be a string');
            }
        }
    }

    /**
     * Only the count: the cap exists so no per-vertex work runs on an oversized hull. O(1).
     *
     * @param stdClass|array<array-key,mixed> $item
     */
    private static function optionalHullVertexCount($item, string $where): void
    {
        $vertices = JsonValue::get($item, 'hull_vertices');
        if ($vertices === null) {
            return;
        }
        $field = "{$where}/hull_vertices";
        if (\count(self::listAt($vertices, $field)) > HullShape::MAXIMUM_VERTICES) {
            throw self::refuse('above_maximum', $field, 'must have at most ' . HullShape::MAXIMUM_VERTICES . ' vertices');
        }
    }

    /**
     * Each code from the item's vocabulary (1.10): all 24 for a hull, the six legacy codes for
     * anything else, where a signed code is a rule broken rather than an unknown word. The shape
     * is read as written, so a shape no engine knows is not a hull. O(len(list)).
     *
     * @param stdClass|array<array-key,mixed> $item
     */
    private static function optionalAllowedRotations($item, string $where): void
    {
        $value = JsonValue::get($item, 'allowed_rotations');
        if ($value === null) {
            return;
        }
        $hull = JsonValue::get($item, 'shape_type') === 'convex_hull';
        foreach (self::listAt($value, "{$where}/allowed_rotations") as $index => $code) {
            $refusal = self::orientationRefusal($code, $hull);
            if ($refusal !== null) {
                throw self::refuse($refusal[0], "{$where}/allowed_rotations/{$index}", $refusal[1]);
            }
        }
    }

    /**
     * Why `$value` cannot orient an item of this shape, as `[reason, detail]`, or null when it
     * can (`Orientations::refusalReason`). `$where` names the value inside the detail, the way a
     * fixed placement or a revision event words its own refusals. Shared by every field that
     * names a requested item's orientation. O(1).
     *
     * @param mixed $value
     * @return array{0:string,1:string}|null
     */
    public static function orientationRefusal($value, bool $hull, string $where = ''): ?array
    {
        $reason = Orientations::refusalReason($value, $hull);
        if ($reason === null) {
            return null;
        }
        if ($reason === 'invalid_value') {
            $signed = Orientations::SIGNED_CODE_NEEDS_A_HULL;
            return [$reason, $where === '' ? $signed : "{$where}: {$signed}"];
        }
        $rule = 'must be one of ' . CanonicalJson::spelling(Orientations::vocabulary($hull));
        return [$reason, $where === '' ? $rule : "{$where} {$rule}"];
    }

    /** @param mixed $value */
    public static function stackingGroupName($value, string $field): void
    {
        if (!\is_string($value)) {
            throw self::refuse('wrong_type', $field, 'must be a string');
        }
        if ($value === '') {
            throw self::refuse('invalid_value', $field, 'must not be empty');
        }
    }

    /**
     * The request's `currency`, absent when null, or refused. O(1).
     *
     * @param mixed $raw
     */
    private static function requestCurrency($raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        self::currencyCode($raw, '/currency');
        return (string) $raw;
    }

    /**
     * An ISO 4217 shape, `^[A-Z]{3}$`, with no code list: the engines never convert, so a code
     * they do not know is still one they can echo (docs/SERIALIZATION.md). ASCII letters only,
     * and `\z` rather than `$`, which would let a trailing newline through. Shared with
     * `RequestObjects`. O(1).
     *
     * @param mixed $value
     */
    public static function currencyCode($value, string $field): void
    {
        if (!\is_string($value)) {
            throw self::refuse('wrong_type', $field, 'must be a string');
        }
        if (\preg_match('/\A[A-Z]{3}\z/', $value) !== 1) {
            throw self::refuse('invalid_value', $field, 'must be three capital letters (ISO 4217)');
        }
    }

    /**
     * A rate table prices in the request's currency or says nothing: a table in another one
     * would be ranked as though its minor units were the request's. Shared with
     * `RequestObjects`. O(1).
     *
     * @param mixed $value
     */
    public static function rateTableCurrency($value, string $field, ?string $currency): void
    {
        self::currencyCode($value, $field);
        if ($currency === null) {
            throw self::refuse('missing_field', '/currency', 'is required when a rate_table declares a currency');
        }
        if ($value !== $currency) {
            throw self::refuse('not_allowed', $field, 'must equal the request currency ' . CanonicalJson::spelling($currency));
        }
    }

    /** @param mixed $raw */
    private static function container($raw, string $where, string $unit, ?string $currency): void
    {
        $container = self::objectAt($raw, $where);
        self::requiredString($container, 'id', $where);
        self::optionalInteger($container, 'quantity', $where, 1);
        self::dimensions(self::required($container, 'inner_dimensions', $where), "{$where}/inner_dimensions", $unit);
        $outer = JsonValue::get($container, 'outer_dimensions');
        if ($outer !== null) {
            self::dimensions($outer, "{$where}/outer_dimensions", $unit);
        }
        foreach (['tare_weight', 'max_payload', 'max_stack_density'] as $name) {
            self::optionalMeasure($container, $name, $where, Weight::class, self::WEIGHT_UNIT);
        }
        self::optionalInteger($container, 'max_items', $where, 1);
        self::optionalInteger($container, 'cost_minor', $where, 0);
        self::optionalRatio($container, 'void_fill_reserve_ratio', $where, 1);
        $accessDirections = JsonValue::get($container, 'access_directions');
        if ($accessDirections !== null) {
            self::accessDirections($accessDirections, "{$where}/access_directions");
        }
        $tagLimits = JsonValue::get($container, 'tag_limits');
        if ($tagLimits !== null) {
            self::tagLimits($tagLimits, "{$where}/tag_limits");
        }
        self::optionalTagList($container, 'tags', $where);
        $rateTable = JsonValue::get($container, 'rate_table');
        if ($rateTable !== null) {
            RareRequestRules::rateTable(self::bridge(), $rateTable, "{$where}/rate_table", $currency);
        }
        $obstacles = JsonValue::get($container, 'obstacles');
        if ($obstacles !== null) {
            RareRequestRules::obstacles(self::bridge(), $obstacles, "{$where}/obstacles", $unit, self::sideTicks(JsonValue::get($container, 'inner_dimensions'), $unit));
        }
        $boundary = JsonValue::get($container, 'deformable_boundary');
        if ($boundary !== null) {
            RareRequestRules::deformableBoundary(self::bridge(), $container, $boundary, $where, $unit);
        }
        $machine = JsonValue::get($container, 'made_to_measure');
        if ($machine !== null) {
            RareRequestRules::madeToMeasure(self::bridge(), $container, $machine, $where, $unit);
        }
        $limit = JsonValue::get($container, 'pallet_overhang_limit');
        if ($limit !== null) {
            RareRequestRules::palletOverhangLimit(self::bridge(), $container, $limit, $where, $unit);
        }
        $axles = JsonValue::get($container, 'axles');
        if ($axles !== null) {
            RareRequestRules::axles(self::bridge(), $container, $axles, $where, $unit);
        }
    }

    /**
     * @param stdClass|array<array-key,mixed> $sides
     * @return array{0:int,1:int,2:int}
     */
    private static function sideTicks($sides, string $unit): array
    {
        $ticks = [];
        foreach (self::SIDES as $side) {
            $ticks[] = MeasureReading::ticks(JsonValue::get($sides, $side), Length::class, $unit);
        }
        return $ticks;
    }

    /**
     * An empty obstacle list and a zero reserve change nothing, so only they are let through.
     *
     * @param mixed $value
     */
    public static function setBesideABag(string $name, $value): bool
    {
        if ($name === 'obstacles') {
            return $value !== null && $value !== [];
        }
        if ($name === 'void_fill_reserve_ratio') {
            return $value !== null && $value > 0;
        }
        return $value !== null;
    }

    /** @param mixed $raw */
    private static function accessDirections($raw, string $where): void
    {
        self::eachOneOf($raw, $where, self::ACCESS_DIRECTIONS);
    }

    /**
     * @param stdClass|array<array-key,mixed> $object
     * @param list<string> $allowed
     */
    private static function optionalOneOf($object, string $name, string $where, array $allowed): void
    {
        $value = JsonValue::get($object, $name);
        if ($value !== null) {
            self::oneOf($value, "{$where}/{$name}", $allowed);
        }
    }

    /**
     * @param stdClass|array<array-key,mixed> $object
     * @param list<string> $allowed
     */
    private static function optionalEachOneOf($object, string $name, string $where, array $allowed): void
    {
        $value = JsonValue::get($object, $name);
        if ($value !== null) {
            self::eachOneOf($value, "{$where}/{$name}", $allowed);
        }
    }

    /**
     * @param mixed $raw
     * @param list<string> $allowed
     */
    private static function eachOneOf($raw, string $where, array $allowed): void
    {
        foreach (self::listAt($raw, $where) as $index => $value) {
            self::oneOf($value, "{$where}/{$index}", $allowed);
        }
    }

    /**
     * @param mixed $value
     * @param list<string> $allowed
     */
    private static function oneOf($value, string $field, array $allowed): void
    {
        if (!\in_array($value, $allowed, true)) {
            throw self::refuse('not_allowed', $field, 'must be one of ' . CanonicalJson::spelling($allowed));
        }
    }

    /**
     * A box's three sides, each a measure; a box that holds or is something has no empty side
     *, while a made-to-measure step states its own rule for zero.
     *
     * @param mixed $raw
     */
    private static function dimensions($raw, string $where, string $unit, bool $positive = true): void
    {
        $sides = self::objectAt($raw, $where);
        foreach (self::SIDES as $side) {
            $value = self::required($sides, $side, $where);
            self::measure($value, "{$where}/{$side}", Length::class, $unit);
            if ($positive && MeasureReading::ticks($value, Length::class, $unit) === 0) {
                throw self::refuse('invalid_value', "{$where}/{$side}", 'must be positive');
            }
        }
        self::enclosure(self::sideTicks($sides, $unit), $where);
    }

    /**
     * A box's sides in ticks, held to the admission ceiling as the request spells them: each
     * side, then what they enclose. Shared with `RequestObjects`. O(1).
     *
     * @param array{0:int,1:int,2:int} $sides
     */
    public static function box(array $sides, string $where): void
    {
        foreach (self::SIDES as $index => $side) {
            self::lengthTicks($sides[$index], "{$where}/{$side}");
        }
        self::enclosure($sides, $where);
    }

    /** A length the object path holds as ticks, against `MAX_LENGTH_TICKS`. */
    public static function lengthTicks(int $ticks, string $field): void
    {
        if ($ticks > self::MAX_LENGTH_TICKS) {
            throw self::tooLong($field);
        }
    }

    /** @param array{0:int,1:int,2:int} $sides */
    private static function enclosure(array $sides, string $where): void
    {
        [$length, $width, $height] = $sides;
        if (BigInt::compare(BigInt::multiply(BigInt::multiply($length, $width), $height), self::MAX_VOLUME_TICKS3) > 0) {
            throw self::refuse('above_maximum', $where, 'must enclose at most 10^30 cubic ticks');
        }
    }

    /**
     * Code-point order, as every engine walks them: a JavaScript object puts integer-like keys
     * first, so insertion order would name a different bad tag there. `strcmp` on the names'
     * strings -- PHP made `"10"` the key 10 -- is UTF-8 byte order, which is code-point order.
     * O(t log t) for t tags.
     *
     * @param mixed $raw
     */
    private static function tagLimits($raw, string $where): void
    {
        $members = JsonValue::members(self::objectAt($raw, $where));
        \usort($members, static function (array $left, array $right): int {
            return \strcmp($left[0], $right[0]);
        });
        foreach ($members as [$tag, $limit]) {
            self::integer($limit, self::pointer($where, $tag), 1);
        }
    }

    /**
     * The dearest bracket's landed cost, fuel surcharge included, must stay an exact integer
     * (M1): `base = max(dearest price, minimum charge)`, `landed = base + ceil(base * permille / 1000)`,
     * in decimal-string arithmetic because the product of two values near 2^53 passes PHP_INT_MAX.
     * A table with no prices is left to the rules that refuse it. O(p) for p prices.
     *
     * @param list<int> $prices every field already passed its own check
     */
    /**
     * The most one container on this table can be billed, fuel surcharge included; `'0'` for a
     * table with no prices. Shared with `RequestObjects`. O(p) for p prices.
     *
     * @param list<int> $prices
     */
    public static function topBracketLandedMinor(array $prices, int $minimumCharge, int $fuelSurchargePermille): string
    {
        if ($prices === []) {
            return '0';
        }
        $base = (string) \max(\max($prices), $minimumCharge);
        $product = BigInt::multiply($base, (string) $fuelSurchargePermille);
        $quotient = BigInt::divide($product, '1000');
        $exact = BigInt::compare(BigInt::multiply($quotient, '1000'), $product) === 0;
        return BigInt::add($base, $exact ? $quotient : BigInt::add($quotient, '1'));
    }

    public static function rateTableCeiling(array $prices, int $minimumCharge, int $fuelSurchargePermille, string $where): void
    {
        if (BigInt::compare(self::topBracketLandedMinor($prices, $minimumCharge, $fuelSurchargePermille), CanonicalJson::MAX_EXACT_MAGNITUDE) > 0) {
            throw self::refuse('above_maximum', $where, 'must price its top bracket at most '
                . CanonicalJson::MAX_EXACT_MAGNITUDE . ' minor units with the fuel surcharge');
        }
    }

    /** @param mixed $raw */
    /** @param mixed $value */
    public static function integer($value, string $field, int $minimum): void
    {
        $number = JsonValue::integer($value);
        if ($number === null) {
            self::refuseNonInteger($value, $field, $minimum);
        }
        if ($number < $minimum) {
            throw self::refuse('below_minimum', $field, "must be at least {$minimum}");
        }
    }

    /**
     * A whole number past 2^53 - 1 is out of range, not mistyped: say which way. `json_decode`
     * keeps such a number an integer up to PHP_INT_MAX and makes it a float beyond, and both
     * are the same whole number to the caller.
     *
     * @param mixed $value
     * @return never
     */
    private static function refuseNonInteger($value, string $field, int $minimum): void
    {
        $whole = \is_int($value) || (\is_float($value) && \is_finite($value) && \floor($value) === $value);
        if ($whole && $value < $minimum) {
            throw self::refuse('below_minimum', $field, "must be at least {$minimum}");
        }
        if ($whole) {
            throw self::refuse('above_maximum', $field, 'must be at most ' . CanonicalJson::MAX_EXACT_MAGNITUDE);
        }
        throw self::refuse('wrong_type', $field, 'must be an integer');
    }

    /** @param mixed $value */
    public static function ratio($value, string $field, ?int $maximum): void
    {
        if (!\is_int($value) && !\is_float($value)) {
            throw self::refuse('wrong_type', $field, 'must be a number');
        }
        if ($value < 0) {
            throw self::refuse('below_minimum', $field, 'must be at least 0');
        }
        if ($maximum !== null && $value > $maximum) {
            throw self::refuse('above_maximum', $field, "must be at most {$maximum}");
        }
    }

    /**
     * A measure is an integer, a string or `{value, unit}`, and never negative.
     *
     * @param mixed $value
     * @param class-string<Length>|class-string<Weight> $kind
     */
    private static function measure($value, string $field, string $kind, string $unit): void
    {
        $length = $kind === Length::class;
        $scalar = \is_int($value) || \is_string($value)
            || (\is_float($value) && (JsonValue::integer($value) !== null || MeasureReading::isWholeBeyondExact($value)));
        if (!$scalar && !self::isMeasureObject($value)) {
            throw self::refuse('wrong_type', $field, 'must be a measure');
        }
        if (!$scalar) {
            if (!JsonValue::has($value, 'value')) {
                throw self::refuse('wrong_type', $field, 'must be a measure');
            }
            $stated = JsonValue::has($value, 'unit') ? JsonValue::get($value, 'unit') : $unit;
            if (!\is_string($stated) || !MeasureReading::knowsUnit($kind, $stated)) {
                throw self::refuse('invalid_unit', $field, 'has an unknown unit ' . CanonicalJson::spelling($stated));
            }
        }
        $amount = $scalar ? $value : JsonValue::get($value, 'value');
        $fractional = \is_float($amount) && JsonValue::integer($amount) === null && !MeasureReading::isWholeBeyondExact($amount);
        if (\is_bool($amount) || $fractional) {
            throw self::refuse('wrong_type', $field, 'must be a measure');
        }
        if ($length && MeasureReading::isWholeBeyondExact($amount)) {
            throw $amount < 0 ? self::refuse('negative_measure', $field, 'cannot be negative') : self::tooLong($field);
        }
        // Past 2^53 - 1 JavaScript has already rounded a JSON number before it reads it, so a
        // weight that large is written as a string, which every engine reads exactly.
        if (!$length && MeasureReading::isWholeBeyondExact($amount)) {
            throw $amount < 0 ? self::refuse('negative_measure', $field, 'cannot be negative') : self::refuse('invalid_value', $field, 'must be written as a string past ' . JsonValue::MAX_EXACT_MAGNITUDE);
        }
        $verdict = MeasureReading::verdict($value, $kind, $unit);
        if ($verdict === MeasureReading::NEGATIVE) {
            throw self::refuse('negative_measure', $field, 'cannot be negative');
        }
        if ($length && ($verdict === MeasureReading::TOO_LARGE
            || ($verdict === MeasureReading::READABLE && MeasureReading::ticks($value, $kind, $unit) > self::MAX_LENGTH_TICKS))) {
            throw self::tooLong($field);
        }
        if (!$length && $verdict === MeasureReading::TOO_LARGE) {
            throw self::refuse('above_maximum', $field, 'must be at most ' . self::MAX_WEIGHT_TICKS . ' ticks');
        }
        if ($verdict !== MeasureReading::READABLE) {
            throw self::refuse('wrong_type', $field, 'must be a measure');
        }
    }

    private static function tooLong(string $field): InvalidRequestException
    {
        return self::refuse('above_maximum', $field, 'must be at most ' . self::MAX_LENGTH_TICKS . ' ticks');
    }

    /**
     * An object measure; the empty array is `{}` here, which has no `value` and is refused
     * as a measure either way.
     *
     * @param mixed $value
     */
    private static function isMeasureObject($value): bool
    {
        return $value instanceof stdClass || (\is_array($value) && !JsonValue::isList($value));
    }

    /**
     * The schema closes this object: a key it does not name is refused, never ignored. The
     * first unknown key in code-point order is named, the order every engine can share.
     *
     * @param stdClass|array<array-key,mixed> $object
     * @param list<string> $known
     */
    private static function knownFields($object, string $where, array $known): void
    {
        $unknown = JsonValue::namesOutside($object, $known);
        if ($unknown !== []) {
            throw self::refuse('not_allowed', self::pointer($where, $unknown[0]), 'is not a known field');
        }
    }

    /**
     * @param mixed $value
     * @return stdClass|array<array-key,mixed>
     */
    private static function objectAt($value, string $field)
    {
        if ($value instanceof stdClass || $value === [] || (\is_array($value) && !JsonValue::isList($value))) {
            return $value;
        }
        throw self::refuse('wrong_type', $field, 'must be an object');
    }

    /**
     * @param mixed $value
     * @return list<mixed>
     */
    private static function listAt($value, string $field): array
    {
        if (!JsonValue::isList($value)) {
            throw self::refuse('wrong_type', $field, 'must be a list');
        }
        return $value;
    }

    // --------------------------------------------------------------------------- plumbing

    /**
     * An optional member: absent and null are the default; anything else must pass.
     *
     * @param stdClass|array<array-key,mixed> $object
     */
    private static function optionalInteger($object, string $name, string $where, int $minimum): void
    {
        $value = JsonValue::get($object, $name);
        if ($value !== null) {
            self::integer($value, "{$where}/{$name}", $minimum);
        }
    }

    /**
     * Only JSON `true`/`false`: a `(bool)` cast would pack `"no"` as yes. O(1).
     *
     * @param stdClass|array<array-key,mixed> $object
     */
    private static function optionalBoolean($object, string $name, string $where): void
    {
        $value = JsonValue::get($object, $name);
        if ($value !== null && !\is_bool($value)) {
            throw self::refuse('wrong_type', "{$where}/{$name}", 'must be a boolean');
        }
    }

    /** @param stdClass|array<array-key,mixed> $object */
    private static function optionalRatio($object, string $name, string $where, ?int $maximum): void
    {
        $value = JsonValue::get($object, $name);
        if ($value !== null) {
            self::ratio($value, "{$where}/{$name}", $maximum);
        }
    }

    /**
     * @param stdClass|array<array-key,mixed> $object
     * @param class-string<Length>|class-string<Weight> $kind
     */
    private static function optionalMeasure($object, string $name, string $where, string $kind, string $unit): void
    {
        $value = JsonValue::get($object, $name);
        if ($value !== null) {
            self::measure($value, "{$where}/{$name}", $kind, $unit);
        }
    }

    /**
     * @param stdClass|array<array-key,mixed> $object
     * @return mixed
     */
    private static function required($object, string $name, string $where)
    {
        $value = JsonValue::get($object, $name);
        if ($value === null) {
            throw self::refuse('missing_field', "{$where}/{$name}", 'is required');
        }
        return $value;
    }

    /**
     * @param stdClass|array<array-key,mixed> $object
     * @return list<mixed>
     */
    private static function requiredList($object, string $name, string $where): array
    {
        return self::listAt(self::required($object, $name, $where), "{$where}/{$name}");
    }

    /** @param stdClass|array<array-key,mixed> $object */
    private static function requiredString($object, string $name, string $where): void
    {
        if (!\is_string(self::required($object, $name, $where))) {
            throw self::refuse('wrong_type', "{$where}/{$name}", 'must be a string');
        }
    }

    /**
     * Checked once every entry is well formed, so the later of two equal ids is named.
     *
     * @param list<string> $identifiers
     */
    public static function requireUniqueIds(array $identifiers, string $key): void
    {
        $seen = [];
        foreach ($identifiers as $index => $identifier) {
            if (isset($seen[$identifier])) {
                throw self::refuse('duplicate_id', "/{$key}/{$index}/id", 'repeats the id ' . CanonicalJson::spelling($identifier));
            }
            $seen[$identifier] = true;
        }
    }

    /**
     * @param list<mixed> $entries
     * @return list<string>
     */
    private static function identifiers(array $entries): array
    {
        return \array_map(static function ($entry): string {
            return (string) JsonValue::get($entry, 'id');
        }, $entries);
    }

    private static function refuse(string $reason, string $field, string $detail): InvalidRequestException
    {
        return new InvalidRequestException($reason, $field, $detail);
    }

    /** `RequestRules`' own private helpers, for `Internal\RareRequestRules` (see there). */
    private static function bridge(): \Closure
    {
        return static function (string $method, ...$arguments) {
            return self::{$method}(...$arguments);
        };
    }
}
