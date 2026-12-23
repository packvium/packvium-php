<?php
declare(strict_types=1);

namespace Packvium\Tests;

use Packvium\Serialization\ArrayCodec;
use Packvium\Serialization\InvalidRequestException;
use Packvium\Support\RequestJson;

/**
 * C-14: a container's `tag_limits` keyed by consecutive integers from 0 is a JSON object,
 * which `json_decode(..., true)` alone would turn into a list.
 */
final class RequestJsonTest extends TestCase
{
    public static function testAnObjectKeyedFromZeroIsAcceptedAsTheObjectItIs(): void
    {
        foreach (['{"0":1}' => 1, '{"0":1,"1":2}' => 1, '{"1":1,"0":2}' => 2] as $limits => $placed) {
            $result = ArrayCodec::pack(RequestJson::decode(self::request((string)$limits)));
            self::assertSame($placed, count($result['containers'][0]['placements']), (string)$limits);
        }
    }

    public static function testAJsonArrayIsStillRefusedAsNotAnObject(): void
    {
        foreach (['[1]', '[]'] as $tagLimits) {
            try {
                ArrayCodec::pack(RequestJson::decode(self::request($tagLimits)));
                self::assertTrue(false, "a list ({$tagLimits}) is not a tag_limits object");
            } catch (InvalidRequestException $error) {
                self::assertSame('wrong_type', $error->reason(), $tagLimits);
                self::assertSame('/containers/0/tag_limits', $error->field(), $tagLimits);
            }
        }
    }

    public static function testAMalformedRateTableOrHullVertexObjectIsRefusedCleanly(): void
    {
        $request = RequestJson::decode(self::request('{}'));
        $request['containers'][0]['rate_table'] = ['weight_brackets_g' => [1000]];
        self::assertThrows(InvalidRequestException::class, static fn() => ArrayCodec::pack($request));

        $scalars = RequestJson::decode(self::request('{}'));
        $scalars['items'][0] += ['shape_type' => 'convex_hull', 'hull_vertices' => [7, 7, 7, 7]];
        self::assertThrows(InvalidRequestException::class, static fn() => ArrayCodec::pack($scalars));

        $hull = RequestJson::decode(
            '{"items":[{"id":"cube","quantity":1,"weight":"10","shape_type":"convex_hull",'
            . '"hull_vertices":{"0":{"x":"0","y":"0","z":"0"}},'
            . '"dimensions":{"length":"100","width":"100","height":"100"}}],'
            . '"containers":[{"id":"box","quantity":1,"inner_dimensions":{"length":"300","width":"100","height":"100"}}],'
            . '"configuration":{"solver_profile":"fast"}}'
        );
        try {
            ArrayCodec::pack($hull);
            self::assertTrue(false, 'an object keyed from 0 is not a hull_vertices list');
        } catch (InvalidRequestException $error) {
            self::assertSame('wrong_type', $error->reason());
            self::assertSame('/items/0/hull_vertices', $error->field());
        }
    }

    public static function testARequestWithoutTagLimitsDecodesAsBefore(): void
    {
        $json = self::request('{}');
        self::assertSame(\json_decode($json, true), RequestJson::decode($json));
    }

    public static function testContainersThatAreNotAListAreLeftForTheCodecToRefuse(): void
    {
        foreach (['{"containers":{"box":{"tag_limits":{"1":1}}}}', '{"containers":7}', '[]', '7'] as $json) {
            self::assertSame(\json_decode($json, true), RequestJson::decode($json), $json);
        }
    }

    /**
     * F-10: an object keyed "0" to "n-1" stays an object, so a list field written as one is
     * refused as every other engine refuses it, and a free-form `metadata` written as one packs.
     */
    public static function testAnObjectKeyedFromZeroIsNotReadAsAList(): void
    {
        $item = '{"id":"a","quantity":1,"dimensions":{"length":"10","width":"10","height":"10"}%s}';
        $request = '{"items":[' . $item . '],"containers":[{"id":"c","inner_dimensions":'
            . '{"length":"50","width":"50","height":"50"}%s}]}';
        foreach ([
            ['/items/0/allowed_rotations', \sprintf($request, ',"allowed_rotations":{"0":"LWH"}', '')],
            ['/items/0/tags', \sprintf($request, ',"tags":{ "0" : "x"}', '')],
            ['/items/0/accepts_stacking_groups', \sprintf($request, ',"accepts_stacking_groups":{"\u0030":"A"}', '')],
            ['/containers/0/access_directions', \sprintf($request, '', ',"access_directions":{"0":"+x","1":"-x"}')],
            ['/containers/0/axles', \sprintf($request, '', ',"axles":{"0":{"position":"0"},"1":{"position":"50"}}')],
            ['/items', '{"items":{"0":' . \sprintf($item, '') . '},"containers":[]}'],
        ] as [$field, $json]) {
            self::assertThrowsMatching(InvalidRequestException::class, "invalid_request: {$field}: must be a list",
                static fn() => ArrayCodec::pack(RequestJson::decode($json)));
        }
        $metadata = \sprintf($request, ',"metadata":{"0":"x","1":{"0":1}}', ',"metadata":{"0":"y"}');
        self::assertNotSame('error', ArrayCodec::pack(RequestJson::decode($metadata))['status']);
    }

