<?php
declare(strict_types=1);
namespace Packvium\Algorithm;
use Packvium\Config\PackingConfig;
use Packvium\Constraint\{AxleLoad,ConstraintContext,LoadCalculator,PlacementConstraint,SupportConstraint};
use Packvium\Constraint\Internal\ConstraintActivity;
use Packvium\Support\{BigInt,ExactInteger,StableSorter};
use Packvium\Domain\{HullShape,ItemInstance,Nesting,Placement,Point,ShapeType};
use Packvium\Extension\CandidateScorer;
final class CandidateFinder
{
    /**
     * Feasible placements of $item, best first.
     *
     * @param list<PlacementConstraint> $constraints
     * @param list<Point>|null $points Restrict the scan to these origins; null scans the state's own points.
     * @return list<Candidate>
     */
    public static function find(ContainerState $state,ItemInstance $item,PackingConfig $config,array $constraints,SearchStats $stats,Deadline $deadline,CandidateScorer $scorer,?int $max=null,?array $points=null):array
    {
        $prepared=self::prepare($state,$item,$config,$constraints,$scorer);
        if($prepared===null)return [];
        $forms=$prepared[3];
        $limitX=$prepared[19];
        $container=$state->container;
        if($points===null){
            if($item->item->nestingHeight===null)$scan=array_slice($state->orderedPoints,0,$config->maxCandidatePoints);
            else{
                $merged=[];
                foreach(array_merge($state->orderedPoints, self::nestingPoints($state,$item)) as $candidatePoint)
                    $merged["{$candidatePoint->x}:{$candidatePoint->y}:{$candidatePoint->z}"]=$candidatePoint;
                $scan=array_values($merged);
                usort($scan,static function (Point $a, Point $b): int {
                    return [$a->z,$a->y,$a->x]<=>[$b->z,$b->y,$b->x];
                });
                $scan=array_slice($scan,0,$config->maxCandidatePoints);
            }
            if($container->axles!==null)$scan=self::appendUnseen($scan,self::axleBalancedPoints($state,$item,$forms,$limitX));
        }else{
            $scan=$points;
            if(count($scan)>1)usort($scan,static function (Point $a, Point $b): int {
                return [$a->z,$a->y,$a->x]<=>[$b->z,$b->y,$b->x];
            });
        }
        $fixedVerdicts=[];
        return self::scanPoints($prepared,$scan,$max,$stats,$deadline,$fixedVerdicts);
    }

    /**
     * Evaluate `$spaces` in order, preparing item-invariant forms and constraints once.
     *
     * @param list<Space> $spaces
     * @param list<PlacementConstraint> $constraints
     */
    public static function chooseInSpaces(ContainerState $state,array $spaces,ItemInstance $item,PackingConfig $config,array $constraints,SearchStats $stats,Deadline $deadline,CandidateScorer $scorer):?Candidate
    {
        if($spaces===[])return null;
        $prepared=self::prepare($state,$item,$config,$constraints,$scorer);
        if($prepared===null){
            foreach($spaces as $_)$deadline->check();
            return null;
        }
        $fixedVerdicts=[];
        foreach($spaces as $space){
            $deadline->check();
            foreach(self::scanPoints($prepared,[$space->origin],null,$stats,$deadline,$fixedVerdicts) as $candidate)
                if($candidate->envelopeDimensions->fitsInside($space->dimensions))return $candidate;
        }
        return null;
    }

