<?php
declare(strict_types=1);
namespace Packvium\Support\ResultValidation;

use Packvium\Validation\MalformedResult;
use stdClass;

/**
 * A request list field written as an object keyed "0" to "n-1" (F-13).
 *
 * `json_decode($text, true)` makes such an object a list, so after it the validator cannot see
 * one. `RequestJson::decode` keeps it a `stdClass`, as the engine's own JSON entry does (F-10),
 * and this refuses it as the shape it is not, as every other validator refuses it. The only other
 * `stdClass` that decode leaves is a container's `tag_limits`, which is an object by schema.
 */
final class ListShape
{
    /**
     * Refuse the first list field held as an object, outside `metadata` and `policy`: every
     * validator reads a policy's rules leniently, ignoring rules that are not a list, and so
     * does this one. O(size of the request).
     *
     * @param mixed $value
     * @throws MalformedResult
     */
    public static function refuseObjects($value, string $key = ''): void
    {
        if ($key === 'metadata' || $key === 'policy') {
            return;
        }
        if ($value instanceof stdClass) {
            if ($key !== 'tag_limits') {
                throw MalformedResult::shape("{$key} must be a list, got dict");
            }
            return;
        }
        if (!\is_array($value)) {
            return;
        }
        foreach ($value as $name => $member) {
            self::refuseObjects($member, \is_string($name) ? $name : $key);
        }
    }
}
