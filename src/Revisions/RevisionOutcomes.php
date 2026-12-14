<?php
declare(strict_types=1);
namespace Packvium\Revisions;

use Packvium\Outcomes\OutcomeEvent;
use Packvium\Outcomes\OutcomeEventType;
use Packvium\Outcomes\OutcomeLedger;
use Packvium\Support\JsonValue;
use stdClass;

/**
 * Approved plan revisions as labelled evidence for historical evaluation.
 * `packvium.revision_outcomes` is the reference.
 *
 * A revision records what differed from an approved plan; this appends those records to an
 * `OutcomeLedger`, where `Holdout` already evaluates recommendations on untouched history. It
 * adds no second evaluator and no second store.
 *
 * - **Traceable.** Every event id is the decision, the revision's digest and the event's
 *   sequence, so evidence names one hashed, versioned document. The decision is part of the id
 *   because a ledger's ids are global.
 * - **Append-only.** Recording only calls `OutcomeLedger::record`, which never replaces an
 *   event, and neither the plan nor the revision is changed. Re-recording is idempotent.
 * - **Learning cannot reach a result.** No solver, validator or request reads the ledger.
 *
 * Revisions take no clock, so the integrator passes `$recordedAt` from its own system.
 */
final class RevisionOutcomes
{
    /**
     * The ledger events one revision's exceptions become; the root records none. O(n) for n
     * events, plus the digest over the document.
     *
     * @param stdClass|array<string,mixed> $revision
     * @return list<OutcomeEvent>
     * @throws PlanRevisionException `invalid_revision` when the document is not a revision
     */
    public static function revisionOutcomeEvents($revision, string $decisionId, int $recordedAt): array
    {
        if (!JsonValue::isObject($revision) || JsonValue::get($revision, 'format') !== PlanRevision::FORMAT) {
            throw new PlanRevisionException('invalid_revision', 'not a ' . PlanRevision::FORMAT . ' document');
        }
        $digest = PlanRevision::digest($revision);
        $events = [];
        foreach (JsonValue::get($revision, 'events') ?? [] as $event) {
            $type = JsonValue::get($event, 'type');
            $events[] = new OutcomeEvent(
                "{$decisionId}@{$digest}#" . JsonValue::get($event, 'sequence'),
                $decisionId,
                self::eventType($type),
                self::payload($type, $event),
                $recordedAt,
            );
        }
        return $events;
    }

    /**
     * Append one revision's exceptions to `$ledger`, and return what the ledger holds for them.
     *
     * @param stdClass|array<string,mixed> $revision
     * @return list<OutcomeEvent>
     */
    public static function recordRevision(OutcomeLedger $ledger, $revision, string $decisionId, int $recordedAt): array
    {
        return \array_map(
            static fn(OutcomeEvent $event): OutcomeEvent => $ledger->record($event),
            self::revisionOutcomeEvents($revision, $decisionId, $recordedAt),
        );
    }

    private static function eventType(string $type): string
    {
        return match ($type) {
            'item_missing' => OutcomeEventType::ITEM_MISSING,
            'container_substituted' => OutcomeEventType::ACTUAL_CARTON,
            // A lock is an operator deciding where an item goes instead of the plan, which is
            // what an override is -- and why holdout reports it against the baseline.
            'placement_locked' => OutcomeEventType::OPERATOR_OVERRIDE,
            'placement_verified' => OutcomeEventType::PLACEMENT_VERIFIED,
        };
    }

    /**
     * @param stdClass|array<string,mixed> $event
     * @return array<string,mixed>
     */
    private static function payload(string $type, $event): array
    {
        $placement = JsonValue::get($event, 'placement');
        return match ($type) {
            'item_missing' => [
                'item_type' => JsonValue::get($event, 'item_type'),
                'quantity' => JsonValue::get($event, 'quantity'),
            ],
            'container_substituted' => ['carton_id' => JsonValue::get(JsonValue::get($event, 'replacement'), 'id')],
            'placement_locked' => ['reason_code' => 'placement_locked'],
            'placement_verified' => [
                'item_type' => JsonValue::get($placement, 'item_type'),
                'container_type' => JsonValue::get($placement, 'container_type'),
            ],
        };
    }
}