    /** @param list<PlacementConstraint> $constraints */
    private static function prepare(ContainerState $state,ItemInstance $item,PackingConfig $config,array $constraints,CandidateScorer $scorer):?array
    {
        $container=$state->container;
        if($container->maxItems!==null&&count($state->placements)>=$container->maxItems)return null;
        if($container->maxPayload!==null&&$state->payloadTicks+$item->weight()->ticks>$container->maxPayload->ticks)return null;
        $compressionSensitive=$state->compressionSensitive
            ||$item->item->shapeType===ShapeType::COMPRESSIBLE;
        $reserveNeedsCandidate=$item->item->nestingHeight!==null
            ||$item->item->shapeType===ShapeType::CONVEX_HULL
            ||$compressionSensitive;
        if($container->voidFillReserveRatio>0&&!$reserveNeedsCandidate){
            $projected=BigInt::add($state->usedVolume,$item->dimensions()->volumeString());
            if(BigInt::compare($projected,$state->usableVolume())>0)return null;
        }
        $inner=$container->innerDimensions;
        $limitX=$inner->length->ticks;$limitY=$inner->width->ticks;$limitZ=$inner->height->ticks;
        // A bag also needs both loops of film round the running extents grown by the
        // candidate: lying flat 2(a + c) <= 2L + K and b + c <= W + G, standing
        // 2(b + c) <= 2L + K and a + b <= W + G (1.10 side gussets, bottom
        // gussets; `Girth`). O(1), and the extents only grow, so no verdict flips. Both limits
        // are summed once per call.
        $girth=$container->girth();
        $bag=$girth!==null;
        $bagX=$state->maxX;$bagY=$state->maxY;$bagZ=$state->maxZ;
        $along=$bag?$girth->alongLimit:0;$across=$bag?$girth->acrossLimit:0;
        $standing=$bag&&$container->uprightFrame;
        $clearance=$config->clearance->ticks;
        // Envelope and extents depend only on the rotation, so they are built once
        // instead of once per (point, rotation) pair.
        $forms=[];
        // A hull is not the same solid under two rotations that happen to give the same box,
        // so `uniqueRotations` -- which keys on the box -- would silently drop orientations
        // that differ. Cuboids keep the deduplication they have always had.
        $isHull=$item->item->shapeType===ShapeType::CONVEX_HULL;
        $exactHull=Placement::hullCollisionIsExact($item->item,$clearance===0);
        $rotationForms=[];
        if($isHull)foreach($item->item->allowedRotations as $rotation)$rotationForms[]=[$rotation,$item->dimensions()->rotated($rotation)];
        else $rotationForms=$item->dimensions()->uniqueRotations($item->item->allowedRotations);
        foreach($rotationForms as [$rotation,$physical]){
            $envelope=$clearance?$physical->expand($config->clearance):$physical;
            $shape=$exactHull?HullShape::shapeFor($item->item->hullVertices,$rotation):null;
            $forms[]=[$rotation,$physical,$envelope,$envelope->length->ticks,$envelope->width->ticks,$envelope->height->ticks,$shape];
        }
        $placed=$state->placements;
        $stackSensitive=$state->stackSensitive||$item->item->isStackSensitive()||$container->maxStackDensity!==null;
        $routeSensitive=$state->routeSensitive||$item->item->stopIndex!==null;
        $bounds=$state->bounds;
        $hullShapes=$state->hullShapes;
        $index=$state->index;
        $nesting=$item->item->nestingHeight!==null;
        $reserveCheck=$container->voidFillReserveRatio>0&&$reserveNeedsCandidate;
        $usable=$reserveCheck?$state->usableVolume():'0';
        // Everything that decides whether a rule can fire is fixed for this call, so the
        // chain is pruned once here rather than answered "allow" once per position. The
        // support rule stays in regardless: `supportChecks` counts every time the chain
        // reaches it.
        $active=[];
        $inertChain=true;
        foreach($constraints as $constraint){
            if(ConstraintActivity::isInert($constraint,$container,$item,$stackSensitive,$routeSensitive))continue;
            $isSupport=$constraint instanceof SupportConstraint;
            if(!$isSupport||$constraint->canReject($item))$inertChain=false;
            $active[]=[$constraint,$isSupport,ConstraintActivity::isPositionIndependent($constraint)];
        }
        $inertSupportChecks=count($active);
        $defaultScorer=get_class($scorer)===\Packvium\Extension\DefaultCandidateScorer::class;
        return [
            $state,$container,$item,$forms,$placed,$stackSensitive,$routeSensitive,
            $bounds,$hullShapes,$index,$nesting,$reserveCheck,$usable,$compressionSensitive,
            $active,$inertChain,$inertSupportChecks,$defaultScorer,$scorer,
            $limitX,$limitY,$limitZ,$bag,$bagX,$bagY,$bagZ,$along,$across,$standing,$clearance,
        ];
    }

