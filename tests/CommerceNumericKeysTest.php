<?php
declare(strict_types=1);
namespace Packvium\Tests;

use Packvium\Commerce\CommerceInputException;

use function Packvium\Commerce\canonicalJson;
use function Packvium\Commerce\evaluatePolicy;
use function Packvium\Commerce\quote;

/**: PHP turns the key "0" into the integer 0, and the caller's own keys stay valid anyway. */
final class CommerceNumericKeysTest extends TestCase
{
    public static function testZonesThatSpellIntegersArePriced(): void
    {
        self::assertSame(500, self::priced('{"0":450,"1":500}', '1')['total_minor']);
        self::assertSame(450, self::priced('{"0":450}', '0')['total_minor']);
        self::assertRefused('"450"', 'expected an object');
        self::assertRefused('{"0":1.5}', '[0]: expected an exact integer');
    }

    /** One decoded array stands for both spellings, so a real list is read as zones "0" to "n-1". */
    public static function testAListOfZonesCannotBeToldFromAnObject(): void
    {
        self::assertSame(450, self::priced('[450]', '0')['total_minor']);
    }

    public static function testAnAccessorialIdThatSpellsAnIntegerIsPriced(): void
    {
        $quote = self::priced('{"z":1}', 'z', '[{"accessorial_id":"5","flat_charge_minor":7}]', ['5']);
        self::assertSame([['5', 7]], $quote['accessorial_charges_minor']);
    }

    public static function testAContextFieldNamedZeroIsAField(): void
    {
        $rule = ['rule_id' => 'r', 'versions' => [[
            'scope' => 'facility', 'action' => 'reject', 'priority' => 1, 'effective_at' => 0,
            'predicates' => [['scope' => 'facility', 'field' => '0', 'operator' => 'equals', 'value' => 1]],
        ]]];
        $decided = evaluatePolicy(['policy_rules' => [$rule]], ['scope' => 'facility', 'as_of' => 0, 'context' => ['0' => 1]]);
        self::assertSame(false, $decided['decision']['allowed']);
        try {
            evaluatePolicy([], ['scope' => 'facility', 'as_of' => 0, 'context' => 'x']);
            self::assertTrue(false, 'a string is not a context');
        } catch (CommerceInputException $error) {
            self::assertSame('request.context: expected an object', $error->getMessage());
        }
    }

    public static function testLineSeparatorsAreWrittenLiterally(): void
    {
        self::assertSame("{\"zone\":\"a\u{2028}\u{2029}\"}", canonicalJson(['zone' => "a\u{2028}\u{2029}"]));
    }

    private static function assertRefused(string $zones, string $ending): void
    {
        try {
            self::priced($zones, '0');
            self::assertTrue(false, "{$zones} must be refused");
        } catch (CommerceInputException $error) {
            self::assertTrue(str_ends_with($error->getMessage(), $ending), $error->getMessage());
        }
    }

    /**
     * @param  list<string> $requested
     * @return array<string,mixed>
     */
    private static function priced(string $zones, string $zone, string $accessorials = '[]', array $requested = []): array
    {
        $document = json_decode('{"tariffs":[{"carrier_id":"c","service_id":"s","versions":[{"effective_at":0,'
            . '"dimensional_weight_divisor":5000,"cost_per_dimensional_kg_minor":' . $zones
            . ',"accessorials":' . $accessorials . '}]}]}', true, 512, JSON_THROW_ON_ERROR);
        return quote($document, [
            'carrier_id' => 'c', 'service_id' => 's', 'as_of' => 0, 'zone' => $zone,
            'actual_weight_g' => 1000, 'volume_mm3' => 0, 'requested_accessorials' => $requested,
        ])['quote'];
    }
}
