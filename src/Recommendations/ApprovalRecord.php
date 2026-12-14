<?php
declare(strict_types=1);
namespace Packvium\Recommendations;

/**
 * The immutable record of one approval: which recommendation, when, and which new registry
 * version publishing it produced. Rolling back is publishing the previous snapshot again;
 * `$publishedVersion` is the handle.
 */
final readonly class ApprovalRecord
{
    public function __construct(
        public string $recommendationId,
        public int $approvedAt,
        public int $publishedVersion,
    ) {
        if ($recommendationId === '') { throw new \InvalidArgumentException('recommendation_id is required'); }
        if ($approvedAt < 0) { throw new \InvalidArgumentException('approved_at cannot be negative'); }
        if ($publishedVersion <= 0) { throw new \InvalidArgumentException('published_version must be positive'); }
    }
}
