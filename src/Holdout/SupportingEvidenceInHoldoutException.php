<?php
declare(strict_types=1);
namespace Packvium\Holdout;

/**
 * The recommendation cites a decision the split holds out. Refused rather than scored: a
 * recommendation evaluated on the evidence it was derived from measures how well it remembers,
 * not whether it generalises.
 */
final class SupportingEvidenceInHoldoutException extends HoldoutException {}
