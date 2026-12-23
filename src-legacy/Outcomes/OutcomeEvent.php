<?php
declare(strict_types=1);
namespace Packvium\Outcomes;

use Packvium\Support\JsonValue;
use Packvium\Support\PyFormat;

/**
 * One immutable fact about one decision. A correction is never an edit: it is a new event whose
 * `$supersedes` names this one's id.
 */
final class OutcomeEvent
{
    /**
     * @readonly
     * @var string
     */
    public $eventId;
    /**
     * @readonly
     * @var string
     */
    public $decisionId;
    /**
     * @var string
     * @readonly
     */
    public $eventType;
    /**
     * @readonly
     * @var int
     */
    public $recordedAt;
    /**
     * @readonly
     * @var string|null
     */
    public $supersedes;
    /** @var array<string,mixed> admitted at construction, see `admitted()`
     * @readonly */
    public $payload;

    /**
     * @param string              $eventType one of the `OutcomeEventType` constants
     * @param array<string,mixed> $payload
     */
    public function __construct(
        string $eventId,
        string $decisionId,
        string $eventType,
        array $payload,
        int $recordedAt,
        ?string $supersedes = null
    ) {
        $this->eventId = $eventId;
        $this->decisionId = $decisionId;
        $this->eventType = $eventType;
        $this->recordedAt = $recordedAt;
        $this->supersedes = $supersedes;
        if ($eventId === '') { throw new \InvalidArgumentException('event_id is required'); }
        if ($decisionId === '') { throw new \InvalidArgumentException('decision_id is required'); }
        if ($recordedAt < 0) { throw new \InvalidArgumentException('recorded_at cannot be negative'); }
        if ($supersedes === $eventId) { throw new \InvalidArgumentException('an event cannot supersede itself'); }
        self::refuseUnsupportedFields($eventType, $payload);
        $this->payload = self::admitted($payload);
    }

    /**
     * The payload with every integral number within plus or minus 2^53 - 1 read as the integer it
     * is, so `5` and `5.0` are one value and `-0.0` is `0` (D-6, the admission commerce
     * and revisions use). A number past that range is kept as it was given, an `int` as an `int`
     * and a float as a float, and two numbers are one value when their exact values are equal
     * (`equals()`), so an event stored at 1.13.0 with a real score reloads unchanged and nothing
     * is rounded, clamped or refused for its size (the owner's decision of 2026-12-19).
     * A NaN at any depth is refused: it equals nothing, itself included, so no redelivery of the
     * event could ever match. O(payload).
     *
     * @param array<array-key,mixed> $payload
     * @return array<string,mixed>
     */
    private static function admitted(array $payload): array
    {
        $names = \array_map('strval', \array_keys($payload));
        \usort($names, 'strcmp');
        foreach ($names as $name) {
            if (self::holdsNan($payload[$name])) {
                throw new \InvalidArgumentException('payload field ' . PyFormat::stringRepr($name) . ' is not a number');
            }
        }
        $admitted = [];
        foreach ($payload as $name => $value) {
            $admitted[(string) $name] = self::admittedValue($value);
        }
        return $admitted;
    }

    /**
     * @param mixed $value
     */
    private static function holdsNan($value): bool
    {
        if (\is_float($value)) {
            return \is_nan($value);
        }
        if ($value instanceof \stdClass) {
            $value = (array) $value;
        }
        if (!\is_array($value)) {
            return false;
        }
        foreach ($value as $entry) {
            if (self::holdsNan($entry)) {
                return true;
            }
        }
        return false;
    }

    /**
     * One payload value. Arrays are copied by PHP itself; a `stdClass` is rebuilt, because the
     * caller keeps the one it passed and changing it must not rewrite a recorded event.
     * @param mixed $value
     * @return mixed
     */
    private static function admittedValue($value)
    {
        if ($value instanceof \stdClass) {
            return (object) \array_map([self::class, 'admittedValue'], (array) $value);
        }
        if (\is_array($value)) {
            return \array_map([self::class, 'admittedValue'], $value);
        }
        return JsonValue::integer($value) ?? $value;
    }

    /**
     * Whether `$other` is this event: every field equal, the payload compared by value with
     * object members in any order and list elements in order. O(size of the payloads).
     */
    public function equals(self $other): bool
    {
        return $this->eventId === $other->eventId
            && $this->decisionId === $other->decisionId
            && $this->eventType === $other->eventType
            && $this->recordedAt === $other->recordedAt
            && $this->supersedes === $other->supersedes
            && self::sameValue(self::normalised($this->payload), self::normalised($other->payload));
    }

    /**
     * Strict equality, except that two numbers are equal when their exact values are, so `2^60`
     * as an `int` equals `2.0 ** 60` and `PHP_INT_MAX` does not equal `2.0 ** 63`.
     * @param mixed $left
     * @param mixed $right
     */
    private static function sameValue($left, $right): bool
    {
        if ((\is_int($left) || \is_float($left)) && (\is_int($right) || \is_float($right))) {
            return !\is_nan((float) $left) && !\is_nan((float) $right) && JsonValue::compareNumbers($left, $right) === 0;
        }
        if (!\is_array($left) || !\is_array($right)) {
            return $left === $right;
        }
        if (\array_keys($left) !== \array_keys($right)) {
            return false;
        }
        foreach ($left as $key => $value) {
            if (!self::sameValue($value, $right[$key])) {
                return false;
            }
        }
        return true;
    }

    /** @param array<array-key,mixed> $payload */
    private static function refuseUnsupportedFields(string $eventType, array $payload): void
    {
        $allowed = OutcomeEventType::ALLOWED_FIELDS[$eventType] ?? null;
        if ($allowed === null) {
            throw new UnsupportedOutcomeFieldException('unsupported event type ' . PyFormat::stringRepr($eventType));
        }
        $unsupported = \array_values(\array_diff(\array_map('strval', \array_keys($payload)), $allowed));
        if ($unsupported === []) {
            return;
        }
        \usort($unsupported, 'strcmp');
        throw new UnsupportedOutcomeFieldException(
            'event type ' . PyFormat::stringRepr($eventType) . ' does not support field(s) '
            . self::reprList($unsupported) . '; allowed: ' . self::reprList($allowed),
        );
    }

    /** @param list<string> $names */
    private static function reprList(array $names): string
    {
        return PyFormat::listOf(\array_map([PyFormat::class, 'stringRepr'], $names));
    }

    /** Object members sorted by name at every depth, so key order cannot make two equal payloads differ.
     * @param mixed $value
     * @return mixed */
    private static function normalised($value)
    {
        if ($value instanceof \stdClass) {
            $value = (array) $value;
        }
        if (!\is_array($value)) {
            return $value;
        }
        $value = \array_map([self::class, 'normalised'], $value);
        if (!JsonValue::isList($value)) {
            \ksort($value, \SORT_STRING);
        }
        return $value;
    }
}
