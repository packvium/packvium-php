<?php
declare(strict_types=1);

namespace Packvium;

use Packvium\Algorithm\{Deadline, FixedLoad, FixedPlacementAdmission, ObjectiveBoundScope, ObjectiveBounds, SolverOrchestrator};
use Packvium\Support\{RequestObjects, StableSorter, UnsupportedPlacements};
use Packvium\Config\PackingConfig;
use Packvium\Domain\{Container, FixedPlacement, Item, PackingRequest, PalletOverhang, UnpackedItem, UnratedWeightException};
use Packvium\Extension\ExtensionRegistry;
use Packvium\Objective\{LandedCostSolutionScorer, ObjectiveRegistry, SolutionScorer, UnknownObjectiveException};
use Packvium\Result\{
    AlgorithmReport,
    PackingResult,
    PackingStatus,
    ResultFact,
    TerminationSummary
};
use Packvium\Validation\IndependentSolutionValidator;

final class Packer
{
    /**
     * @readonly
     * @var \Packvium\Config\PackingConfig
     */
    private $config;
    /**
     * @readonly
     * @var \Packvium\Extension\ExtensionRegistry
     */
    private $extensions;
    /**
     * @readonly
     * @var \Packvium\Objective\SolutionScorer|null
     */
    private $solutionScorer;
    /**
     * @readonly
     * @var \Closure|null
     */
    private $clock;
    public function __construct(?PackingConfig $config = null, ?ExtensionRegistry $extensions = null, ?SolutionScorer $solutionScorer = null, ?\Closure $clock = null)
    {
        $config = $config ?? new PackingConfig();
        $extensions = $extensions ?? new ExtensionRegistry();
        $this->config = $config;
        $this->extensions = $extensions;
        $this->solutionScorer = $solutionScorer;
        $this->clock = $clock;
    }

    /**
     * The request's lower bound in the objective's score order, or null.
     *
     * Over every instance, fixed placements included. A custom solution scorer
     * ranks by positions the bound knows nothing about, so it gets none.
     *
     * @return list<int>|null
     */
    private function objectiveBound(PackingRequest $request): ?array
    {
        if ($this->solutionScorer !== null
            || ObjectiveBoundScope::order($request->containers, $this->config->objective) === null
        ) {
            return null;
        }
        return ObjectiveBounds::forRequest($request->instances(), $request->containers,
            $this->config->objective, $this->config);
    }

    /**
     * The status and `optimality` fact one ranked result states (OPTIMALITY-GAP.md § 1.3).
     *
     * Attainment is the only route to `optimal`: a complete result whose score meets the bound
     * on every position is proven, and nothing else is -- an exhausted candidate set covers
     * only the points it generated. A null fact keeps the one derived from the status alone,
     * which is every result the bound does not speak for (§ 1.5).
     *
     * @param list<int|float|string> $score
     * @param list<int>|null $objectiveBound
     * @return array{0:PackingStatus,1:?ResultFact}
     */
    private static function statedOptimality(string $status, array $score, ?array $objectiveBound, bool $complete): array
    {
        if ($objectiveBound === null || $status === PackingStatus::InvalidResult) {
            return [$status, null];
        }
        $fields = ObjectiveBounds::statement($score, $objectiveBound);
        if ($fields === null) {
            return [$status, null];
        }
        if ($complete && !array_key_exists('gap_key', $fields)) {
            $status = PackingStatus::Optimal;
        }
        $code = $status === PackingStatus::Optimal ? 'proven_optimal' : ($complete ? 'not_proven' : 'best_found');
        return [$status, new ResultFact($code, $fields)];
    }

    /**
     * @param list<Item> $items @param list<Container> $containers @param list<FixedPlacement> $fixedPlacements
     * @param ?string $currency the ISO 4217 code the request's prices are in, echoed by the result (1.10)
     */
    public function pack(array $items, array $containers, array $fixedPlacements = [], ?string $currency = null): PackingResult
    {
        // The JSON path's rules, with the JSON path's reason and field: a request
        // built from objects is refused exactly where the same request as JSON would be.
        RequestObjects::check($items, $containers, $this->config, $fixedPlacements, $currency);
        return $this->solve($items, $containers, $fixedPlacements, $currency);
    }

