<?php
declare(strict_types=1);
namespace Packvium\Algorithm;
use Packvium\Config\PackingConfig;
use Packvium\Domain\{Container,LatticeSummary,Placement,Point,ShapeType};
use Packvium\Support\ExactInteger;
/**
 * Regular lattice for a single item type.
 *
 * The lattice cannot express per-item physical rules, so every rule a regular stack could
 * break is folded into the layer count and capacity before any placement is made.
 * Anything the lattice cannot honour falls back to the general solver.
 */
final class GridSolver implements SingleContainerSolver
{
    public function name():string{return 'grid';}
    public function orderInsensitive():bool{return true;}

    /**
     * Everything about an item that determines its behaviour in a regular lattice,
     * keyed by achievable physical footprint rather than declared id:
     * two declared types that are 90-degree rotations of each other, with full
     * rotation freedom, are the same physical item for lattice purposes -- a real
     * catalog pattern (the same carton listed under two SKUs).
     */
    private static function latticeProfile(\Packvium\Domain\Item $item):string
    {
        $footprints=[];
        foreach($item->dimensions->uniqueRotations($item->allowedRotations) as [, $physical])
            $footprints[]="{$physical->length->ticks}x{$physical->width->ticks}x{$physical->height->ticks}";
        sort($footprints);
        $tags=$item->tags;sort($tags,SORT_STRING);
        $incompatibleTags=$item->incompatibleTags;sort($incompatibleTags,SORT_STRING);
        $eligibleContainerTags=$item->eligibleContainerTags;sort($eligibleContainerTags,SORT_STRING);
        $acceptsStackingGroups=$item->acceptsStackingGroups;sort($acceptsStackingGroups,SORT_STRING);
        return json_encode([
            $footprints,$item->weight->ticks,$item->stackable,$item->mustBeOnFloor,
            ($nullsafeVariable1 = $item->maxTopLoad) ? $nullsafeVariable1->ticks : null,$tags,$incompatibleTags,$eligibleContainerTags,
            $item->groundContactRule,
            // Nesting overlap is valid only within one declared item type. Preserve
            // non-nesting catalog aliases, but never borrow a prototype's overlap
            // allowance for another SKU.
            $item->nestingHeight===null?null:$item->id,
            ($nullsafeVariable2 = $item->nestingHeight) ? $nullsafeVariable2->ticks : null,$item->group,
            // Two items are only interchangeable in one lattice if they agree about how
            // tall a column may be and when they come off the truck. Fusing a limit of 1
            // with an unlimited item, or stop 0 with stop 1, produces a tiling neither
            // one allows.
            $item->maxStackedItems,$item->stopIndex,
            // A lattice joins same-type items only, so two types may share one exactly when
            // they share the stacking rule as well.
            $item->stackingGroup,$acceptsStackingGroups,
            // packOne refuses a prototype that is not a rigid box, so the shape must be in the
            // key too: otherwise a compressible type of the same size and weight joins a rigid
            // prototype's lattice and is stacked with no crush check at all.
            $item->shapeType,
        ]);
    }

    /** @param list<\Packvium\Domain\ItemInstance> $items */
    public function supports(array $items):bool
    {
        if($items===[])return false;
        $prototype=$items[0]->item;
        $profile=self::latticeProfile($prototype);
        $previous=$prototype;
        foreach($items as $instance){
            $item=$instance->item;
            // Quantities share an immutable Item. Compare each distinct run with
            // one prototype, stopping as soon as a different profile is found.
            if($item!==$prototype&&$item!==$previous&&self::latticeProfile($item)!==$profile)return false;
            $previous=$item;
        }
        return true;
    }

