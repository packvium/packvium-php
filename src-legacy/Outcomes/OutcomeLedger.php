<?php
declare(strict_types=1);
namespace Packvium\Outcomes;

use Packvium\Support\PyFormat;

/**
 * Append-only store of outcome events, indexed by decision. `packvium.outcomes` is
 * the reference.
 *
 * Every event names the decision it is about and is keyed by its own id, so a duplicate
 * delivery is idempotent. A correction never rewrites an earlier event; it names the event it
 * supersedes, so the raw history keeps everything ever recorded while `currentView` and
 * `viewAsOf` fold corrections in. Nothing here reads, re-runs or overrides a packing's own
 * validation: the ledger only appends structured facts about a decision another, already
 * validated system produced.
 *
 * An in-memory reference implementation of the contract, as the commerce registries are; a
 * deployment backs it with durable, append-only storage.
 */
final class OutcomeLedger
{
    /** @var array<string,OutcomeEvent> */
    private $byId = [];

    /** @var array<string,list<string>> */
    private $byDecision = [];

    /**
     * Append `$event`, or return the one already recorded under its id when the content is
     * identical (idempotent duplicate delivery). O(1) plus the payload comparison.
     *
     * @throws DuplicateEventMismatchException when the id was recorded with different content
     * @throws OutcomeEventNotFoundException   when the event supersedes an unknown event
     */
    public function record(OutcomeEvent $event): OutcomeEvent
    {
        $existing = $this->byId[$event->eventId] ?? null;
        if ($existing !== null) {
            if (!$existing->equals($event)) {
                throw new DuplicateEventMismatchException(
                    'event id ' . PyFormat::stringRepr($event->eventId) . ' was already recorded with different content',
                );
            }
            return $existing;
        }
        if ($event->supersedes !== null && !isset($this->byId[$event->supersedes])) {
            throw new OutcomeEventNotFoundException(
                'event ' . PyFormat::stringRepr($event->eventId) . ' supersedes unknown event '
                . PyFormat::stringRepr($event->supersedes),
            );
        }
        $this->byId[$event->eventId] = $event;
        $this->byDecision[$event->decisionId][] = $event->eventId;
        return $event;
    }

    /**
     * The complete, unfolded history of one decision in recorded order, superseded events
     * included; empty for a decision never recorded. O(e) for e events of the decision.
     *
     * @return list<OutcomeEvent>
     */
    public function eventsForDecision(string $decisionId): array
    {
        return \array_map(function (string $eventId): OutcomeEvent {
            return $this->byId[$eventId];
        }, $this->byDecision[$decisionId] ?? []);
    }

    /**
     * What was believed about one decision at time `$at`: events recorded strictly before it,
     * with only the corrections that had also been recorded by then. `currentView` cannot
     * answer this -- it folds every correction ever recorded, so a past belief built on it
     * would pull later knowledge backward through time. O(e).
     *
     * @return list<OutcomeEvent>
     */
    public function viewAsOf(string $decisionId, int $at): array
    {
        if ($at < 0) {
            throw new \InvalidArgumentException('as-of time cannot be negative');
        }
        $known = \array_values(\array_filter(
            $this->eventsForDecision($decisionId),
            static function (OutcomeEvent $event) use ($at): bool {
                return $event->recordedAt < $at;
            },
        ));
        return self::withoutSuperseded($known);
    }

    /**
     * The current, corrected understanding of one decision: every event except those a later
     * correction superseded. History is never discarded. O(e).
     *
     * @return list<OutcomeEvent>
     */
    public function currentView(string $decisionId): array
    {
        return self::withoutSuperseded($this->eventsForDecision($decisionId));
    }

    /**
     * @param list<OutcomeEvent> $events
     * @return list<OutcomeEvent>
     */
    private static function withoutSuperseded(array $events): array
    {
        $superseded = [];
        foreach ($events as $event) {
            if ($event->supersedes !== null) {
                $superseded[$event->supersedes] = true;
            }
        }
        return \array_values(\array_filter(
            $events,
            static function (OutcomeEvent $event) use ($superseded): bool {
                return !isset($superseded[$event->eventId]);
            },
        ));
    }
}
