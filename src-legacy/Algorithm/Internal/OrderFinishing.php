<?php
declare(strict_types=1);
namespace Packvium\Algorithm\Internal;

use Packvium\Config\PackingConfig;
use Packvium\Domain\{Container,ItemInstance,Nesting,PackedContainer,UnpackedItem};
use Packvium\Extension\{CandidateScorer,ContainerSelector};
use Packvium\Objective\LandedCostSolutionScorer;
use Packvium\Support\{BigInt,StableSorter};
use Packvium\Algorithm\{Deadline,ExtremePointSolver,ItemOrdering,RawSolution,SearchStats,SingleContainerSolution,SingleContainerSolver,TimeLimitReached};

/**
 * Finishing an order the effort budget cut, loaded only under an effort budget. A part
 * of `SolverOrchestrator` kept in its own file so PHP compiles it only when a request needs it:
 * without opcache every request compiles what it loads (1.9.0 release frontier). `$call` reaches
 * the orchestrator's own private methods.
 *
 * @internal
 */
final class OrderFinishing
{
    /** Container types a round of finishing an order may try. */
    private const FINISHING_TYPES=8;

    /**
     * The results with the portfolio's best one finished, ranked by plan score and then by start
     * id. Only the best, so a start that packed everything is never replaced.
     *
     * @param list<RawSolution> $results at least one
     * @param list<Container> $containers
     * @return list<RawSolution>
     */
    public static function finishBest(\Closure $call,array $results,array $containers,array $constraints,?CandidateScorer $scorer,ContainerSelector $selector,PackingConfig $config,Deadline $deadline,int $fixed):array
    {
        $best=null;$bestScore=null;
        foreach($results as $index=>$raw){
            $score=self::score($call,$raw->containers,self::instancesOf($raw->unpacked),$config);
            if($bestScore!==null&&(($score<=>$bestScore)?:strcmp($raw->solverName,$results[$best]->solverName))>=0)continue;
            $best=$index;$bestScore=$score;
        }
        $results[$best]=self::finishedOrder($call,$results[$best],$containers,new ExtremePointSolver($constraints,$scorer),$selector,$config,$deadline,$fixed);
        return $results;
    }

    /**
     * `$raw` with its leftover units placed, when the effort budget cut it.
     *
     * A budget spent choosing among container types leaves units behind that a few more
     * placements would ship. This step does not choose: it tops up the container opened last,
     * unless that is one of the `$fixed`, then opens further ones, trying at most
     * `FINISHING_TYPES` types a round. It spends at most the start's budget once more. That work
     * is outside the reported counters, which stay within the caller's limits, and the
     * answer still says the budget stopped the search. A container its rate table cannot price is
     * never kept: it would turn a shippable answer into a refusal.
     *
     * @param list<Container> $containers
     */
    private static function finishedOrder(\Closure $call,RawSolution $raw,array $containers,SingleContainerSolver $solver,ContainerSelector $selector,PackingConfig $config,Deadline $deadline,int $fixed):RawSolution
    {
        if($raw->unpacked===[]||!$raw->effortLimitReached)return $raw;
        $stats=new SearchStats();
        $budget=$deadline->withEffort($config->effortBudget,$stats);
        $config=$call('startConfig','volume:greedy',$config);
        $packed=$raw->containers;
        $remaining=self::volumeOrder(self::instancesOf($raw->unpacked),$config);
        $filled=static function(Container $container,int $sequence,array $units)use($call,$solver,$config,$stats,$budget):?SingleContainerSolution{
            if($budget->expired())return null;
            try{[$one]=$call('trial',$solver,$container,$sequence,$units,$config,$stats,$budget);}
            catch(TimeLimitReached $exception){return null;}
            if($one->state->placementCount()===0)return null;
            [$closed]=$call('commitState',$one->state);
            return LandedCostSolutionScorer::unpriceableContainer([$closed],$config)===null?$one:null;
        };

        if(count($packed)>$fixed){
            $index=count($packed)-1;$last=$packed[$index];
            foreach($containers as $declared)if($declared->id===$last->container->id)break;
            $held=[];foreach($last->expandPlacements() as $placement)$held[]=$placement->instance;
            $units=self::volumeOrder(array_merge($held,$remaining),$config);
            $one=$filled($declared,$last->sequence,$units);
            if($one!==null&&$one->state->placementCount()>count($held)){
                [$packed[$index],$ids]=$call('commitState',$one->state);
                $remaining=self::without($units,$ids);
            }
        }

        $maximum=$config->maxContainers??count($packed)+count($remaining);
        while($remaining!==[]&&count($packed)<$maximum){
            $opened=$call('openedByType',$packed);
            $best=null;$bestScore=null;
            foreach(self::finishingTypes($call,$remaining,$containers,$opened,$config) as $container){
                $one=$filled($container,self::nextSequence($packed,$container),$remaining);
                if($one===null)continue;
                $score=$call('roundScore',$one,$remaining,$config,$selector,false);
                if($bestScore===null||$score<$bestScore){$bestScore=$score;$best=$one;}
                if($one->state->placementCount()===count($remaining))break;
            }
            if($best===null)break;
            [$closed,$ids]=$call('commitState',$best->state);
            $packed[]=$closed;
            $remaining=self::without($remaining,$ids);
        }

        if(self::score($call,$packed,$remaining,$config)>=self::score($call,$raw->containers,self::instancesOf($raw->unpacked),$config))return $raw;
        $stated=[];foreach($raw->unpacked as $unpacked)$stated[$unpacked->instance->id()]=$unpacked;
        $left=array_map(static function (ItemInstance $unit) use ($stated): UnpackedItem {
            return $stated[$unit->id()]??new UnpackedItem($unit,'effort_limit');
        },$remaining);
        return new RawSolution($raw->solverName,$packed,$left,$raw->stats,$raw->timeLimitReached,$raw->effortLimitReached,false);
    }

