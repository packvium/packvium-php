<?php
declare(strict_types=1);
namespace Packvium\Pareto;

/**
 * One profile's Pareto frontier. `winner` is set only when exactly one candidate survived as
 * non-dominated; a genuine trade-off leaves it null and lists every survivor instead.
 */
final readonly class ProfileReport
{
    /**
     * @param list<string> $paretoOptimal
     * @param list<string> $dominated
     */
    public function __construct(
        public string $profile,
        public array $paretoOptimal,
        public array $dominated,
        public ?string $winner = null,
    ) {
        if ($profile === '') { throw new \InvalidArgumentException('profile is required'); }
        if ($winner !== null && !\in_array($winner, $paretoOptimal, true)) {
            throw new \InvalidArgumentException('winner, when set, must be one of the Pareto-optimal engines');
        }
        if ($winner !== null && \count($paretoOptimal) !== 1) {
            throw new \InvalidArgumentException('winner can only be set when exactly one candidate is Pareto-optimal');
        }
    }
}
