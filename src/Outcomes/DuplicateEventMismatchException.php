<?php
declare(strict_types=1);
namespace Packvium\Outcomes;

/**
 * The same event id was recorded again with different content. A duplicate delivery repeats
 * the identical event; it never carries a different one under the same id.
 */
final class DuplicateEventMismatchException extends OutcomeException {}
