<?php
declare(strict_types=1);
namespace Packvium\Pareto;

/**
 * One profile's Pareto frontier. `winner` is set only when exactly one candidate survived as
 * non-dominated; a genuine trade-off leaves it null and lists every survivor instead.
 */
final class ProfileReport
{
    /**
     * @readonly
     * @var string
     */
    public $profile;
    /**
     * @var list<string>
     * @readonly
     */
    public $paretoOptimal;
    /**
     * @var list<string>
     * @readonly
     */
    public $dominated;
    /**
     * @readonly
     * @var string|null
     */
    public $winner;
    /**
     * @param list<string> $paretoOptimal
     * @param list<string> $dominated
     */
    public function __construct(
        string $profile,
        array $paretoOptimal,
        array $dominated,
        ?string $winner = null
    ) {
        $this->profile = $profile;
        $this->paretoOptimal = $paretoOptimal;
        $this->dominated = $dominated;
        $this->winner = $winner;
        if ($profile === '') { throw new \InvalidArgumentException('profile is required'); }
        if ($winner !== null && !\in_array($winner, $paretoOptimal, true)) {
            throw new \InvalidArgumentException('winner, when set, must be one of the Pareto-optimal engines');
        }
        if ($winner !== null && \count($paretoOptimal) !== 1) {
            throw new \InvalidArgumentException('winner can only be set when exactly one candidate is Pareto-optimal');
        }
    }
}
