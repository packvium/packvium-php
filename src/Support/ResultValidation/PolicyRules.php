<?php
declare(strict_types=1);
namespace Packvium\Support\ResultValidation;

/**
 * The participating policy rules of a request, resolved from the request alone: a second
 * implementation of docs/POLICY-RULES.md, so a resolution bug shared with an engine cannot hide
 * behind agreement with it. A rule an engine would refuse is skipped, and a
 * policy without a readable `as_of` or `shipment` participates no rule at all.
 */
final class PolicyRules
{
    /** The rule forms of docs/POLICY-RULES.md and the keys each one takes, in the request's spelling. */
    public const FORMS = [
        'separate_tags' => ['tag', 'from_tag'],
        'require_container_tag' => ['item_tag', 'container_tag'],
        'limit_tag_per_container' => ['tag', 'max'],
    ];

    private const SHIPMENT_FACTS = ['facility', 'customer', 'carrier', 'service'];

    /**
     * @param mixed $request
     * @return list<array<string,mixed>> citation order: priority descending, then id by code point
     */
    public static function resolve($request): array
    {
        $policy = Json::get($request, 'policy');
        if (!Json::isDict($policy)) {
            return [];
        }
        $declared = Json::get($policy, 'rules');
        if (!Json::isList($declared) || $declared === []) {
            return [];
        }
        $asOf = Json::get($policy, 'as_of');
        $shipment = Json::get($policy, 'shipment');
        if (!self::whole($asOf, 0) || !self::readableShipment($shipment)) {
            return [];
        }
        $facts = $shipment ?? [];
        $latest = new Ordered();
        foreach ($declared as $rule) {
            if (!self::readableRule($rule) || $rule['effective_at'] > $asOf) {
                continue;
            }
            if (!self::appliesTo($rule, $facts)) {
                continue;
            }
            $current = $latest->get($rule['id']);
            if ($current === null || self::isNewer($rule, $current)) {
                $latest->set($rule['id'], $rule);
            }
        }
        $rules = $latest->values();
        usort($rules, [self::class, 'citationOrder']);
        return $rules;
    }

    /**
     * The `require_container_tag` subset, the only form the proof of an unpacked reason reads.
     *
     * @param list<array<string,mixed>> $rules @return list<array<string,mixed>>
     */
    public static function containerTagSubset(array $rules): array
    {
        return \array_values(\array_filter($rules, static function (array $rule): bool {
            return \array_key_exists('require_container_tag', $rule);
        }));
    }

    /** @param array<string,mixed> $rule @param array<string,mixed> $facts */
    private static function appliesTo(array $rule, array $facts): bool
    {
        $appliesTo = $rule['applies_to'] ?? [];
        foreach ($appliesTo as $fact => $value) {
            if (($facts[$fact] ?? null) !== $value) {
                return false;
            }
        }
        return true;
    }

    /** @param array<string,mixed> $rule @param array<string,mixed> $current */
    private static function isNewer(array $rule, array $current): bool
    {
        if ($rule['effective_at'] !== $current['effective_at']) {
            return $rule['effective_at'] > $current['effective_at'];
        }
        return $rule['version'] > $current['version'];
    }

    /** @param array<string,mixed> $left @param array<string,mixed> $right */
    private static function citationOrder(array $left, array $right): int
    {
        if ($left['priority'] !== $right['priority']) {
            return $right['priority'] <=> $left['priority'];
        }
        return \strcmp($left['id'], $right['id']);
    }

    /** Whether an engine would admit this rule as written. @param mixed $rule */
    private static function readableRule($rule): bool
    {
        if (!Json::isDict($rule)) {
            return false;
        }
        $named = \array_values(\array_filter(\array_keys(self::FORMS), static function (string $form) use ($rule): bool {
            return \array_key_exists($form, $rule);
        }));
        return \count($named) === 1
            && \is_string($rule['id'] ?? null) && $rule['id'] !== ''
            && self::whole($rule['version'] ?? null, 1)
            && self::whole($rule['effective_at'] ?? null, 0)
            && self::whole($rule['priority'] ?? null, 0)
            && self::readableShipment($rule['applies_to'] ?? null)
            && self::readableForm($named[0], $rule[$named[0]]);
    }

    /** @param mixed $raw */
    private static function readableShipment($raw): bool
    {
        if ($raw === null) {
            return true;
        }
        if (!Json::isDict($raw)) {
            return false;
        }
        foreach ($raw as $fact => $value) {
            if (!\in_array($fact, self::SHIPMENT_FACTS, true) || !self::nonEmptyText($value)) {
                return false;
            }
        }
        return true;
    }

    /** @param mixed $raw */
    private static function readableForm(string $form, $raw): bool
    {
        if (!Json::isDict($raw)) {
            return false;
        }
        $keys = self::FORMS[$form];
        if (\array_diff(\array_keys($raw), $keys) !== [] || \array_diff($keys, \array_keys($raw)) !== []) {
            return false;
        }
        foreach ($keys as $key) {
            $valid = $key === 'max' ? self::whole($raw[$key], 0) : self::nonEmptyText($raw[$key]);
            if (!$valid) {
                return false;
            }
        }
        return true;
    }

    /** Python's `isinstance(value, int) and not isinstance(value, bool) and value >= minimum`. @param mixed $value */
    private static function whole($value, int $minimum): bool
    {
        return \is_int($value) && $value >= $minimum;
    }

    /** @param mixed $value */
    private static function nonEmptyText($value): bool
    {
        return \is_string($value) && $value !== '';
    }
}