    /**
     * The container types worth a trial for these units: the cheapest that could hold them all by
     * size, volume and weight, then the roomiest that could. Where none could, the roomiest that
     * hold any unit. For u units, T types and d distinct items,
     * expected O(u + T log(T+1) + T*d) with bounded eligibility checks.
     *
     * @param list<ItemInstance> $units
     * @param list<Container> $containers
     * @param array<array-key,int> $opened
     * @return list<Container>
     */
    private static function finishingTypes(\Closure $call,array $units,array $containers,array $opened,PackingConfig $config):array
    {
        $distinct=[];$volume='0';$weight=0;
        foreach($units as $unit){
            $distinct[$unit->item->id]=$unit;
            $volume=BigInt::add($volume,Nesting::itemOccupiedVolume($unit));
            $weight+=$unit->weight()->ticks;
        }
        $holds=static function(Container $container,ItemInstance $unit)use($call,$config):bool{
            $tags=$unit->item->eligibleContainerTags;
            if($tags!==[]&&array_intersect($tags,$container->tags)===[])return false;
            foreach($unit->dimensions()->uniqueRotations($unit->item->allowedRotations) as [,$dimensions])
                if($call('fitsAlone',$container,$dimensions->expand($config->clearance)))return true;
            return false;
        };
        $couldHoldAll=static function(Container $container)use($holds,$distinct,$volume,$weight):bool{
            if(BigInt::compare($container->innerDimensions->volumeString(),$volume)<0)return false;
            if($container->maxPayload!==null&&$container->maxPayload->ticks<$weight)return false;
            foreach($distinct as $unit)if(!$holds($container,$unit))return false;
            return true;
        };

        $inStock=array_values(array_filter($containers,static function (Container $c) use ($opened): bool {
            return $c->quantity===null||($opened[$c->id]??0)<$c->quantity;
        }));
        $cheapest=StableSorter::sortBy($inStock,static function (Container $c): array {
            return array_merge([$c->costMinor], $c->innerDimensions->volumeKey(), [StableSorter::textKey($c->id)]);
        });
        $roomiest=StableSorter::sortBy($inStock,static function (Container $c): array {
            return array_merge($c->innerDimensions->descendingVolumeKey(), [$c->costMinor, StableSorter::textKey($c->id)]);
        });
        $chosen=[];
        foreach($cheapest as $container){
            if(!$couldHoldAll($container))continue;
            $chosen[]=$container;
            if(count($chosen)===self::FINISHING_TYPES-1)break;
        }
        if($chosen===[]){
            foreach($roomiest as $container){
                foreach($distinct as $unit){
                    if(!$holds($container,$unit))continue;
                    $chosen[]=$container;
                    break;
                }
                if(count($chosen)===self::FINISHING_TYPES)break;
            }
            return $chosen;
        }
        foreach($roomiest as $container){
            if(!$couldHoldAll($container))continue;
            if(!in_array($container,$chosen,true))$chosen[]=$container;
            break;
        }
        return $chosen;
    }

    /** @param list<ItemInstance> $units @return list<ItemInstance> */
    private static function volumeOrder(array $units,PackingConfig $config):array
    {
        return StableSorter::sortBy($units,static function (ItemInstance $i) use ($config): array {
            return ItemOrdering::volumeKey($i,$config);
        });
    }

    /** @param list<UnpackedItem> $unpacked @return list<ItemInstance> */
    private static function instancesOf(array $unpacked):array
    {
        return array_map(static function (UnpackedItem $item): ItemInstance {
            return $item->instance;
        },$unpacked);
    }

    /** @param list<ItemInstance> $units @param array<string,bool> $ids @return list<ItemInstance> */
    private static function without(array $units,array $ids):array
    {
        return array_values(array_filter($units,static function (ItemInstance $unit) use ($ids): bool {
            return !isset($ids[$unit->id()]);
        }));
    }

    /** @param list<PackedContainer> $packed */
    private static function nextSequence(array $packed,Container $container):int
    {
        $highest=0;
        foreach($packed as $one)if($one->container->id===$container->id)$highest=max($highest,$one->sequence);
        return $highest+1;
    }

    /** @param list<PackedContainer> $packed @param list<ItemInstance> $remaining @return list<int> */
    private static function score(\Closure $call,array $packed,array $remaining,PackingConfig $config):array
    {
        return $call('greedyScore',[$packed,$remaining],$config);
    }
}