    public function packOne(Container $container,int $sequence,array $items,PackingConfig $config,SearchStats $stats,Deadline $deadline):SingleContainerSolution
    {
        $prototype=$items===[]?null:$items[0]->item;
        if($container->obstacles!==[]||$container->preloaded!==[]||$prototype===null||!$this->supports($items)||array_intersect($prototype->tags,$prototype->incompatibleTags))
            // A mixed-type list would otherwise place every item using the first
            // item's dimensions -- silently wrong geometry, not merely suboptimal.
            return (new ExtremePointSolver())->packOne($container,$sequence,$items,$config,$stats,$deadline);
        if($prototype->eligibleContainerTags!==[]&&array_intersect($prototype->eligibleContainerTags,$container->tags)===[])
            return (new ExtremePointSolver())->packOne($container,$sequence,$items,$config,$stats,$deadline);
        if($container->voidFillReserveRatio>0)
            return (new ExtremePointSolver())->packOne($container,$sequence,$items,$config,$stats,$deadline);
        if($container->isFlatBag())
            // The lattice counts cells against the rigid frame alone; a bag's girth rule
            // couples the axes, which the per-candidate check applies exactly.
            return (new ExtremePointSolver())->packOne($container,$sequence,$items,$config,$stats,$deadline);
        if($container->deck!==null)
            // The lattice rests every floor cell on the whole floor; a pallet's frame bears
            // weight only on its deck, which the per-candidate support check reads.
            return (new ExtremePointSolver())->packOne($container,$sequence,$items,$config,$stats,$deadline);
        if($container->maxStackDensity!==null)
            // The single-layer heuristic below only ever reasons about one item
            // resting on one other, never the cumulative load a tall column presses
            // through its own footprint -- defer to the general solver, which checks
            // the whole stack per candidate via stackDensityExceeded.
            return (new ExtremePointSolver())->packOne($container,$sequence,$items,$config,$stats,$deadline);
        if($container->axles!==null)
            // Lattice capacity does not carry the changing longitudinal moment.
            // Delegate to the candidate engine, which enforces exact gross reactions
            // before accepting every placement.
            return (new ExtremePointSolver())->packOne($container,$sequence,$items,$config,$stats,$deadline);
        if($prototype->shapeType!==ShapeType::RIGID_CUBOID)
            // The lattice is closed-form over boxes: it counts cells from envelope extents and
            // caps a column from `max_top_load` arithmetic alone. Neither step can see a hull
            // -- it would tile bounding boxes and call the result exact -- and neither can see
            // pressure, so a compressible column would be sized without ever asking whether
            // its bottom item survives. The general solver checks both per candidate.
            return (new ExtremePointSolver())->packOne($container,$sequence,$items,$config,$stats,$deadline);
        $state=new ContainerState($container,$sequence);
        // Every non-floor lattice cell has one full-area direct supporter, including
        // an exact nesting predecessor. That satisfies ratio=1, covered and single;
        // multiple is satisfiable only on the floor, so cap instead of delegating.
        // Every lattice edge joins two items of this type, so the stacking-group rule holds
        // for the whole lattice exactly when the type carries itself.
        $singleLayer=$prototype->mustBeOnFloor||!$prototype->carriesItself()||$prototype->groundContactRule==='multiple';
        // How much less than the full height each layer above the first consumes:
        // zero (the ordinary lattice) unless the item declares it sinks into an
        // identical one beneath it. Reduces to the original nz/z formulas
        // exactly when nestingHeight is unset.
        $nestingTicks=(($nullsafeVariable3 = $prototype->nestingHeight) ? $nullsafeVariable3->ticks : null)??0;
        $best=null;
        foreach($prototype->dimensions->uniqueRotations($prototype->allowedRotations) as [$rotation,$physical]){
            $envelope=$config->clearance->ticks?$physical->expand($config->clearance):$physical;
            $nx=intdiv($container->innerDimensions->length->ticks,$envelope->length->ticks);
            $ny=intdiv($container->innerDimensions->width->ticks,$envelope->width->ticks);
            // Turned on its side an item can be no taller than its nesting height, and then nothing
            // can sink into it: that orientation stacks as a plain column.
            $sink=$nestingTicks<$envelope->height->ticks?$nestingTicks:0;
            $layerStep=$envelope->height->ticks-$sink;
            $innerHeight=$container->innerDimensions->height->ticks;
            $nz=self::columnLayers($innerHeight,$envelope->height->ticks,$sink);
            if($singleLayer)$nz=min($nz,1);
            // Every item in a uniform column has the same weight. Its bottom item
            // therefore bears `(nz - 1) * weight`, so the exact greatest safe layer
            // count is floor(maxTopLoad / weight) + 1. The weight-zero case carries no
            // load at any height and deliberately leaves the geometric capacity alone.
            if($prototype->maxTopLoad!==null&&$prototype->weight->ticks>0){
                $layersAbove=intdiv($prototype->maxTopLoad->ticks,$prototype->weight->ticks);
                // Compare before adding one: when both public values approach
                // PHP_INT_MAX, an unneeded `PHP_INT_MAX + 1` would become a float.
                if($layersAbove<$nz-1)$nz=$layersAbove+1;
            }
            // A uniform column of $nz identical items leaves $nz-1 resting above its
            // bottom one, which is exactly the count maxStackedItems bounds. The lattice
            // can express this in its layer count, so it caps rather than falling back.
            if($prototype->maxStackedItems!==null)$nz=min($nz,$prototype->maxStackedItems+1);
            // Exact: tiny items in a vast container have more lattice slots than an int holds.
            $capacity=ExactInteger::mul(ExactInteger::mul($nx,$ny),$nz);
            if($container->maxItems!==null)$capacity=self::atMost($capacity,$container->maxItems);
            if($container->maxPayload!==null&&$prototype->weight->ticks>0)$capacity=self::atMost($capacity,intdiv($container->maxPayload->ticks,$prototype->weight->ticks));
            foreach(array_intersect($prototype->tags,array_keys($container->tagLimits)) as $tag)$capacity=self::atMost($capacity,$container->tagLimits[$tag]);
            $score=array_merge(ExactInteger::descendingKey($capacity),$envelope->volumeKey(),[$rotation]);
            if($best===null||$score<$best[0])$best=[$score,$rotation,$physical,$envelope,$nx,$ny,$layerStep,$capacity,$sink];
        }
        [,$rotation,$physical,$envelope,$nx,$ny,$layerStep,$capacity,$sink]=$best;
        $total=(int)self::atMost($capacity,count($items));
        // A group is all-or-nothing: a lattice that cannot hold every member holds none.
        if($prototype->group!==null&&$total<count($items))return new SingleContainerSolution($state, $items, false, false, true);
        $clearance=$config->clearance->ticks;
        $sameDeclaredType=count(array_unique(array_map(static function ($i) {
            return $i->item->id;
        },array_slice($items,0,$total))))===1;
        // The fast path counts the whole lattice in one step, so it is taken only when the
        // budget covers it; otherwise the per-item loop below places the same lattice one
        // counted item at a time and stops on the limit, never past it.
        if($total>0&&!$config->requirePlacementCoordinates&&$nestingTicks===0&&$sameDeclaredType&&$deadline->effortRoom($stats,$total,$total,1)){
            // Quantity-compression fast path: the lattice parameters above
            // already fully determine every coordinate in O(r); skip the O(n) loop
            // that would otherwise build one Placement per instance purely to fill
            // them in. nestingTicks===0 keeps this to the case usedVolume/
            // centreOfMass reduce to a plain per-item sum -- see LatticeSummary.
            // LatticeSummary::$itemType is a single string, so this path additionally
            // requires every instance to share one *declared* id (the fungibility rule widened
            // supports() to admit geometrically fungible but differently-declared
            // types too; those still take the per-item loop below, which tags each
            // Placement from its own ItemInstance).
            $summary=new LatticeSummary($prototype->id,$rotation,$physical,$envelope,$nx,$ny,$layerStep,$clearance,$total,$prototype->weight->ticks);
            $state->addLattice($summary,array_slice($items,0,$total));
            $stats->searchNodesExpanded++;
            $stats->candidatePointsConsidered+=$total;
            $stats->candidatesEvaluated+=$total;
            $stats->placementsAttempted+=$total;
            return new SingleContainerSolution($state, array_slice($items,$total), false, false, true);
        }
        $targetFootprint=[$physical->length->ticks,$physical->width->ticks,$physical->height->ticks];
        $placed=0;$perLayer=ExactInteger::mul($nx,$ny);
        for($index=0;$index<$total;$index++){
            if($deadline->expired())break;
            $stats->searchNodesExpanded++;
            $stats->candidatePointsConsidered++;
            $x=$index%$nx;$y=intdiv($index,$nx)%$ny;$z=(int)ExactInteger::floorDiv($index,$perLayer);
            $point=new Point($x*$envelope->length->ticks,$y*$envelope->width->ticks,self::columnLayerZ($z,$envelope->height->ticks,$sink));
            $position=new Point($point->x+$clearance,$point->y+$clearance,$point->z+$clearance);
            // A mixed-declared-type lattice group is only reached when every
            // item shares the same achievable footprint set, not necessarily the same
            // rotation labels reaching it -- the rotation stored on each Placement
            // must be looked up per item, never copied from $prototype.
            $ownRotation=$ownPhysical=null;
            foreach($items[$index]->item->dimensions->uniqueRotations($items[$index]->item->allowedRotations) as [$candidateRotation,$candidateDims]){
                if([$candidateDims->length->ticks,$candidateDims->width->ticks,$candidateDims->height->ticks]===$targetFootprint){
                    $ownRotation=$candidateRotation;$ownPhysical=$candidateDims;break;
                }
            }
            assert($ownRotation!==null,'supports() guarantees a matching rotation exists');
            $state->addDirect(new Placement($items[$index],$position,$ownRotation,$ownPhysical,$point,$envelope,1.0));
            $placed++;
            $stats->candidatesEvaluated++;
            $stats->placementsAttempted++;
        }
        if($prototype->group!==null&&$placed<count($items))return new SingleContainerSolution(new ContainerState($container,$sequence),$items,false,$deadline->expired(),true);
        return new SingleContainerSolution($state,array_slice($items,$placed),false,$placed<$total&&$deadline->expired(),true);
    }

