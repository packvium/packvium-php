<?php
declare(strict_types=1);

namespace Packvium\Tests;

use Packvium\Outcomes\DuplicateEventMismatchException;
use Packvium\Outcomes\OutcomeEvent;
use Packvium\Outcomes\OutcomeEventNotFoundException;
use Packvium\Outcomes\OutcomeEventType;
use Packvium\Outcomes\OutcomeLedger;

/**
 * The append-only outcome ledger. Mirrors `packvium-python/tests/test_outcomes.py`.
 *
 * The distinction worth reading twice is `viewAsOf` against `currentView`: both fold the same
 * immutable events, and only one of them is safe to reconstruct a past belief with.
 */
final class OutcomeLedgerTest extends TestCase
{
    private static function shipped(string $eventId, string $decisionId, int $at, string $carton = 'box-a', ?string $supersedes = null): OutcomeEvent
    {
        return new OutcomeEvent($eventId, $decisionId, OutcomeEventType::ACTUAL_CARTON,
            ['carton_id' => $carton, 'catalog_version' => 1], $at, $supersedes);
    }

    /**
     * @param list<OutcomeEvent> $events
     * @return list<string>
     */
    private static function ids(array $events): array
    {
        return array_map(static fn(OutcomeEvent $event): string => $event->eventId, $events);
    }

    // ------------------------------------------------- append-only and idempotent

    public static function testARecordedEventComesBackForItsDecision(): void
    {
        $ledger = new OutcomeLedger();
        $ledger->record(self::shipped('e1', 'd1', 100));
        self::assertSame(['e1'], self::ids($ledger->eventsForDecision('d1')));
    }

    public static function testAnUnknownDecisionHasAnEmptyHistoryRatherThanRaising(): void
    {
        self::assertSame([], (new OutcomeLedger())->eventsForDecision('never-shipped'));
    }

    /** Duplicate delivery is a fact of every queue: neither doubled nor an error. */
    public static function testRecordingTheIdenticalEventTwiceIsANoOp(): void
    {
        $ledger = new OutcomeLedger();
        $first = $ledger->record(self::shipped('e1', 'd1', 100));
        $again = $ledger->record(self::shipped('e1', 'd1', 100));
        self::assertSame($first, $again);
        self::assertCount(1, $ledger->eventsForDecision('d1'));
    }

    /** A duplicate delivery repeats an event; it does not carry a different one wearing its id. */
    public static function testReusingAnEventIdForDifferentContentIsRefused(): void
    {
        $ledger = new OutcomeLedger();
        $ledger->record(self::shipped('e1', 'd1', 100, 'box-a'));
        self::assertThrowsMatching(DuplicateEventMismatchException::class, "event id 'e1' was already recorded with different content",
            static fn() => $ledger->record(self::shipped('e1', 'd1', 100, 'box-b')));
    }

    public static function testEventsComeBackInRecordedOrder(): void
    {
        $ledger = new OutcomeLedger();
        foreach ([300, 100, 200] as $index => $at) {
            $ledger->record(self::shipped('e' . ($index + 1), 'd1', $at));
        }
        self::assertSame(['e1', 'e2', 'e3'], self::ids($ledger->eventsForDecision('d1')));
    }

    public static function testDecisionsAreKeptApart(): void
    {
        $ledger = new OutcomeLedger();
        $ledger->record(self::shipped('e1', 'd1', 100));
        $ledger->record(self::shipped('e2', 'd2', 100));
        self::assertSame(['e1'], self::ids($ledger->eventsForDecision('d1')));
        self::assertSame(['e2'], self::ids($ledger->eventsForDecision('d2')));
    }

    // ------------------------------------------- a correction supersedes, never overwrites

    private static function corrected(): OutcomeLedger
    {
        $ledger = new OutcomeLedger();
        $ledger->record(self::shipped('e1', 'd1', 100, 'box-a'));
        $ledger->record(self::shipped('e2', 'd1', 200, 'box-b', 'e1'));
        return $ledger;
    }

    public static function testTheCorrectionReplacesTheOriginalInTheCurrentView(): void
    {
        self::assertSame(['e2'], self::ids(self::corrected()->currentView('d1')));
    }

    /** A correction that erased what it corrected would make the ledger a mutable store. */
    public static function testTheOriginalIsStillInTheUnfoldedHistory(): void
    {
        self::assertSame(['e1', 'e2'], self::ids(self::corrected()->eventsForDecision('d1')));
    }

