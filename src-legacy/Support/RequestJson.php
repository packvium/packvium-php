<?php
declare(strict_types=1);
namespace Packvium\Support;

use stdClass;

/**
 * A request's JSON text, decoded for `ArrayCodec`.
 *
 * `json_decode(..., true)` turns the object `{"0": 1}` into the list `[1]`. A text holding such an
 * object is decoded with objects instead, and a list field written as one stays a `stdClass`,
 * which `JsonValue` reads as an object, so it is refused as every engine refuses it (F-10). A container's `tag_limits` written as an empty object is still
 * restored separately. A request without such a map pays
 * for a single decode. An array that is already decoded cannot recover the distinction.
 *
 * `json_decode` reads an integer literal of more than 308 digits as an infinity, the value
 * `1e999` also has, so such a literal is first rewritten as `1` and 308 zeros, keeping its sign
 *. Every request rule judges an integer by value and both are past every bound, so the
 * answer is the literal's own, `above_maximum` or `below_minimum`, at any length. An already
 * decoded array holds the infinity and is answered as one.
 */
final class RequestJson
{
    private const DEPTH = 512;

    /** The most digits an integer literal may have and still be a finite double. */
    private const LONGEST_FINITE_INTEGER = 308;

    /** A run of digits too long to be a finite double, anywhere in the text. */
    private const LONG_DIGIT_RUN = '/[0-9]{309}/';

    /**
     * Such a run when it is a whole integer literal: skipping strings, starting at the first
     * digit (or its sign) and not followed by a fraction or exponent. Possessive, so linear.
     */
    private const LONG_INTEGER_LITERAL = '/"(?:[^"\\\\]++|\\\\.)*+"(*SKIP)(*FAIL)|(?<![0-9])(-?)[0-9]{309,}+(?![.eE])/';

    /**
     * An object whose first key is "0", spelled plainly or escaped, which an associative decode
     * would make a list. A match anywhere, even inside a string, only takes the slower decode.
     * Possessive, so linear.
     */
    private const INDEX_KEYED_OBJECT = '/\{\s*+"(?:0|\\\\u0030)"\s*+:/';

    /**
     * @return mixed what `json_decode($json, true)` returns, bar the restored `tag_limits` objects
     *               and every non-empty object keyed "0" to "n-1", kept a `stdClass` (F-10)
     * @throws \JsonException
     */
    public static function decode(string $json)
    {
        $json = self::withFiniteIntegers($json);
        $data = self::hasIndexKeyedObject($json)
            ? self::keepingIndexKeyedObjects(\json_decode($json, false, self::DEPTH, \JSON_THROW_ON_ERROR))
            : \json_decode($json, true, self::DEPTH, \JSON_THROW_ON_ERROR);
        $ambiguousContainers = self::ambiguousContainers($data);
        if ($ambiguousContainers === []) {
            return $data;
        }
        $objects = \json_decode($json, false, self::DEPTH, \JSON_THROW_ON_ERROR);
        foreach ($ambiguousContainers as $index) {
            $limits = $objects->containers[$index]->tag_limits ?? null;
            if ($limits instanceof stdClass) {
                // An empty `{}` already decodes to the empty map `[]`; only keyed-from-0 objects need keeping.
                if ($data['containers'][$index]['tag_limits'] !== []) {
                    $data['containers'][$index]['tag_limits'] = $limits;
                }
            } elseif (\is_array($limits) && $limits === []) {
                // `tag_limits: []` in JSON is a list, not `{}`; mark it so `objectAt` refuses it.
                $data['containers'][$index]['tag_limits'] = [0 => null];
            }
        }
        return $data;
    }

