<?php
declare(strict_types=1);
namespace Packvium\Simulation;

/**
 * The exact, recorded configuration one scenario ran against.
 *
 * Every field is an explicit version number, or null when that registry was not consulted --
 * never "current" -- so a stored `ScenarioResult` replays byte for byte however far the
 * registries' histories have grown since. The numbers are the ones `CatalogRegistry`,
 * `CarrierRegistry` and `PolicyRegistry` hand out; `$policyVersions` pins individual rules the
 * way `PolicyRegistry::resolveVersions` takes them, and is stored sorted by rule id, then
 * version.
 */
final readonly class ScenarioVersionPin
{
    /** @var list<array{0:string,1:int}> */
    public array $policyVersions;

    /** @param list<array{0:string,1:int}> $policyVersions */
    public function __construct(
        public ?int $catalogVersion = null,
        public ?int $tariffVersion = null,
        public ?int $policyVersion = null,
        array $policyVersions = [],
        public ?string $solverVersion = null,
    ) {
        if ($catalogVersion === null && $tariffVersion === null && $policyVersion === null
            && $solverVersion === null && $policyVersions === []) {
            throw new \InvalidArgumentException('a version pin must set at least one of its fields');
        }
        foreach ([$catalogVersion, $tariffVersion, $policyVersion] as $version) {
            if ($version !== null && $version <= 0) {
                throw new \InvalidArgumentException('version numbers must be positive');
            }
        }
        $ruleIds = [];
        foreach ($policyVersions as [$ruleId, $version]) {
            if ($ruleId === '' || $version <= 0) {
                throw new \InvalidArgumentException('policy version pins require a rule id and positive version');
            }
            $ruleIds[$ruleId] = true;
        }
        if (\count($ruleIds) !== \count($policyVersions)) {
            throw new \InvalidArgumentException('a version pin cannot name the same policy rule twice');
        }
        // Ids are unique by now, so the rule id alone orders the pins.
        \usort($policyVersions, static fn(array $left, array $right): int => \strcmp($left[0], $right[0]));
        $this->policyVersions = \array_values($policyVersions);
        if ($solverVersion === '') {
            throw new \InvalidArgumentException('solver_version must be non-empty when supplied');
        }
    }
}