    /**
     * @param list<Point> $scan
     * @param array<int,bool> $fixedVerdicts
     * @return list<Candidate>
     */
    private static function scanPoints(array $prepared,array $scan,?int $max,SearchStats $stats,Deadline $deadline,array &$fixedVerdicts):array
    {
        [
            $state,$container,$item,$forms,$placed,$stackSensitive,$routeSensitive,
            $bounds,$hullShapes,$index,$nesting,$reserveCheck,$usable,$compressionSensitive,
            $active,$inertChain,$inertSupportChecks,$defaultScorer,$scorer,
            $limitX,$limitY,$limitZ,$bag,$bagX,$bagY,$bagZ,$along,$across,$standing,$clearance,
        ]=$prepared;
        $out=[];$best=null;
        $retained=$max!==null&&$max>1?new \SplPriorityQueue():null;
        $placementOffset=count($bounds)-count($placed);
        // The point's check alone let a point's rotations run a counter past its limit, so
        // each counted step is compared with its ceiling first; reaching one stops the scan
        // through the same check, which records the stop.
        [$attemptCeiling,$candidateCeiling]=$deadline->placementCeilings($stats);
        foreach($scan as $point){
            $deadline->check();
            $stats->candidatePointsConsidered++;
            $x1=$point->x;$y1=$point->y;$z1=$point->z;
            foreach($forms as [$rotation,$physical,$envelope,$dx,$dy,$dz,$shape]){
                if($stats->placementsAttempted>=$attemptCeiling)$deadline->check();
                $stats->placementsAttempted++;
                $x2=$x1+$dx;$y2=$y1+$dy;$z2=$z1+$dz;
                if($x2>$limitX||$y2>$limitY||$z2>$limitZ)continue;
                if($bag){
                    // Ternaries rather than max() or a Girth call: the call made this test dearer
                    // (44 ns against 74 ns for max()).
                    $grownZ=$z2>$bagZ?$z2:$bagZ;
                    if($standing){
                        $grownY=$y2>$bagY?$y2:$bagY;
                        if(2*($grownY+$grownZ)>$along||($x2>$bagX?$x2:$bagX)+$grownY>$across)continue;
                    }elseif(2*(($x2>$bagX?$x2:$bagX)+$grownZ)>$along||($y2>$bagY?$y2:$bagY)+$grownZ>$across)continue;
                }
                $tentative=null;
                if($nesting){
                    $position=new Point($x1+$clearance,$y1+$clearance,$z1+$clearance);
                    $tentative=new Placement($item,$position,$rotation,$physical,$point,$envelope);
                }
                $blocked=false;
                foreach($index->query($x1,$y1,$z1,$x2,$y2,$z2) as $candidateIndex){
                    [$bx1,$by1,$bz1,$bx2,$by2,$bz2]=$bounds[$candidateIndex];
                    $stats->collisionChecks++;
                    if($x1<$bx2&&$bx1<$x2&&$y1<$by2&&$by1<$y2&&$z1<$bz2&&$bz1<$z2){
                        $placementIndex=$candidateIndex-$placementOffset;
                        if($tentative!==null&&$placementIndex>=0&&Nesting::isValidNesting($placed[$placementIndex],$tentative))continue;
                        $blocker=$hullShapes[$candidateIndex];
                        // The axis-aligned test is the broad phase and stays mandatory. Only
                        // when a hull is one of the two solids does the exact test get to
                        // overrule it, so a request of ordinary boxes never reaches here.
                        if(($shape!==null||$blocker!==null)&&!HullShape::collide(
                            $shape??HullShape::box($dx,$dy,$dz),[$x1,$y1,$z1],
                            $blocker??HullShape::box($bx2-$bx1,$by2-$by1,$bz2-$bz1),[$bx1,$by1,$bz1],
                        ))continue;
                        $blocked=true;break;
                    }
                }
                if($blocked)continue;
                if($inertChain){
                    $stats->supportChecks+=$inertSupportChecks;
                }else{
                    $ctx=null;
                    foreach($active as $link=>[$constraint,$countsSupport,$positionIndependent]){
                        if($countsSupport)$stats->supportChecks++;
                        $allowed=$positionIndependent
                            ?($fixedVerdicts[$link] = $fixedVerdicts[$link] ?? $constraint->evaluate($ctx = $ctx ?? new ConstraintContext($container,$placed,$item,$point,$rotation,$physical,$envelope,$stackSensitive,$routeSensitive))->allowed)
                            :$constraint->evaluate($ctx = $ctx ?? new ConstraintContext($container,$placed,$item,$point,$rotation,$physical,$envelope,$stackSensitive,$routeSensitive))->allowed;
                        if(!$allowed){$blocked=true;break;}
                    }
                    if($blocked)continue;
                }
                if(!$reserveCheck){
                    if($stats->candidatesEvaluated>=$candidateCeiling)$deadline->check();
                    $stats->candidatesEvaluated++;
                    if($defaultScorer){
                        if($max===1&&$best!==null&&$z1>$best->score[0])continue;
                        if($retained!==null&&$retained->count()===$max&&$z1>$retained->top()->score[0])continue;
                        $score=[$z1,$z2>$bagZ?$z2:$bagZ,self::roomLeftKey($limitX-$x2,$limitY-$y2,$limitZ-$z2),$y1,$x1];
                    }else{
                        $score=$scorer->score($state,$point,$envelope);
                    }
                    $position=($nullsafeVariable1 = $tentative) ? $nullsafeVariable1->position : null;
                }else{
                    $score=$defaultScorer
                        ?[$z1,$z2>$bagZ?$z2:$bagZ,self::roomLeftKey($limitX-$x2,$limitY-$y2,$limitZ-$z2),$y1,$x1]
                        :$scorer->score($state,$point,$envelope);
                    $position=(($nullsafeVariable2 = $tentative) ? $nullsafeVariable2->position : null)??new Point($x1+$clearance,$y1+$clearance,$z1+$clearance);
                    $reservePlacement=$tentative??new Placement(
                        $item,$position,$rotation,$physical,$point,$envelope,
                    );
                    if($compressionSensitive){
                        // A zero-load candidate is at its largest, and adding load can only
                        // shrink existing compressible supports. If that upper bound fits,
                        // the exact support-graph refresh cannot reject it; only a candidate
                        // close to the reserve boundary pays the non-local calculation.
                        $upperBound=BigInt::add($state->usedVolume,Nesting::occupiedVolume($reservePlacement));
                        $projected=BigInt::compare($upperBound,$usable)<=0
                            ?$upperBound
                            :Nesting::usedVolume(TopLoadAssigner::assign(array_merge(is_array($placed) ? $placed : iterator_to_array(is_array($placed) ? new \ArrayIterator($placed) : $placed), [$reservePlacement])));
                    }else{
                        $projected=BigInt::add($state->usedVolume,Nesting::usedVolumeDelta($placed,$reservePlacement));
                    }
                    if(BigInt::compare($projected,$usable)>0)continue;
                    if($stats->candidatesEvaluated>=$candidateCeiling)$deadline->check();
                    $stats->candidatesEvaluated++;
                }
                // Selection follows every predicate and scorer call so extensions and
                // effort counters observe exactly the same enumeration as a full sort.
                if($max===1&&$best!==null&&$score>=$best->score)continue;
                if($retained!==null&&$retained->count()===$max&&$score>=$retained->top()->score)continue;
                $position = $position ?? new Point($x1+$clearance,$y1+$clearance,$z1+$clearance);
                $candidate=new Candidate($point,$position,$rotation,$physical,$envelope,$score);
                if($max===1)$best=$candidate;
                elseif($retained!==null){
                    // The largest score, then latest ordinal, is evicted first. The
                    // ordinal also makes extraction stable when scores compare equal.
                    if($retained->count()===$max)$retained->extract();
                    $retained->insert($candidate,[$score,$stats->candidatesEvaluated]);
                }
                else $out[]=$candidate;
            }
        }
        if($max===1)return $best===null?[]:[$best];
        if($retained!==null){
            while(!$retained->isEmpty())$out[]=$retained->extract();
            return array_reverse($out);
        }
        $out=StableSorter::sortBy($out,static function (Candidate $candidate): array {
            return $candidate->score;
        });
        return $max===null?$out:array_slice($out,0,$max);
    }

