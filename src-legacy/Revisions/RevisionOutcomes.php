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
     * The revision passes the reader's guard before any event is derived, and each
     * event id spells the admitted integer sequence.
     *
     * @param stdClass|array<string,mixed>|mixed $revision
     * @return list<OutcomeEvent>
     * @throws PlanRevisionException `invalid_revision` when the document is not a revision the
     *     reader accepts, `invalid_event` when one of its events is not an event a revision carries
     */
    public static function revisionOutcomeEvents($revision, string $decisionId, int $recordedAt): array
    {
        $document = self::objectForm($revision);
        $admitted = PlanRevision::admittedEvents($document);
        $digest = PlanRevision::digest($document);
        $events = [];
        foreach ($admitted as [$sequence, $event]) {
            $type = JsonValue::get($event, 'type');
            $events[] = new OutcomeEvent(
                "{$decisionId}@{$digest}#{$sequence}",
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
            static function (OutcomeEvent $event) use ($ledger): OutcomeEvent {
                return $ledger->record($event);
            },
            self::revisionOutcomeEvents($revision, $decisionId, $recordedAt),
        );
    }

    private static function eventType(string $type): string
    {
        switch ($type) {
            case 'item_missing':
                return OutcomeEventType::ITEM_MISSING;
            case 'container_substituted':
                return OutcomeEventType::ACTUAL_CARTON;
            case 'placement_locked':
                return OutcomeEventType::OPERATOR_OVERRIDE;
            case 'placement_verified':
                return OutcomeEventType::PLACEMENT_VERIFIED;
        }
    }

    /**
     * The object form the revision reader admits. An associative array is a revision decoded with
     * `json_decode($text, true)`, which 1.13.0 accepted here; re-reading it as JSON keeps that
     * input working without loosening the reader's own guard. Text that cannot be re-encoded is
     * refused as `invalid_json`.
     *
     * @param mixed $revision
     * @return mixed
     */
    private static function objectForm($revision)
    {
        if (!\is_array($revision) || JsonValue::isList($revision)) {
            return $revision;
        }
        return PlanRevision::parse((string) \json_encode($revision, \JSON_PRESERVE_ZERO_FRACTION));
    }

    /**
     * @param stdClass|array<string,mixed> $event
     * @return array<string,mixed>
     */
    private static function payload(string $type, $event): array
    {
        $placement = JsonValue::get($event, 'placement');
        switch ($type) {
            case 'item_missing':
                return [
                    'item_type' => JsonValue::get($event, 'item_type'),
                    'quantity' => JsonValue::get($event, 'quantity'),
                ];
            case 'container_substituted':
                return ['carton_id' => JsonValue::get(JsonValue::get($event, 'replacement'), 'id')];
            case 'placement_locked':
                return ['reason_code' => 'placement_locked'];
            case 'placement_verified':
                return [
                    'item_type' => JsonValue::get($placement, 'item_type'),
                    'container_type' => JsonValue::get($placement, 'container_type'),
                ];
        }
    }
}