    /** `min($capacity, $cap)`, exact while the capacity may exceed a native int.
     * @param int|string $capacity
     * @return int|string */
    private static function atMost($capacity,int $cap)
    {
        return ExactInteger::compare($capacity,$cap)>0?$cap:$capacity;
    }

    /**
     * The bottom of layer `$layer` in a column of identical envelopes `$height` tall that each
     * sink `$nesting` into the one beneath.
     *
     * Only a directly adjacent pair may overlap. Once `2 x nesting > height` a third
     * copy sunk into the second would reach into the first, so the column nests in pairs: the
     * second sinks into the first and the third rests on the pair. O(1).
     */
    private static function columnLayerZ(int $layer, int $height, int $nesting): int
    {
        if (2 * $nesting <= $height) { return $layer * ($height - $nesting); }
        return intdiv($layer, 2) * (2 * $height - $nesting) + ($layer % 2) * ($height - $nesting);
    }

    /** How many layers `columnLayerZ` fits under `$room`. O(1). */
    private static function columnLayers(int $room, int $height, int $nesting): int
    {
        if ($room < $height) { return 0; }
        if (2 * $nesting <= $height) { return intdiv($room - $height, $height - $nesting) + 1; }
        $pair = 2 * $height - $nesting;
        return 2 * intdiv($room, $pair) + ($room % $pair >= $height ? 1 : 0);
    }
}