    /**
     * `rx * ry + rz`, the score's room-left term, as an order-preserving key: the native
     * value while it fits an int, its exact chunks past that. Any chunked key
     * outranks every int, as its value does.
     *
     * @return int|list<int>
     */
    public static function roomLeftKey(int $rx,int $ry,int $rz)
    {
        $area=$rx*$ry;
        if(is_int($area)){
            $residual=$area+$rz;
            if(is_int($residual))return $residual;
        }
        return ExactInteger::sortKey(ExactInteger::add(ExactInteger::mul($rx,$ry),$rz));
    }

    /** @return list<Point> */
    private static function nestingPoints(ContainerState $state,ItemInstance $item):array
    {
        $depth=$item->item->nestingHeight;
        if($depth===null)return [];
        $points=[];
        foreach($state->placements as $placement){
            if($placement->instance->item->id!==$item->item->id)continue;
            // Checked before the Point is built, which refuses a negative side: an item turned on
            // its side can be shorter than its nesting height.
            $z=$placement->envelopeBox()->z2()-$depth->ticks;
            if($z<0)continue;
            $point=new Point($placement->envelopeOrigin->x,$placement->envelopeOrigin->y,$z);
            $points["{$point->x}:{$point->y}:{$point->z}"]=$point;
        }
        $points=array_values($points);
        usort($points,static function (Point $a, Point $b): int {
            return [$a->z,$a->y,$a->x]<=>[$b->z,$b->y,$b->x];
        });
        return $points;
    }

