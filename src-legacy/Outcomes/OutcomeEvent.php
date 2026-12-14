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
     * @var array<string, mixed>
     * @readonly
     */
    public $payload;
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
        $this->payload = $payload;
        $this->recordedAt = $recordedAt;
        $this->supersedes = $supersedes;
        if ($eventId === '') { throw new \InvalidArgumentException('event_id is required'); }
        if ($decisionId === '') { throw new \InvalidArgumentException('decision_id is required'); }
        if ($recordedAt < 0) { throw new \InvalidArgumentException('recorded_at cannot be negative'); }
        if ($supersedes === $eventId) { throw new \InvalidArgumentException('an event cannot supersede itself'); }
        self::refuseUnsupportedFields($eventType, $payload);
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
            && self::normalised($this->payload) === self::normalised($other->payload);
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