    public static function testSupersedingAnEventTheLedgerHasNeverSeenIsRefused(): void
    {
        self::assertThrowsMatching(OutcomeEventNotFoundException::class, "event 'e2' supersedes unknown event 'ghost'",
            static fn() => (new OutcomeLedger())->record(self::shipped('e2', 'd1', 200, 'box-a', 'ghost')));
    }

    public static function testAnEventCannotSupersedeItself(): void
    {
        self::assertThrowsMatching(\InvalidArgumentException::class, 'cannot supersede itself',
            static fn() => self::shipped('e1', 'd1', 100, 'box-a', 'e1'));
    }

    // ---------------------------------------- time travel is narrower than the current view

    private static function travelled(): OutcomeLedger
    {
        $ledger = new OutcomeLedger();
        $ledger->record(self::shipped('e1', 'd1', 100, 'box-a'));
        $ledger->record(self::shipped('e2', 'd1', 300, 'box-b', 'e1'));
        return $ledger;
    }

    public static function testBeforeAnythingWasRecordedTheViewIsEmpty(): void
    {
        self::assertSame([], self::travelled()->viewAsOf('d1', 50));
    }

    public static function testBetweenTheEventAndItsCorrectionTheOriginalStillStands(): void
    {
        $view = self::travelled()->viewAsOf('d1', 200);
        self::assertSame(['e1'], self::ids($view));
        self::assertSame('box-a', $view[0]->payload['carton_id']);
    }

    public static function testAfterTheCorrectionTheCorrectionApplies(): void
    {
        self::assertSame(['e2'], self::ids(self::travelled()->viewAsOf('d1', 400)));
    }

    /** An event recorded at the instant asked about was not yet part of what was believed. */
    public static function testTheBoundaryIsStrictlyBefore(): void
    {
        self::assertSame([], self::travelled()->viewAsOf('d1', 100));
    }

    public static function testTheCurrentViewDisagreesWithThePastOneOnPurpose(): void
    {
        $ledger = self::travelled();
        self::assertSame(['e1'], self::ids($ledger->viewAsOf('d1', 200)));
        self::assertSame(['e2'], self::ids($ledger->currentView('d1')));
    }

    public static function testANegativeInstantIsRefused(): void
    {
        self::assertThrowsMatching(\InvalidArgumentException::class, 'as-of time cannot be negative',
            static fn() => self::travelled()->viewAsOf('d1', -1));
    }

    // ------------------------------------------------------------- several kinds at once

    public static function testAShipmentAndItsDamageBothStand(): void
    {
        $ledger = new OutcomeLedger();
        $ledger->record(self::shipped('e1', 'd1', 100));
        $ledger->record(new OutcomeEvent('e2', 'd1', OutcomeEventType::DAMAGE,
            ['reason_code' => 'crushed_corner', 'severity' => 'minor'], 200));
        $kinds = array_map(static fn(OutcomeEvent $event): string => $event->eventType, $ledger->currentView('d1'));
        sort($kinds, SORT_STRING);
        self::assertSame(['actual_carton', 'damage'], $kinds);
    }

    /** The decision id is the ledger's only index; an event without one could never be read back. */
    public static function testAnEventWithoutADecisionIdIsRefused(): void
    {
        self::assertThrowsMatching(\InvalidArgumentException::class, 'decision_id is required',
            static fn() => new OutcomeEvent('e1', '', OutcomeEventType::ACTUAL_CARTON,
                ['carton_id' => 'box-a', 'catalog_version' => 1], 100));
    }

    // ------------------------------------------------------- what "identical" means here

    /** Members in another order are the same payload, as two equal Python dicts are. */
    public static function testAPayloadWrittenInAnotherOrderIsTheSameEvent(): void
    {
        $ledger = new OutcomeLedger();
        $first = $ledger->record(self::shipped('e1', 'd1', 100));
        $again = $ledger->record(new OutcomeEvent('e1', 'd1', OutcomeEventType::ACTUAL_CARTON,
            ['catalog_version' => 1, 'carton_id' => 'box-a'], 100));
        self::assertSame($first, $again);
    }

    /** Compared strictly: `1` and `1.0` are different payloads here, where Python's `==` agrees. */
    public static function testAnIntegerAndAnEqualFloatAreDifferentContent(): void
    {
        $ledger = new OutcomeLedger();
        $ledger->record(self::shipped('e1', 'd1', 100));
        self::assertThrows(DuplicateEventMismatchException::class,
            static fn() => $ledger->record(new OutcomeEvent('e1', 'd1', OutcomeEventType::ACTUAL_CARTON,
                ['carton_id' => 'box-a', 'catalog_version' => 1.0], 100)));
    }
}