    /**
     * `$points` then the `$extra` points not already offered, keeping their order (S20).
     *
     * A repeated point is the same candidate scanned twice: it can change nothing but the
     * counted effort. O(k + a) for k offered and a extra points.
     *
     * @param list<Point> $points
     * @param list<Point> $extra
     * @return list<Point>
     */
    private static function appendUnseen(array $points, array $extra): array
    {
        $fresh=[];
        foreach($extra as $point)$fresh["{$point->x}:{$point->y}:{$point->z}"]=true;
        foreach($points as $point)unset($fresh["{$point->x}:{$point->y}:{$point->z}"]);
        foreach($extra as $point){
            $key="{$point->x}:{$point->y}:{$point->z}";
            if(!isset($fresh[$key]))continue;
            unset($fresh[$key]);
            $points[]=$point;
        }
        return $points;
    }

    /**
     * Extra floor-level candidates that seat this item on an axle's own limit.
     *
     * Every other candidate point is flush against a wall or another placed box,
     * which is complete for plain volume packing but not once axle limits are in
     * play: the only feasible spot for an item can be floating in open floor
     * space, away from every wall and every other box, purely to keep that item's
     * own moment off one axle's limit (see `AxleLoad::axleBalancedOrigins`). Floor
     * level only (z=0), since that is the one place `SupportConstraint` grants
     * full support with no lateral contact.
     *
     * @param list<array{0:\Packvium\Domain\Rotation,1:\Packvium\Domain\Dimensions,2:\Packvium\Domain\Dimensions,3:int,4:int,5:int}> $forms
     * @return list<Point>
     */
    private static function axleBalancedPoints(ContainerState $state, ItemInstance $item, array $forms, int $limitX): array
    {
        $container=$state->container;
        $otherUnits=LoadCalculator::units($state->placements);
        $tareTicks=$container->tareWeight->ticks;
        $tareDoubledX=$container->innerDimensions->length->ticks;
        $floorYs=[];
        foreach($state->points as $point)if($point->z===0)$floorYs[$point->y]=true;
        $floorYs=$floorYs===[]?[0]:array_keys($floorYs);
        // Ascending, as Python and Rust scan them: insertion order moved which point a
        // counted stop landed on (S12).
        sort($floorYs);
        $points=[];
        foreach($forms as [, , , $dx, , , ]){
            foreach(AxleLoad::axleBalancedOrigins($container->axles,$otherUnits,$tareTicks,$tareDoubledX,$item->weight()->ticks,$dx) as $x1){
                if($x1<0||$x1>$limitX-$dx)continue;
                foreach($floorYs as $y)$points[]=new Point($x1,$y,0);
            }
        }
        return $points;
    }
}
