<?php
declare(strict_types=1);
namespace Packvium\Outcomes;

/**
 * What one ledger event records about a decision, each with a closed payload vocabulary.
 *
 * Constants rather than a PHP enum, as Python's `OutcomeEventType` is a `str` enum: the value
 * is the type, and the published PHP 7.3 tree lowers an enum to exactly these constants anyway.
 * `ITEM_MISSING` and `PLACEMENT_VERIFIED` arrive from approved plan revisions
 * (`Packvium\Revisions\RevisionOutcomes`).
 */
final class OutcomeEventType
{
    public const ALTERNATIVE_CHOSEN = 'alternative_chosen';
    public const ACTUAL_CARTON = 'actual_carton';
    public const MEASURED_DIMENSIONS = 'measured_dimensions';
    public const MEASURED_WEIGHT = 'measured_weight';
    public const REPACK = 'repack';
    public const DAMAGE = 'damage';
    public const RETURN = 'return';
    public const OPERATOR_OVERRIDE = 'operator_override';
    public const ITEM_MISSING = 'item_missing';
    public const PLACEMENT_VERIFIED = 'placement_verified';

    /**
     * The payload fields each type accepts, sorted: ids, numeric measurements and enumerated
     * reason codes, and no free-text field a caller could smuggle personal data into. A field
     * outside its type's list is refused at construction, never dropped and never stored.
     *
     * @var array<string,list<string>>
     */
    public const ALLOWED_FIELDS = [
        self::ALTERNATIVE_CHOSEN => ['alternative_index', 'objective_score'],
        self::ACTUAL_CARTON => ['carton_id', 'catalog_version'],
        self::MEASURED_DIMENSIONS => ['height_mm', 'length_mm', 'width_mm'],
        self::MEASURED_WEIGHT => ['weight_g'],
        self::REPACK => ['new_carton_id', 'reason_code'],
        self::DAMAGE => ['reason_code', 'severity'],
        self::RETURN => ['reason_code'],
        self::OPERATOR_OVERRIDE => ['operator_id', 'reason_code'],
        self::ITEM_MISSING => ['item_type', 'quantity'],
        self::PLACEMENT_VERIFIED => ['container_type', 'item_type'],
    ];
}
