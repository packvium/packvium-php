<?php
declare(strict_types=1);
namespace Packvium\Algorithm\Internal;

use Packvium\Config\PackingConfig;
use Packvium\Domain\{Container,ItemInstance,Nesting,PackedContainer,UnpackedItem};
use Packvium\Support\{BigInt,StableSorter};
use Packvium\Objective\ObjectiveRegistry;
use Packvium\Algorithm\{Deadline,RawSolution,SearchStats,SingleContainerSolver,TimeLimitReached};

/**
 * The container-plan beam, loaded only when `containerPlanBeamWidth` is above 1. A part of `SolverOrchestrator` kept in its own file so PHP compiles it only when a
 * request needs it: without opcache every request compiles what it loads (1.9.0 release
 * frontier). `$call` reaches the orchestrator's own private methods.
 *
 * @internal
 */
final class ContainerPlanBeam
{
    /**
     * @param array{packed:list<PackedContainer>,remaining:list<ItemInstance>,inventory:array<string,?int>,sequences:array<string,int>,exhaustive:bool,dominant:bool} $initial
     * @return array{0:list<PackedContainer>,1:list<UnpackedItem>,2:bool,3:bool,4:bool}
     */
    public static function acrossContainerPlans(\Closure $call,SingleContainerSolver $solver,array $items,array $containers,PackingConfig $config,SearchStats $stats,Deadline $deadline,array $initial,bool $reached):array
    {
        // Numbered per container type, as the greedy path and every other engine number
        // them: a fixed placement names `<type>#<n>`, so the count must be the type's own.
        // A plan records only the containers it opened, and `$stock` and `$numbered` hold what every
        // plan starts from: with a copy of both maps in each plan, a catalogue of C types cost
        // O(C^2) memory a round, 600 MB for 5,284 boxes.
        $stock=$initial['inventory'];$numbered=$initial['sequences'];
        $initial=['packed'=>$initial['packed'],'remaining'=>$initial['remaining'],'opened'=>[],'exhaustive'=>$initial['exhaustive'],'dominant'=>$initial['dominant']];
        $beam=$reached?[]:[$initial];$incumbent=$initial;$nodes=0;$capacities=[];
        $incumbentScore=self::planScore($incumbent,$incumbent['remaining'],$config);
        $maximum=$config->maxContainers??array_sum(array_map(static function (Container $container) use ($items): int {
            return $container->quantity??count($items);
        },$containers));
        $ordered=StableSorter::sortBy($containers,static function (Container $container): array {
            return array_merge([$container->costMinor], $container->innerDimensions->volumeKey(), [StableSorter::textKey($container->id)]);
        });
        // A beam wider than its node budget used to stop after trying the first
        // container in static order, so the order chose it, not the objective. The budget is at
        // least one trial per container type for every plan the beam keeps.
        $nodeLimit=max($config->containerPlanNodeLimit,$config->containerPlanBeamWidth*count($containers));
        while($beam!==[]&&$nodes<$nodeLimit){
            $expansions=[];
            foreach($beam as $plan){
                if($plan['remaining']===[]||count($plan['packed'])>=$maximum){
                    $planScore=self::planScore($plan,$plan['remaining'],$config);
                    // One line with the branch above: PHP 8.4 records no line for a lone
                    // `continue`, so coverage read it as never run although line 40 always is.
                    if($planScore<$incumbentScore){$incumbent=$plan;$incumbentScore=$planScore;}continue;
                }
                foreach($ordered as $container){
                    if($nodes>=$nodeLimit)break;
                    if($deadline->expired()){$reached=true;break;}
                    $opened=$plan['opened'][$container->id]??0;
                    if($stock[$container->id]!==null&&$stock[$container->id]<=$opened)continue;
                    // Each rung is one single-container solve, so the node limit keeps bounding
                    // the work of a made-to-measure chain.
                    try{[$one,$trials]=$call('trial',$solver,$container,$numbered[$container->id]+$opened+1,$plan['remaining'],$config,$stats,$deadline);}catch(TimeLimitReached $exception){$nodes++;$reached=true;break;}
                    $nodes+=$trials;
                    $reached=$reached||$one->timeLimitReached;if($one->state->placementCount()===0)continue;
                    [$committed,$ids]=$call('commitState',$one->state);$child=$plan;$child['packed'][]=$committed;$child['remaining']=array_values(array_filter($plan['remaining'],static function (ItemInstance $item) use ($ids): bool {
                        return !isset($ids[$item->id()]);
                    }));$child['opened'][$container->id]=$opened+1;
                    $child['exhaustive']=$plan['exhaustive']&&$one->exhaustive;$child['dominant']=$plan['dominant']&&$one->dominantLattice;$expansions[]=$child;
                    $childScore=self::planScore($child,$child['remaining'],$config);
                    if($childScore<$incumbentScore){$incumbent=$child;$incumbentScore=$childScore;}
                    if($reached)break;
                }
                if($reached)break;
            }
            if($reached||$expansions===[])break;
            $dominant=[];
            foreach($expansions as $plan){
                // JSON keeps the id list injective: joined with '|', ids that contain '|' collided
                // and a plan was dropped as dominated by a different one (A13-03).
                // Only a limited type's count tells two plans apart: an unlimited one always has more.
                $spent=array_filter($plan['opened'],static function ($id) use ($stock): bool {
                    return $stock[$id]!==null;
                },ARRAY_FILTER_USE_KEY);
                ksort($spent,SORT_STRING);
                $signature=json_encode([array_map(static function (ItemInstance $item): string {
                    return $item->id();
                },$plan['remaining']),(object)$spent],JSON_THROW_ON_ERROR);
                $partialScore=self::planScore($plan,[],$config);
                $previous=$dominant[$signature]??null;
                if($previous===null||$partialScore<$previous[0])$dominant[$signature]=[$partialScore,$plan];
            }
            // planBound re-derives the additive volume/payload relaxation with BigInt
            // string math; one evaluation per plan instead of one per stable-usort
            // comparison leaves the ordering untouched.
            $survivors=array_map(static function (array $pair): array {
                return $pair[1];
            },array_values($dominant));
            $beam=count($survivors)>1
                ?array_slice(StableSorter::sortBy($survivors,static function(array $plan) use($containers,$stock,$config,&$capacities):array{
                    $available=self::availableCapacity($plan['opened'],$containers,$stock,$capacities);
                    return self::planBound($plan,$available,$config);
                }),0,$config->containerPlanBeamWidth)
                :$survivors;
        }
        $unpacked=[];$opened=$call('openedByType',$incumbent['packed']);foreach($incumbent['remaining'] as $item){[$reason,$details]=$call('unpackedReason',$item,$containers,$config,$reached);if($reason==='no_feasible_placement'&&$call('supportIsTheBlocker',$item,$incumbent['packed'],$config))$reason='insufficient_support';if($reason==='no_feasible_placement')$reason=$call('limitReason',$item,$containers,$opened,$config)??$reason;$unpacked[]=new UnpackedItem($item,$reason,$details);}
        $proven=$incumbent['exhaustive']&&!$reached&&$unpacked===[]&&count($incumbent['packed'])===1;
        return [$incumbent['packed'],$unpacked,$proven,$reached,$incumbent['dominant']];
    }
    public static function planScore(array $plan,array $remaining,PackingConfig $config):array
    {
        $unpacked=array_map(static function (ItemInstance $item): UnpackedItem {
            return new UnpackedItem($item,'search_exhausted');
        },$remaining);
        $raw=new RawSolution('container_plan',$plan['packed'],$unpacked,new SearchStats());
        return ObjectiveRegistry::resolve($config->objective,$config)->score($raw)->components;
    }