    /**
     * The pack once the request's rules have passed. Private, so the public entry always
     * checks; `ArrayCodec` reaches it after `RequestRules`, which refuses everything
     * `RequestObjects` would.
     *
     * @param list<Item> $items @param list<Container> $containers @param list<FixedPlacement> $fixedPlacements
     */
    /**
     * `$unpacked` in the order the request listed the items, each item's instances by number
     *. Every engine reports this order, whichever search left the items out and in
     * whichever order it gave up on them. O(u log u) for u unpacked instances.
     *
     * @param list<UnpackedItem> $unpacked
     * @param array<array-key, int> $requestOrder
     * @return list<UnpackedItem>
     */
    private static function inRequestOrder(array $unpacked, array $requestOrder): array
    {
        return StableSorter::sortBy($unpacked, static function (UnpackedItem $entry) use ($requestOrder): array {
            return [
                $requestOrder[$entry->instance->item->id],
                $entry->instance->sequence,
            ];
        });
    }

    private function solve(array $items, array $containers, array $fixedPlacements, ?string $currency = null): PackingResult
    {
        // A pallet with an overhang limit is packed as its widened frame from here on, and a
        // standing bag as its turned one, so no solver, bound or validator needs to know the
        // limit or the orientation exists.
        // Any other container is its own frame; asking only for one with a limit or standing
        // keeps `PalletOverhang` uncompiled on every other request, whose heap pays for its code.
        $request = new PackingRequest($items, \array_map(static function (Container $container): Container {
            return $container->palletOverhangLimit === null && $container->bagOrientation === 'flat' ? $container : PalletOverhang::solvingFrame($container);
        }, $containers), $fixedPlacements, $currency);
        // Both cost objectives price the same billed weight, so both need the divisor.
        // There is no library-chosen default: a wrong guess would silently misprice
        // every shipment. `ShippingCostSolutionScorer::fromConfig` still refuses too,
        // as defence in depth; refusing here spares the caller a full solve first.
        if (($this->config->objective === 'shipping_cost' || $this->config->objective === 'lowest_landed_cost')
            && $this->config->dimensionalWeightDivisor === null
        ) {
            throw new UnknownObjectiveException(
                'the ' . $this->config->objective . ' objective requires configuration.dimensional_weight_divisor',
            );
        }
        // Rating some containers and not others would rank a priced packing against an
        // unpriced one as though the unpriced were free. A missing tariff is a static
        // property of the request, so it is refused before any solver runs -- unlike a
        // billed weight past the last bracket, which depends on how the search filled
        // the box and loses a candidate instead. The scorer's own refusal stays
        // as defence in depth for callers scoring a solution they assembled themselves.
        if ($this->config->objective === 'lowest_landed_cost') {
            foreach ($request->containers as $container) {
                if ($container->rateTable === null) {
                    throw new UnknownObjectiveException(
                        'the lowest_landed_cost objective requires a rate_table on every container; '
                        . "'{$container->id}' has none",
                    );
                }
            }
        }
        // Without fixed placements every instance is free; answered here so a request that
        // fixes nothing never compiles the admission it does not use.
        $fixed = $request->fixedPlacements === [] ? new FixedLoad([], $request->instances()) : FixedPlacementAdmission::admit(
            $request,
            $this->config->minimumSupportRatio,
            $this->config->clearance,
            $this->config->maxContainers,
        );
        // Once per pack, from the request alone and before the first solver runs, so that
        // computing the bound never depends on which solver won, how many starts ran or
        // how much of the deadline was left (OPTIMALITY-GAP.md F3).
        $objectiveBound = $this->objectiveBound($request);
        $deadline = Deadline::ofMilliseconds($this->config->timeLimitMs, $this->clock);
        $orchestrator = new SolverOrchestrator(
            $this->extensions->placementConstraints,
            $this->extensions->itemOrderStrategies,
            $this->extensions->solvers,
            $this->extensions->candidateScorer,
            $this->extensions->containerSelector,
        );
        $portfolio = $orchestrator->solvePortfolio(
            $fixed->free,
            $request->containers,
            $this->config,
            $deadline,
            $fixed->containers,
            $objectiveBound,
        );
        $requestOrder = [];
        foreach (array_values($items) as $index => $item) {
            $requestOrder[$item->id] = $index;
        }
        $ranked = [];
        $validator = new IndependentSolutionValidator();
        $scorer = $this->solutionScorer ?? ObjectiveRegistry::resolve($this->config->objective, $this->config);

        foreach ($portfolio->solutions as $raw) {
            $score = $scorer->score($raw)->components;
            $status = ($raw->unpacked !== [] && $raw->timeLimitReached)
                ? PackingStatus::TimeLimit
                : ($raw->unpacked !== [] ? PackingStatus::BestFound : PackingStatus::Feasible);
            $warnings = [];
            if ($this->config->validateResult) {
                // Independent validation re-derives every guarantee from per-item
                // placements. A container built by GridSolver's compact fast path
                // carries a latticeSummary instead; expand it into the
                // identical placements the O(n) path would have built just for this
                // check -- $raw->containers itself, and therefore the returned
                // result, stays compact.
                $validationContainers = array_map(
                    static function ($c) {
                        return $c->latticeSummary !== null
                            ? new \Packvium\Domain\PackedContainer($c->container, $c->sequence, $c->expandPlacements())
                            : $c;
                    },
                    $raw->containers,
                );
                $report = $validator->validate(
                    $request,
                    $validationContainers,
                    $this->config->minimumSupportRatio,
                    $this->config->clearance,
                    $raw->unpacked,
                );
                if (!$report->valid) {
                    $status = PackingStatus::InvalidResult;
                    foreach ($report->issues as $issue) {
                        $warnings[] = $issue->code . ': ' . $issue->detail;
                    }
                }
            }
            $unsupported = UnsupportedPlacements::warning($raw->containers, $this->config->minimumSupportRatio);
            if ($unsupported !== null) {
                $warnings[] = $unsupported;
            }
            $starts = [];
            $winnerMarked = false;
            foreach ($portfolio->starts as $record) {
                $selectedRecord = !$winnerMarked && $record->id === $raw->solverName;
                $winnerMarked = $winnerMarked || $selectedRecord;
                $starts[] = $record->withSelected($selectedRecord);
            }
            $termination = TerminationSummary::aggregate(
                $starts,
                $status === PackingStatus::InvalidResult,
            );
            if($raw->effortLimitReached&&!$raw->timeLimitReached){
                $termination=new \Packvium\Result\ResultFact('effort_limit',$termination->attributes);
            }
            $aggregateTimedOut = $termination->attributes['global_deadline_reached']
                || $raw->timeLimitReached;
            [$status, $optimality] = self::statedOptimality($status, $score, $objectiveBound, $raw->unpacked === []);
            $ranked[] = new PackingResult($status, $raw->containers, self::inRequestOrder($raw->unpacked, $requestOrder), new AlgorithmReport(
                $this->config->profile,
                $raw->solverName,
                $deadline->elapsedMs(),
                $this->config->seed,
                $aggregateTimedOut,
                $raw->effortLimitReached,
                $raw->stats->candidatesEvaluated,
                $raw->stats->placementsAttempted,
                $raw->stats->metrics(),
            ), $score, $warnings, [], null, $termination, $optimality, $this->config->objective, $request->currency);
        }

        $ranked = StableSorter::sortBy($ranked, static function ($result): array {
            return [
                $result->status === PackingStatus::InvalidResult ? 1 : 0,
                $result->score,
                $result->algorithm->solver,
            ];
        });
        $valid = array_values(array_filter(
            $ranked,
            static function ($result): bool {
                return $result->status !== PackingStatus::InvalidResult;
            },
        ));
        $selected = $valid !== [] ? $valid : $ranked;
        $best = $selected[0];
        // The search ranks an unpriceable packing worst so that any priceable alternative
        // beats it; reaching here with one still winning means no alternative existed.
        // Returning it would quote a number the carrier never published, so the run is
        // refused -- the same refusal the other three engines give, in the same words. The
        // refusal is deliberately here and not in the scorer: throwing while *comparing*
        // candidates would abort runs that have a perfectly shippable answer.
        $landed = $this->config->objective === 'lowest_landed_cost';
        $unpriceable = $landed ? LandedCostSolutionScorer::unpriceableContainer($best->containers, $this->config) : null;
        if ($unpriceable !== null) {
            [$containerId, $grams, $bound] = $unpriceable;
            throw new UnratedWeightException(
                "container '{$containerId}' bills at {$grams} g, above its rate table's "
                . "last bracket ({$bound} g); the shipment has no published price"
            );
        }
        // The sentinel is a search device, never an answer -- and that must hold for the
        // alternatives list too: a runner-up the tariff cannot price would quote the same
        // unpublished number the winner was just guarded against. Filter the ranked
        // runner-ups first, then take the top-k slice (review).
        $alternatives = array_slice(
            array_values(array_filter(
                array_slice($selected, 1),
                function (PackingResult $result) use ($landed): bool {
                    return !$landed
                        || LandedCostSolutionScorer::unpriceableContainer($result->containers, $this->config) === null;
                },
            )),
            0,
            max(0, $this->config->topK - 1),
        );
        return new PackingResult(
            $best->status,
            $best->containers,
            $best->unpacked,
            $best->algorithm,
            $best->score,
            $best->warnings,
            $alternatives,
            $best->feasibility,
            $best->termination,
            $best->optimality,
            $best->objective,
            $best->currency,
        );
    }
}
