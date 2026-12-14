<?php
declare(strict_types=1);
namespace Packvium\Outcomes;

/**
 * A payload field is not in the closed vocabulary of its event type, refused at construction.
 * This is the ledger's PII guard: a field it does not know -- a free-text note that might hold
 * a name or an address -- can never be stored.
 */
final class UnsupportedOutcomeFieldException extends OutcomeException {}
