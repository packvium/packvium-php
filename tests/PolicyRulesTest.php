<?php
declare(strict_types=1);

namespace Packvium\Tests;

use Packvium\Support\ResultValidation\PolicyRules;

/** The request-only resolution of policy rules, as docs/POLICY-RULES.md and the reference read it. */
final class PolicyRulesTest extends TestCase
{
    private const AS_OF = 1704067200000;

    public static function testRulesAreCitedByPriorityThenIdCodePoint(): void
    {
        $resolved = PolicyRules::resolve(self::policy([
            self::rule('b', ['priority' => 5]),
            self::rule('a', ['priority' => 5]),
            self::rule('Z', ['priority' => 5]),
            self::rule('top', ['priority' => 9]),
        ]));
        self::assertSame(['top', 'Z', 'a', 'b'], array_column($resolved, 'id'));
    }

    public static function testTheNewestVersionOfAnIdWins(): void
    {
        $resolved = PolicyRules::resolve(self::policy([
            self::rule('r', ['version' => 2, 'effective_at' => 10]),
            self::rule('r', ['version' => 9, 'effective_at' => 5]),
            self::rule('r', ['version' => 3, 'effective_at' => 10]),
        ]));
        self::assertSame([3], array_column($resolved, 'version'));
    }

    public static function testARuleTakingEffectAfterAsOfIsNotParticipating(): void
    {
        self::assertSame([], PolicyRules::resolve(self::policy([
            self::rule('later', ['effective_at' => self::AS_OF + 1]),
        ])));
    }

    public static function testARuleWhoseAppliesToDoesNotMatchTheShipmentIsSkipped(): void
    {
        $resolved = PolicyRules::resolve(self::policy([
            self::rule('match', ['applies_to' => ['facility' => 'north']]),
            self::rule('other', ['applies_to' => ['facility' => 'south']]),
        ], ['facility' => 'north']));
        self::assertSame(['match'], array_column($resolved, 'id'));
    }

    public static function testAnUnreadableRuleIsSkippedRatherThanRefused(): void
    {
        $resolved = PolicyRules::resolve(self::policy([
            self::rule('plain', ['applies_to' => ['x']]),
            self::rule('flag', ['priority' => true]),
            self::rule('two-forms', ['require_container_tag' => ['item_tag' => 'a', 'container_tag' => 'b'], 'separate_tags' => ['tag' => 'a', 'from_tag' => 'b']]),
            self::rule('kept'),
        ]));
        self::assertSame(['kept'], array_column($resolved, 'id'));
    }

    /** Each way the reference finds a rule unreadable, beside one readable rule that stays. */
    public static function testEveryUnreadableShapeIsSkipped(): void
    {
        /** @var list<array<string,mixed>> $rules a rule that is not an object is one of the shapes */
        $rules = [
            'not-a-rule',
            self::rule('unknown-fact', ['applies_to' => ['planet' => 'mars']]),
            self::rule('empty-fact', ['applies_to' => ['facility' => '']]),
            self::rule('form-not-object', ['separate_tags' => 'a']),
            self::rule('form-extra-key', ['separate_tags' => ['tag' => 'a', 'from_tag' => 'b', 'note' => 'c']]),
            self::rule('negative-max', ['limit_tag_per_container' => ['tag' => 'a', 'max' => -1]]),
            self::rule('kept'),
        ];
        self::assertSame(['kept'], array_column(PolicyRules::resolve(self::policy($rules)), 'id'));
    }

    public static function testAPolicyWithoutAReadableAsOfParticipatesNoRule(): void
    {
        $request = self::policy([self::rule('r')]);
        $request['policy']['as_of'] = true;
        self::assertSame([], PolicyRules::resolve($request));
    }

    public static function testOnlyTheContainerTagSubsetIsReturnedForUnpackedProofs(): void
    {
        $rules = PolicyRules::resolve(self::policy([
            self::rule('limit', ['limit_tag_per_container' => ['tag' => 'a', 'max' => 1]]),
            self::rule('tagged', ['require_container_tag' => ['item_tag' => 'a', 'container_tag' => 'b']]),
        ]));
        self::assertSame(['tagged'], array_column(PolicyRules::containerTagSubset($rules), 'id'));
    }

    /** @param list<array<string,mixed>> $rules @param array<string,string>|null $shipment @return array<string,mixed> */
    private static function policy(array $rules, ?array $shipment = null): array
    {
        return ['policy' => ['as_of' => self::AS_OF, 'shipment' => $shipment, 'rules' => $rules]];
    }

    /** @param array<string,mixed> $overrides @return array<string,mixed> */
    private static function rule(string $id, array $overrides = []): array
    {
        $rule = [
            'id' => $id,
            'version' => 1,
            'effective_at' => 0,
            'priority' => 0,
        ];
        if (array_intersect_key($overrides, PolicyRules::FORMS) === []) {
            $rule['separate_tags'] = ['tag' => 'a', 'from_tag' => 'b'];
        }
        return $overrides + $rule;
    }
}
