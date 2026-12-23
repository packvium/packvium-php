<?php
declare(strict_types=1);

namespace Packvium\Tests;

use Packvium\Outcomes\DuplicateEventMismatchException;
use Packvium\Outcomes\OutcomeEvent;
use Packvium\Outcomes\OutcomeEventNotFoundException;
use Packvium\Outcomes\OutcomeEventType;
use Packvium\Outcomes\OutcomeLedger;
use Packvium\Outcomes\UnsupportedOutcomeFieldException;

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

    private static function scored(mixed $score): OutcomeEvent
    {
        return new OutcomeEvent('e1', 'd1', OutcomeEventType::ALTERNATIVE_CHOSEN,
            ['alternative_index' => 0, 'objective_score' => $score], 1);
    }

    public static function testANanIsRefusedAtAnyDepthAndAnInfinityIsANumber(): void
    {
        foreach ([NAN, [1, NAN], (object) ['a' => [NAN]]] as $score) {
            try {
                self::scored($score);
                self::assertTrue(false, 'a NaN must be refused');
            } catch (\InvalidArgumentException $error) {
                self::assertSame("payload field 'objective_score' is not a number", $error->getMessage());
            }
        }
        self::assertSame(INF, self::scored(INF)->payload['objective_score']);
    }

    public static function testNestedValuesAreCopiedAndReadLikeTopLevelNumbers(): void
    {
        $nested = (object) ['deep' => [2.0]];
        $event = self::scored([-0.0, $nested]);
        $nested->deep[] = 4;
        self::assertSame(0, $event->payload['objective_score'][0]);
        self::assertSame([2], $event->payload['objective_score'][1]->deep);
        self::assertTrue($event->equals(self::scored([0, (object) ['deep' => [2]]])));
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

    /**, D-6: compared after the integer admission, so `1` and `1.0` are one value. */
    public static function testAnIntegerAndAnEqualFloatAreTheSameContent(): void
    {
        $ledger = new OutcomeLedger();
        $first = $ledger->record(self::shipped('e1', 'd1', 100));
        $again = $ledger->record(new OutcomeEvent('e1', 'd1', OutcomeEventType::ACTUAL_CARTON,
            ['carton_id' => 'box-a', 'catalog_version' => 1.0], 100));
        self::assertSame($first, $again);
        self::assertSame(1, $again->payload['catalog_version']);
    }

    public static function testNegativeZeroIsZero(): void
    {
        $ledger = new OutcomeLedger();
        $ledger->record(new OutcomeEvent('e1', 'd1', OutcomeEventType::ITEM_MISSING, ['item_type' => 'cube', 'quantity' => 0], 100));
        $ledger->record(new OutcomeEvent('e1', 'd1', OutcomeEventType::ITEM_MISSING, ['item_type' => 'cube', 'quantity' => -0.0], 100));
        self::assertSame(1, \count($ledger->eventsForDecision('d1')));
    }

    public static function testADifferentNumberIsStillAMismatch(): void
    {
        $ledger = new OutcomeLedger();
        $ledger->record(new OutcomeEvent('e1', 'd1', OutcomeEventType::ITEM_MISSING, ['item_type' => 'cube', 'quantity' => 5], 100));
        self::assertThrows(DuplicateEventMismatchException::class,
            static fn() => $ledger->record(new OutcomeEvent('e1', 'd1', OutcomeEventType::ITEM_MISSING,
                ['item_type' => 'cube', 'quantity' => 5.5], 100)));
    }

    /**: replaces 's `testAFloatPastTheExactRangeIsRefused`; a number past the range is admitted as given. */
    public static function testANumberPastTheExactRangeIsAdmittedAsGiven(): void
    {
        foreach ([9007199254740992.0, -9007199254740992.0, 1e300, 9007199254740992, \PHP_INT_MAX] as $quantity) {
            $event = new OutcomeEvent('e1', 'd1', OutcomeEventType::ITEM_MISSING, ['item_type' => 'cube', 'quantity' => $quantity], 100);
            self::assertSame($quantity, $event->payload['quantity']);
        }
        $edge = new OutcomeEvent('e1', 'd1', OutcomeEventType::ITEM_MISSING, ['item_type' => 'cube', 'quantity' => 9007199254740991], 100);
        self::assertSame(9007199254740991, $edge->payload['quantity']);
    }

    private static function chosen(int|float $score, string $eventId = 'e1'): OutcomeEvent
    {
        return new OutcomeEvent($eventId, 'd1', OutcomeEventType::ALTERNATIVE_CHOSEN, ['objective_score' => $score], 0);
    }

    /** A repeat that names other payload fields, with equal values where they overlap, is not the same content. */
    public static function testARepeatWithOtherPayloadFieldsIsAMismatch(): void
    {
        $ledger = new OutcomeLedger();
        $first = $ledger->record(self::chosen(5));
        $other = new OutcomeEvent('e1', 'd1', OutcomeEventType::ALTERNATIVE_CHOSEN, ['alternative_index' => 5], 0);
        self::assertThrows(DuplicateEventMismatchException::class, static fn() => $ledger->record($other));
        self::assertSame([$first], $ledger->eventsForDecision('d1'));
    }

    /**: a stored `alternative_chosen` event with a real score loaded at v1.13.0 and keeps its integer. */
    public static function testAnExactIntegerPastTheRangeReplaysLosslessly(): void
    {
        $score = self::oneBoxScore()[1];
        self::assertSame(3628738960000000000, $score);
        foreach ([9007199254740992, -9007199254740992, 9007199254740993, -9007199254740993, $score, $score + 1, \PHP_INT_MAX, \PHP_INT_MIN] as $value) {
            self::assertSame($value, self::chosen($value)->payload['objective_score']);
        }
    }

    public static function testAnEqualRepeatIsIdempotentAndANeighbourIsDifferentContent(): void
    {
        $ledger = new OutcomeLedger();
        $first = $ledger->record(self::chosen(3628738960000000000));
        self::assertSame($first, $ledger->record(self::chosen(3628738960000000000)));
        foreach ([3628738960000000001, 3628738959999999999, -3628738960000000000] as $other) {
            self::assertThrows(DuplicateEventMismatchException::class, static fn() => $ledger->record(self::chosen($other)));
        }
        self::assertSame([$first], $ledger->eventsForDecision('d1'));
    }

    /** An int and the float equal to it are one content; the float beside it is another. */
    public static function testAnIntAndTheEqualFloatAreOneContentPastTheRange(): void
    {
        foreach ([[3628738960000000000, 3628738960000000000.0], [1 << 60, (float) (1 << 60)], [\PHP_INT_MIN, -9.2233720368547758E18]] as [$integer, $number]) {
            $ledger = new OutcomeLedger();
            $first = $ledger->record(self::chosen($integer));
            self::assertSame($first, $ledger->record(self::chosen($number)));
            self::assertSame([$first], $ledger->eventsForDecision('d1'));
        }
        $ledger = new OutcomeLedger();
        $first = $ledger->record(self::chosen(3628738960000000000));
        foreach ([3628738960000000000.0 + 512.0, 3628738960000000000.0 - 512.0, 9.2233720368547758E18] as $neighbour) {
            self::assertThrows(DuplicateEventMismatchException::class, static fn() => $ledger->record(self::chosen($neighbour)));
        }
        self::assertSame([$first], $ledger->eventsForDecision('d1'));
        $max = new OutcomeLedger();
        $max->record(self::chosen(\PHP_INT_MAX));
        self::assertThrows(DuplicateEventMismatchException::class, static fn() => $max->record(self::chosen(9.2233720368547758E18)));
    }

    /**: a refused event, of either kind, leaves the ledger as it was. */
    public static function testARefusedEventLeavesTheLedgerUnchanged(): void
    {
        $ledger = new OutcomeLedger();
        $kept = $ledger->record(self::chosen(3628738960000000000));
        self::assertThrows(UnsupportedOutcomeFieldException::class,
            static fn() => new OutcomeEvent('e2', 'd1', OutcomeEventType::ALTERNATIVE_CHOSEN, ['unsupported' => 1], 0));
        self::assertThrows(DuplicateEventMismatchException::class,
            static fn() => $ledger->record(self::chosen(3628738960000000001)));
        self::assertThrows(OutcomeEventNotFoundException::class,
            static fn() => $ledger->record(new OutcomeEvent('e3', 'd1', OutcomeEventType::ALTERNATIVE_CHOSEN,
                ['objective_score' => 3628738960000000000], 0, 'missing')));
        self::assertSame([$kept], $ledger->eventsForDecision('d1'));
    }

    public static function testEventsReplayInRecordedOrder(): void
    {
        $ledger = new OutcomeLedger();
        foreach ([3628738960000000000, 5, 9007199254740993] as $index => $score) {
            $ledger->record(self::chosen($score, "e{$index}"));
        }
        self::assertSame(['e0', 'e1', 'e2'], \array_map(static fn(OutcomeEvent $e): string => $e->eventId, $ledger->eventsForDecision('d1')));
    }

    public static function testAnEventTypeThatIsNotAMemberIsRefusedAtConstruction(): void
    {
        self::assertThrowsMatching(UnsupportedOutcomeFieldException::class, "unsupported event type 'note'",
            static fn() => new OutcomeEvent('e1', 'd1', 'note', [], 100));
    }
}