    /**
     * The largest volume and payload among the types a plan can still open, or `null` where it
     * can open none; `$payload` is `null` where one of them has no limit. A function of the types
     * used up alone, so `$known` keeps one answer for each such set: O(C) for each, not a plan.
     *
     * @param array<array-key,int> $opened
     * @param list<Container> $containers
     * @param array<array-key,?int> $stock
     * @param array<string,?array{volume:string,payload:?int}> $known
     * @return ?array{volume:string,payload:?int}
     */
    private static function availableCapacity(array $opened,array $containers,array $stock,array &$known):?array
    {
        $gone=array_filter($opened,static function (int $count, $id) use ($stock): bool {
            return $stock[$id]!==null&&$stock[$id]<=$count;
        },ARRAY_FILTER_USE_BOTH);
        ksort($gone,SORT_STRING);$key=json_encode(array_map('strval',array_keys($gone)),JSON_THROW_ON_ERROR);
        if(array_key_exists($key,$known))return $known[$key];
        $volume=null;$payload=0;
        foreach($containers as $container){
            if(isset($gone[$container->id])||$stock[$container->id]===0)continue;
            $own=$container->innerDimensions->volumeString();
            if($volume===null||BigInt::compare($own,$volume)>0)$volume=$own;
            $payload=$payload===null||$container->maxPayload===null?null:max($payload,$container->maxPayload->ticks);
        }
        return $known[$key]=$volume===null?null:['volume'=>$volume,'payload'=>$payload];
    }

    /** @param ?array{volume:string,payload:?int} $available */
    private static function planBound(array $plan,?array $available,PackingConfig $config):array
    {
        $score=self::planScore($plan,[],$config);$index=$config->objective==='default'?1:2;
        $score[$index]+=self::additionalContainerLowerBound($plan['remaining'],$available);
        // Python breaks ties on the tuple of remaining ids, then the tuple of packed container
        // ids. Each tuple is one text key joined by NUL, a byte below every id character, so
        // byte order is the tuples' element-wise code-point order (A13-03).
        $score[]=StableSorter::textKey(implode("\0",array_map(static function (ItemInstance $item): string {
            return $item->id();
        },$plan['remaining'])));
        $score[]=StableSorter::textKey(implode("\0",array_map(static function (PackedContainer $container): string {
            return $container->id();
        },$plan['packed'])));
        return $score;
    }

    /**
     * @param list<ItemInstance> $remaining
     * @param ?array{volume:string,payload:?int} $available
     */
    private static function additionalContainerLowerBound(array $remaining,?array $available):int
    {
        if($remaining===[]||$available===null)return 0;
        $lower=0;$capacity=$available['volume'];
        if($capacity!=='0'&&!array_filter($remaining,static function (ItemInstance $item): bool {
            return $item->item->nestingHeight!==null;
        })){
            $required='0';foreach($remaining as $item)$required=BigInt::add($required,Nesting::itemOccupiedVolume($item));
            $lower=(int)BigInt::divide(BigInt::add($required,BigInt::subtract($capacity,'1')),$capacity);
        }
        $capacity=$available['payload'];
        if($capacity!==null&&$capacity>0){$required=array_sum(array_map(static function (ItemInstance $item): int {
            return $item->weight()->ticks;
        },$remaining));$lower=max($lower,intdiv($required+$capacity-1,$capacity));}
        return $lower;
    }
}