    /**
     * Containers whose `tag_limits` decoded as an empty or non-empty list. An item's
     * `hull_vertices` written as an object keyed from 0 is kept by the list-field decode (F-10).
     *
     * @param mixed $data
     * @return list<int>
     */
    private static function ambiguousContainers($data): array
    {
        if (!\is_array($data)) {
            return [];
        }
        $containerIndices = [];
        $containers = $data['containers'] ?? null;
        if (\is_array($containers) && JsonValue::isList($containers)) {
            foreach ($containers as $index => $container) {
                $limits = \is_array($container) ? ($container['tag_limits'] ?? null) : null;
                if (\is_array($limits) && JsonValue::isList($limits)) {
                    $containerIndices[] = $index;
                }
            }
        }
        return $containerIndices;
    }

    private static function hasIndexKeyedObject(string $json): bool
    {
        return self::found(self::INDEX_KEYED_OBJECT, $json, 'objects keyed from 0');
    }

    /** Whether `$pattern` matches; a scan PCRE gives up on is an error, never a "no". */
    private static function found(string $pattern, string $json, string $what): bool
    {
        $found = \preg_match($pattern, $json);
        if ($found === false) {
            throw new \RuntimeException("could not scan the request for {$what}: preg error " . \preg_last_error());
        }
        return $found === 1;
    }

    /**
     * The request fields the schema types as lists, at whatever depth they sit. `axles` is left
     * out: no engine's request rules check its shape yet, and an object there would reach the
     * codec as a PHP type error rather than a refusal.
     */
    private const LIST_FIELDS = [
        'accepts_stacking_groups' => true, 'access_directions' => true, 'additional_boxes' => true,
        'allowed_rotations' => true, 'catalog_versions_used' => true,
        'containers' => true, 'eligible_container_tags' => true, 'fixed_placements' => true,
        'hull_vertices' => true, 'incompatible_tags' => true, 'items' => true, 'obstacles' => true,
        'prices_minor' => true, 'rules' => true, 'solvers' => true, 'tags' => true,
        'weight_brackets_g' => true,
    ];

    /**
     * What `json_decode($json, true)` makes of a tree decoded with objects, except that a list
     * field written as a non-empty object keyed "0" to "n-1" stays a `stdClass`. An associative
     * decode would make it a list and the request would be packed; kept an object, it is refused
     * as `must be a list` as every engine refuses it (F-10). Any other object is an array as
     * before, and nothing under `metadata`, whose keys are the caller's, is kept. O(size of the
     * tree).
     *
     * @param mixed $value
     * @return mixed
     */
    private static function keepingIndexKeyedObjects($value, string $key = '', bool $free = false)
    {
        if (\is_array($value)) {
            return \array_map(static function ($member) use ($free) {
                return self::keepingIndexKeyedObjects($member, '', $free);
            }, $value);
        }
        if (!$value instanceof stdClass) {
            return $value;
        }
        $members = [];
        foreach (\get_object_vars($value) as $name => $member) {
            $members[$name] = self::keepingIndexKeyedObjects($member, (string) $name, $free || $key === 'metadata');
        }
        $listField = !$free && isset(self::LIST_FIELDS[$key]);
        return $listField && $members !== [] && JsonValue::isList($members) ? (object) $members : $members;
    }

    /**
     * `$json` with every integer literal longer than 308 digits written as `1` and 308 zeros,
     * keeping its sign. A text without such a run of digits, every ordinary request, is returned
     * after one scan. O(strlen($json)).
     */
    private static function withFiniteIntegers(string $json): string
    {
        if (!self::found(self::LONG_DIGIT_RUN, $json, 'long integers')) {
            return $json;
        }
        $largest = '1' . \str_repeat('0', self::LONGEST_FINITE_INTEGER);
        $rewritten = \preg_replace_callback(
            self::LONG_INTEGER_LITERAL,
            static function (array $match) use ($largest): string {
                return $match[1] . $largest;
            },
            $json
        );
        if ($rewritten === null) {
            throw new \RuntimeException('could not scan the request for long integers: preg error ' . \preg_last_error());
        }
        return $rewritten;
    }
}