    /**: past what a double holds, an integer literal is still refused by its sign. */
    public static function testALongIntegerIsRefusedByItsSignAtAnyLength(): void
    {
        foreach ([21, 308, 309, 4301, 1 << 20] as $digits) {
            foreach (['' => 'above_maximum', '-' => 'below_minimum'] as $sign => $reason) {
                $json = \str_replace('"quantity":3', '"quantity":' . $sign . '1' . \str_repeat('0', $digits - 1), self::request('{}'));
                $started = \microtime(true);
                try {
                    ArrayCodec::pack(RequestJson::decode($json));
                    self::assertTrue(false, "{$sign}{$digits} digits is not a quantity");
                } catch (InvalidRequestException $error) {
                    self::assertSame($reason, $error->reason(), "{$sign}{$digits} digits");
                    self::assertSame('/items/0/quantity', $error->field(), "{$sign}{$digits} digits");
                }
                self::assertTrue(\microtime(true) - $started < 2.0, "{$sign}{$digits} digits in linear time");
            }
        }
    }

    public static function testOnlyAWholeIntegerLiteralOutsideAStringIsRewritten(): void
    {
        $long = '1' . \str_repeat('0', 400);
        $json = '["' . \str_repeat('7', 400) . '","a\\"' . $long . '",' . $long . '.5,' . $long . 'e1,-' . $long . ']';
        $decoded = RequestJson::decode($json);
        self::assertSame(\str_repeat('7', 400), $decoded[0]);
        self::assertSame('a"' . $long, $decoded[1]);
        self::assertSame(\INF, $decoded[2]);
        self::assertSame(\INF, $decoded[3]);
        self::assertSame(-1e308, $decoded[4]);
    }

    public static function testALongFractionOrExponentKeepsItsValue(): void
    {
        $zeros = \str_repeat('0', 400);
        $decoded = RequestJson::decode("[0.9{$zeros},-0.9{$zeros},9e-{$zeros}1,9e+{$zeros}1,9E{$zeros}1]");
        self::assertSame([0.9, -0.9, 0.9, 90.0, 90.0], $decoded);
    }

    public static function testAScanThePatternEngineGivesUpOnIsAnErrorNotAnUnscannedRequest(): void
    {
        // A request whose long strings outrun PCRE's backtrack limit must not reach json_decode
        // with its long integers unrewritten; the limit is lowered only to provoke that here.
        $jit = (string) \ini_get('pcre.jit');
        $limit = (string) \ini_get('pcre.backtrack_limit');
        \ini_set('pcre.jit', '0');
        \ini_set('pcre.backtrack_limit', '100');
        try {
            $text = '{"q":1' . \str_repeat('0', 400) . ',"s":"' . \str_repeat('ab\\"', 2000) . '"}';
            self::assertThrowsMatching(\RuntimeException::class, 'could not scan the request for long integers',
                static fn() => RequestJson::decode($text));
        } finally {
            \ini_set('pcre.backtrack_limit', $limit);
            \ini_set('pcre.jit', $jit);
        }
    }

    /** F-10: the prescan for objects keyed from 0 is refused when PCRE gives up, never skipped. */
    public static function testAPrescanThePatternEngineGivesUpOnIsAnError(): void
    {
        $jit = (string) \ini_get('pcre.jit');
        $limit = (string) \ini_get('pcre.backtrack_limit');
        \ini_set('pcre.jit', '0');
        \ini_set('pcre.backtrack_limit', '1');
        try {
            self::assertThrowsMatching(\RuntimeException::class, 'could not scan the request for',
                static fn() => RequestJson::decode('{"items":[{"tags":{"0":"x"}}]}'));
        } finally {
            \ini_set('pcre.backtrack_limit', $limit);
            \ini_set('pcre.jit', $jit);
        }
    }

    /** F-10: an empty object, an object not keyed from 0, and anything under metadata stay arrays. */
    public static function testOnlyAListFieldKeyedFromZeroStaysAnObject(): void
    {
        $json = '{"items":[{"tags":{},"metadata":{"tags":{"0":"x"},"list":[{"0":1}]}}],'
            . '"containers":[{"tags":{"1":"x"},"access_directions":{"0":"+x"}}]}';
        $decoded = RequestJson::decode($json);
        self::assertSame([], $decoded['items'][0]['tags']);
        self::assertSame(['tags' => ['x'], 'list' => [[1]]], $decoded['items'][0]['metadata']);
        self::assertSame([1 => 'x'], $decoded['containers'][0]['tags']);
        self::assertTrue($decoded['containers'][0]['access_directions'] instanceof \stdClass);
    }

    private static function request(string $tagLimits): string
    {
        return '{"items":[{"id":"cube","quantity":3,"weight":"10","tags":["0"],'
            . '"dimensions":{"length":"100","width":"100","height":"100"}}],'
            . '"containers":[{"id":"box","quantity":1,"tag_limits":' . $tagLimits . ','
            . '"inner_dimensions":{"length":"300","width":"100","height":"100"}}],'
            . '"configuration":{"solver_profile":"fast"}}';
    }
}
