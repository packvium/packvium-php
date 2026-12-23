<?php
declare(strict_types=1);
namespace Packvium\Tests;

use Packvium\Commerce\CommerceInputException;

use function Packvium\Commerce\evaluatePolicy;

final class CommercePolicyValuesTest extends TestCase
{
    public static function testStructuredValuesKeepTheSameDecisionAcrossPorts(): void
    {
        foreach ([
            ['equals', ['a' => [1, ['flag' => true]], 'b' => null],
                ['b' => null, 'a' => [true, ['flag' => 1]]], false],
            ['not_equals', ['a' => null], ['b' => null], false],
            ['equals', ['a' => null], ['b' => null], true],
            ['equals', ['a' => [1, 2]], ['a' => [2, 1]], true],
            ['in', [['a' => 1, 'b' => true]], ['b' => 1, 'a' => true], false],
            ['not_in', [['a' => 1]], ['a' => 2], false],
            ['in', ['a' => null], 'a', false],
            ['in', ['a' => 'b'], 'b', true],
            ['not_in', ['a' => 1], 'missing', false],
            ['in', ['a' => 1], ['a'], true],
        ] as [$operator, $value, $actual, $allowed]) {
            $decision = self::decision($operator, $value, ['x' => $actual]);
            self::assertSame($allowed, $decision['allowed'], $operator . ' structured value');
            self::assertSame($allowed, $decision['citation'] === null);
        }
    }

    public static function testMissingFieldsNeverMatchBinaryOperators(): void
    {
        foreach (['equals', 'not_equals', 'in', 'not_in'] as $operator) {
            self::assertSame(null, self::decision($operator, ['a' => 1], [])['citation']);
        }
    }

    public static function testANumberThatIsNotAnExactIntegerIsRefusedAtItsPath(): void
    {
        $value = 'document.policy_rules[0].versions[0].predicates[0].value';
        foreach ([
            [2.5, ['x' => 1], $value],
            [[1, 2.5], ['x' => 1], "{$value}[1]"],
            [['b' => 0.5, 'a' => [1.5]], ['x' => 1], "{$value}[a][0]"],
            [2 ** 53, ['x' => 1], $value],
            [1, ['x' => 2.5], 'request.context[x]'],
            [1, ['x' => ['y' => [0, 0.1]]], 'request.context[x][y][1]'],
            [1, ['x' => 9.1e15], 'request.context[x]'],
            [1, ['x' => INF], 'request.context[x]'],
        ] as [$predicateValue, $context, $path]) {
            try {
                self::decision('equals', $predicateValue, $context);
                self::assertTrue(false, "{$path} must be refused");
            } catch (CommerceInputException $error) {
                self::assertSame("{$path}: expected an exact integer", $error->getMessage());
            }
        }
    }

    public static function testAWholeFloatIsTheIntegerItSpells(): void
    {
        foreach ([
            ['equals', 2.0, 2],
            ['equals', 2, 2.0],
            ['in', [1, 2.0], 2],
            ['equals', ['a' => [2.0]], ['a' => [2]]],
            ['equals', ['1' => 2.0, '0' => 1], ['1' => 2, '0' => 1]],
        ] as [$operator, $value, $actual]) {
            self::assertFalse(self::decision($operator, $value, ['x' => $actual])['allowed']);
        }
    }

    public static function testMembershipInAValueThatHoldsNothingIsRefusedOnceReached(): void
    {
        // An answer would let `not_in 5` allow everything. A rule nobody reaches still changes nothing.
        foreach (['in', 'not_in'] as $operator) {
            foreach ([5, true] as $value) {
                try {
                    self::decision($operator, $value, ['x' => 1]);
                    self::assertTrue(false, "{$operator} must be refused");
                } catch (CommerceInputException $error) {
                    self::assertSame('document.policy_rules: an in/not_in predicate needs a list, object or string value', $error->getMessage());
                }
                self::assertTrue(self::decision($operator, $value, [])['allowed']);
            }
        }
    }

    private static function decision(string $operator, mixed $value, array $context): array
    {
        $document = ['policy_rules' => [['rule_id' => 'restriction', 'versions' => [[
            'scope' => 'facility', 'action' => 'reject', 'priority' => 1, 'effective_at' => 0,
            'predicates' => [['scope' => 'facility', 'field' => 'x',
                'operator' => $operator, 'value' => $value]],
        ]]]]];
        return evaluatePolicy($document, ['scope' => 'facility', 'context' => $context, 'as_of' => 0])['decision'];
    }
}
