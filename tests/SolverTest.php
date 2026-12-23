<?php
declare(strict_types=1);

namespace Packvium\Tests;

use InvalidArgumentException;
use ReflectionMethod;
use Packvium\Algorithm\ContainerState;
use Packvium\Algorithm\BeamPacker;
use Packvium\Algorithm\CandidateFinder;
use Packvium\Algorithm\Deadline;
use Packvium\Algorithm\DeterministicRandom;
use Packvium\Algorithm\EffortBudget;
use Packvium\Algorithm\ExactSmallSolver;
use Packvium\Algorithm\ExtremePointSolver;
use Packvium\Algorithm\GridSolver;
use Packvium\Algorithm\HomogeneousBlockSolver;
use Packvium\Algorithm\GroupBatcher;
use Packvium\Algorithm\LayerSolver;
use Packvium\Algorithm\ObjectiveBounds;
use Packvium\Algorithm\PortfolioRun;
use Packvium\Algorithm\MaximalSpaceSolver;
use Packvium\Algorithm\RawSolution;
use Packvium\Algorithm\SearchStats;
use Packvium\Algorithm\SingleContainerSolution;
use Packvium\Algorithm\SolverOrchestrator;
use Packvium\Algorithm\Space;
use Packvium\Algorithm\SpaceSubtraction;
use Packvium\Algorithm\TimeLimitReached;
use Packvium\Algorithm\UnknownSolverException;
use Packvium\Config\PackingConfig;
use Packvium\Config\SolverProfile;
use Packvium\Constraint\ConstraintSet;
use Packvium\Constraint\LoadCalculator;
use Packvium\Domain\AxisAlignedBox;
use Packvium\Domain\Axle;
use Packvium\Domain\Container;
use Packvium\Domain\Dimensions;
use Packvium\Domain\Item;
use Packvium\Domain\ItemInstance;
use Packvium\Domain\Obstacle;
use Packvium\Domain\PackedContainer;
use Packvium\Domain\Placement;
use Packvium\Domain\Point;
use Packvium\Domain\Rotation;
use Packvium\Domain\ShapeType;
use Packvium\Extension\CandidateScorer;
use Packvium\Extension\DefaultCandidateScorer;
use Packvium\Support\BigInt;
use Packvium\Unit\Length;
use Packvium\Unit\Weight;

/**
 * The search machinery: time budgets, seeded randomness, free-space bookkeeping and
 * each of the single-container solvers.
 *
 * Every solver is exercised through the same two questions — does it place what it
 * claims, and is what it placed physically sound — because a solver that reports a
 * placement it never verified is the failure mode that matters.
 */
final class SolverTest extends TestCase
{
    public static function testInterleavedGroupsKeepFirstOccurrenceAndMemberOrder(): void
    {
        $first=self::instances('a',10,10,10,['quantity'=>2,'group'=>'00']);
        $second=self::instances('b',10,10,10,['quantity'=>2,'group'=>'0']);
        $third=self::instances('c',10,10,10,['quantity'=>2,'group'=>'1']);
        $loose=self::instances('loose',10,10,10,['quantity'=>2]);
        $ordered=[$second[1],$loose[0],$third[0],$first[1],$second[0],$first[0],$loose[1],$third[1]];
        self::assertSame([
            [$second[1],$second[0]],[$loose[0]],$third,[$first[1],$first[0]],[$loose[1]],
        ],GroupBatcher::batches($ordered));
    }

    public static function testLatticeProfileChecksSurviveInterleavedAliasesAndReuse(): void
    {
        $first=self::instances('same-id',6,12,20,['quantity'=>2]);
        $alias=self::instances('alias',12,6,20,['quantity'=>2]);
        $different=self::instances('same-id',7,12,20);
        $ordered=[$first[0],$alias[0],$first[1],$alias[1]];
        $solver=new GridSolver();
        self::assertTrue($solver->supports($ordered));
        self::assertFalse($solver->supports([...$ordered,...$different]));
        self::assertTrue($solver->supports($alias));
        self::assertFalse($solver->supports([]));
    }

    /** @param array<string,mixed> $options @return list<\Packvium\Domain\ItemInstance> */
    private static function instances(string $id, int $l, int $w, int $h, array $options = []): array
    {
        return Item::create($id, Dimensions::mm($l, $w, $h), ...$options)->instances();
    }

    private static function generous(): Deadline
    {
        return Deadline::ofMilliseconds(60_000);
    }

    /** Place `$item` at the state's best candidate point, mutating the state in place. */
    private static function extend(ContainerState $state, ItemInstance $item, ?PackingConfig $config = null): ContainerState
    {
        $config ??= PackingConfig::balanced();
        $constraints = ConstraintSet::defaults($config->minimumSupportRatio);
        [$candidate] = CandidateFinder::find($state, $item, $config, $constraints, new SearchStats(), self::generous(), new DefaultCandidateScorer(), 1);
        $state->add(new Placement($item, $candidate->position, $candidate->rotation, $candidate->dimensions,
            $candidate->point, $candidate->envelopeDimensions));
        return $state;
    }

    public static function testContainerStateCachesExactVolumeAndRuleSensitivityAcrossCopies(): void
    {
        $box=Container::create('c',Dimensions::mm(100,100,220));
        $instances=self::instances('crate',100,100,100,[
            'quantity'=>3,'nestingHeight'=>Length::mm(40),'maxStackedItems'=>3,'stopIndex'=>1,
        ]);
        $state=new ContainerState($box,1);
        foreach($instances as $index=>$instance){
            $point=new Point(0,0,Length::mm($index*60)->ticks);
            $dimensions=$instance->dimensions();
            $state->addDirect(new Placement($instance,$point,\Packvium\Domain\Rotation::LWH,$dimensions,$point,$dimensions));
        }
        self::assertSame(\Packvium\Domain\Nesting::usedVolume($state->placements),$state->usedVolume);
        self::assertTrue($state->stackSensitive);
        self::assertTrue($state->routeSensitive);
        $keys=array_map(static fn(Point $point):array=>[$point->z,$point->y,$point->x],$state->orderedPoints);
        $sorted=$keys;sort($sorted);
        self::assertSame($sorted,$keys);
        $copy=$state->copy();
        self::assertSame($state->usedVolume,$copy->usedVolume);
        self::assertTrue($copy->stackSensitive);
        self::assertTrue($copy->routeSensitive);
        self::assertEquals($state->orderedPoints,$copy->orderedPoints);
    }

    public static function testADeadlineCaughtInsideTheBeamIsPreservedInTheSolution(): void
    {
        $box=Container::create('c',Dimensions::mm(100,100,100));
        $items=self::instances('a',20,20,20,['quantity'=>2]);
        $config=PackingConfig::balanced();
        $solution=BeamPacker::pack(
            $box,1,$items,$config,\Packvium\Constraint\ConstraintSet::defaults(0.0),
            new SearchStats(),new Deadline(-1),new \Packvium\Extension\DefaultCandidateScorer(),
        );
        self::assertTrue($solution->timeLimitReached);
        self::assertSame(
            array_map(static fn($item)=>$item->id(),$items),
            array_map(static fn($item)=>$item->id(),$solution->unpacked),
        );
    }

    public static function testAnExpiredPortfolioPreservesAStructuralDimensionProof(): void
    {
        $oversized=self::instances('oversized',200,200,200);
        $searchable=self::instances('searchable',10,10,10);
        $container=Container::create('small',Dimensions::mm(100,100,100));
        $solution=(new SolverOrchestrator())->solve(
            [...$oversized,...$searchable],
            [$container],
            PackingConfig::fast(),
            new Deadline(-1),
        )[0];

        self::assertTrue($solution->timeLimitReached);
        $rejected=[];
        foreach($solution->unpacked as $item)$rejected[$item->instance->item->id]=$item;
        self::assertSame('no_compatible_container_dimensions',$rejected['oversized']->reason);
        self::assertSame('proven',$rejected['oversized']->proof->level);
        self::assertSame('time_limit',$rejected['searchable']->reason);
        self::assertSame('unknown_due_to_limit',$rejected['searchable']->proof->level);
    }

    public static function testAHighPriorityItemLeadsEveryBuiltInOrdering(): void
    {
        // Priority is a preference, not a guarantee: a container that can only hold one
        // of the two items should hold the high-priority one, even though it is far smaller.
        $small=self::instances('small',10,10,10,['priority'=>5]);
        $big=self::instances('big',100,100,100);
        $container=Container::create('box',Dimensions::mm(100,100,100),quantity:1);
        $config=new PackingConfig(profile:SolverProfile::Balanced,multiStartOrders:1,timeLimitMs:2_000);

        $solutions=(new SolverOrchestrator())->solve([...$big,...$small],[$container],$config,Deadline::ofMilliseconds(2_000));

        $packedIds=[];
        foreach($solutions as $solution)
            foreach($solution->containers as $packedContainer)
                foreach($packedContainer->placements as $placement)
                    $packedIds[$placement->instance->id()]=true;
        self::assertSame(['small#1'=>true],$packedIds);
    }

    public static function testALatticeSolverRunsOnceRatherThanOncePerOrdering(): void
    {
        // GridSolver already declares this; LayerSolver re-sorts by a total key ending
        // in item id, discarding whatever order it is handed, so it must declare it too.
        $items=[...self::instances('a',20,20,20,['quantity'=>3]),...self::instances('b',10,10,10,['quantity'=>3])];
        $container=Container::create('box',Dimensions::mm(100,100,100));
        $run=(new SolverOrchestrator())->solvePortfolio(
            $items,[$container],PackingConfig::balanced(),Deadline::ofMilliseconds(2_000),
        );
        $layerStarts=array_values(array_filter($run->starts,static fn($start)=>str_starts_with($start->id,'layer:')));
        self::assertCount(1,$layerStarts);
    }

    /** @return list<\Packvium\Domain\ItemInstance> */
    private static function threeTypeOrderScenario(): array
    {
        // Three item types, each diverse on a different axis (volume, base area,
        // weight, rotation freedom) so all four built-in named ordering strategies
        // produce a genuinely distinct order, plus enough instances (two of each)
        // that the remaining slots up to the default multiStartOrders=8 are filled
        // by seeded random shuffles distinct from those four and from each other.
        return [
            ...self::instances('tall_thin',10,50,2,['weight'=>300,'quantity'=>2,'allowedRotations'=>[\Packvium\Domain\Rotation::LWH]]),
            ...self::instances('cube',20,20,20,['weight'=>100,'quantity'=>2]),
            ...self::instances('heavy_flat',30,10,20,['weight'=>900,'quantity'=>2,'allowedRotations'=>[\Packvium\Domain\Rotation::LWH,\Packvium\Domain\Rotation::WLH,\Packvium\Domain\Rotation::LHW]]),
        ];
    }

    public static function testThePortfolioDropsFromSixteenStartsToNineAndAddsOneBlockStart(): void
    {
        // The acceptance criterion, made executable rather than only claimed in prose:
        // this scene naively runs 2 solvers (extreme_points, layer) x 8 orders = 16
        // starts; declaring LayerSolver order-insensitive collapses its eight down to
        // one, leaving 8 + 1 = 9. The block start `balanced` adds where the lattice can
        // express the request is the tenth, and the last.
        $items=self::threeTypeOrderScenario();
        $container=Container::create('box',Dimensions::mm(100,100,100));
        $config=PackingConfig::balanced();
        self::assertSame(8,$config->multiStartOrders);

        $run=(new SolverOrchestrator())->solvePortfolio($items,[$container],$config,self::generous());

        self::assertCount(10,$run->starts);
        $bySolver=['extreme_points'=>0,'layer'=>0,'homogeneous_blocks'=>0];
        foreach($run->starts as $start){
            [$solverName]=explode(':',$start->id,2);
            self::assertTrue(array_key_exists($solverName,$bySolver),"unexpected solver in start id: {$start->id}");
            $bySolver[$solverName]++;
        }
        self::assertSame(['extreme_points'=>8,'layer'=>1,'homogeneous_blocks'=>1],$bySolver);
        self::assertTrue(str_starts_with($run->starts[9]->id,'homogeneous_blocks:'));
    }

    public static function testALayerSolverProducesTheIdenticalPackingRegardlessOfTheOrderItIsHanded(): void
    {
        // Declaring orderInsensitive() true is only safe if it is actually true.
        // LayerSolver re-sorts by its own total key before placing anything, so
        // feeding it several genuinely different orders of the same items must
        // produce the identical packing every time.
        $items=self::threeTypeOrderScenario();
        $container=Container::create('box',Dimensions::mm(100,100,100));
        $config=PackingConfig::balanced();
        $solver=new LayerSolver();

        $signature=static function(array $order) use ($solver,$container,$config):string{
            $solution=$solver->packOne($container,0,$order,$config,new SearchStats(),self::generous());
            $rows=array_map(
                static fn(Placement $p)=>$p->instance->id().'|'.$p->position->x.','.$p->position->y.','.$p->position->z.'|'.$p->rotation->value,
                $solution->state->placements,
            );
            sort($rows);
            return implode(';',$rows);
        };

        $orderings=[
            $items,
            array_reverse($items),
            [...array_slice($items,3),...array_slice($items,0,3)],
            (static function(array $arr):array{shuffle($arr);return $arr;})($items),
        ];
        $signatures=array_unique(array_map($signature,$orderings));
        self::assertCount(1,$signatures);
    }

    public static function testLayerSolverProducesTheIdenticalPackingOnRealBr1Data(): void
    {
        // A third, previously-unattempted claim: measured BR1 utilisation
        // does not regress. The corpus that claim needed did not exist in this
        // workspace when this was last measured; the corpus has since been committed
        // (benchmarks/datasets/br/thpack1.txt, Python side only -- there is no PHP
        // BR parser). This test uses that real published instance's own item
        // dimensions and quantities (instance 1, hand-verified against the raw file
        // in benchmarks/tests/test_br_dataset.py) rather than fabricating scene
        // data, and applies the exact same technique as the companion test above:
        // if LayerSolver produces a byte-identical packing regardless of order on
        // this real BR1 scene, collapsing its eight redundant per-order starts down
        // to one cannot have changed -- let alone regressed -- the achieved
        // utilisation.
        $items=[
            ...self::instances('type-1',108,76,30,['quantity'=>40]),
            ...self::instances('type-2',110,43,25,['quantity'=>33]),
            ...self::instances('type-3',92,81,55,['quantity'=>39]),
        ];
        $container=Container::create('br-container',Dimensions::mm(587,233,220));
        $config=PackingConfig::balanced();
        $solver=new LayerSolver();

        $signature=static function(array $order) use ($solver,$container,$config):string{
            $solution=$solver->packOne($container,0,$order,$config,new SearchStats(),self::generous());
            $rows=array_map(
                static fn(Placement $p)=>$p->instance->id().'|'.$p->position->x.','.$p->position->y.','.$p->position->z.'|'.$p->rotation->value,
                $solution->state->placements,
            );
            sort($rows);
            return implode(';',$rows);
        };

        $split=intdiv(count($items),2);
        $orderings=[
            $items,
            array_reverse($items),
            [...array_slice($items,$split),...array_slice($items,0,$split)],
            (static function(array $arr):array{shuffle($arr);return $arr;})($items),
        ];
        $signatures=array_unique(array_map($signature,$orderings));
        self::assertCount(1,$signatures);
    }

    public static function testExplicitSolverSelectionDrivesWhichSolverActuallyWins(): void
    {
        $items=self::instances('a',40,40,40,['quantity'=>4]);
        $container=Container::create('box',Dimensions::mm(100,100,100),quantity:1);
        $config=new PackingConfig(solvers:['grid']);

        $solutions=(new SolverOrchestrator())->solve($items,[$container],$config,Deadline::ofMilliseconds(2_000));

        foreach($solutions as $solution)self::assertTrue(str_starts_with($solution->solverName,'grid'),$solution->solverName);
    }

    public static function testAnUnknownSolverNameIsAStructuredErrorNotASilentFallback(): void
    {
        $items=self::instances('a',10,10,10);
        $container=Container::create('box',Dimensions::mm(100,100,100));
        $config=new PackingConfig(solvers:['brute_force']);

        self::assertThrows(UnknownSolverException::class, static fn() =>
            (new SolverOrchestrator())->solve($items,[$container],$config,Deadline::ofMilliseconds(2_000)));
    }

    public static function testMoreBlockSearchEffortCannotWorsenTheObjective(): void
    {
        $box=Container::create('box',Dimensions::mm(300,200,200),quantity:1);
        $items=[...self::instances('large',100,100,100,['quantity'=>8]),...self::instances('small',60,50,40,['quantity'=>20])];
        $solver=new HomogeneousBlockSolver();
        $low=$solver->packOne($box,1,$items,new PackingConfig(profile:SolverProfile::Quality,maxCandidatesPerItem:16,containerPlanBeamWidth:16,containerPlanNodeLimit:1),new SearchStats(),self::generous());
        $high=$solver->packOne($box,1,$items,new PackingConfig(profile:SolverProfile::Quality,maxCandidatesPerItem:16,containerPlanBeamWidth:16,containerPlanNodeLimit:100_000),new SearchStats(),self::generous());
        self::assertTrue(count($high->unpacked)<count($low->unpacked)||(count($high->unpacked)===count($low->unpacked)&&BigInt::compare($high->state->usedVolume,$low->state->usedVolume)>=0));
        self::assertPhysicallySound($high->state);
    }

    /**
     * One 60x60x40 base and three 40x60x50 tops in a 100 mm crate. The greedy block pass, which
     * `balanced` runs, ends the base on two tops so that it overhangs them; `quality`'s lookahead
     * finds a layout with nothing overhanging.
     */
    private static function aBaseAndThreeTops(): array
    {
        return [...self::instances('base',60,60,40),...self::instances('top',40,60,50,['quantity'=>3])];
    }

    /** The share of a placement's base on the floor or on a top face, from geometry alone. */
    private static function restingShare(array $placements,Placement $placement): float
    {
        $box=$placement->envelopeBox();
        if($box->origin->z===0)return 1.0;
        $resting=0;
        foreach($placements as $other){
            $below=$other->envelopeBox();
            if($below->z2()===$box->origin->z)$resting+=$below->overlapAreaXY($box);
        }
        return $resting/$placement->envelopeDimensions->baseAreaTicks();
    }

    public static function testABlockSetOnASmallerOneReportsTheSupportItReallyHas(): void
    {
        $box=Container::create('crate',Dimensions::mm(100,100,100),quantity:1);
        $solution=(new HomogeneousBlockSolver())->packOne($box,1,self::aBaseAndThreeTops(),self::greedyBlocks(),new SearchStats(),self::generous());
        $placements=$solution->state->placements;
        $base=array_values(array_filter($placements,static fn(Placement $p):bool=>$p->instance->item->id==='base'))[0];
        self::assertTrue($base->envelopeOrigin->z>0);
        self::assertTrue(abs($base->supportRatio-5/6)<1e-9);
        self::assertSame(self::restingShare($placements,$base),$base->supportRatio);
    }

    /** The block solver without `quality`'s lookahead: one greedy pass per mode. */
    private static function greedyBlocks(): PackingConfig
    {
        return new PackingConfig(profile:SolverProfile::Balanced,containerPlanNodeLimit:100_000);
    }

    public static function testTheQualityLookaheadFindsALayoutWithNothingOverhanging(): void
    {
        $box=Container::create('crate',Dimensions::mm(100,100,100),quantity:1);
        $greedy=(new HomogeneousBlockSolver())->packOne($box,1,self::aBaseAndThreeTops(),self::greedyBlocks(),new SearchStats(),self::generous());
        $looked=(new HomogeneousBlockSolver())->packOne($box,1,self::aBaseAndThreeTops(),PackingConfig::quality(),new SearchStats(),self::generous());
        self::assertSame([],$looked->unpacked);
        self::assertTrue(!$looked->timeLimitReached);
        foreach($looked->state->placements as $placement)self::assertSame(1.0,$placement->supportRatio);
        self::assertTrue($looked->state->maxZ<$greedy->state->maxZ);
    }

    public static function testTheBlockSolverLeavesARequestThatAsksForSupportToThePerItemSearch(): void
    {
        $box=Container::create('crate',Dimensions::mm(100,100,100),quantity:1);
        $config=new PackingConfig(profile:SolverProfile::Quality,minimumSupportRatio:1.0,multiStartOrders:24,maxCandidatesPerItem:16,containerPlanBeamWidth:16,containerPlanNodeLimit:100_000);
        $solution=(new HomogeneousBlockSolver())->packOne($box,1,self::aBaseAndThreeTops(),$config,new SearchStats(),self::generous());
        self::assertTrue($solution->state->placements!==[]);
        foreach($solution->state->placements as $placement)self::assertSame(1.0,self::restingShare($solution->state->placements,$placement));
    }

    public static function testBlockSearchFallsBackWhenABusinessRuleCanDistinguishPlacements(): void
    {
        $box=Container::create('box',Dimensions::mm(100,100,200),quantity:1);
        $items=self::instances('fragile',100,100,100,['quantity'=>2,'stackable'=>false]);
        $solution=(new HomogeneousBlockSolver())->packOne($box,1,$items,PackingConfig::quality(),new SearchStats(),self::generous());
        self::assertCount(1,$solution->state->placements);
        self::assertCount(1,$solution->unpacked);
        self::assertPhysicallySound($solution->state);
    }

    public static function testBlockSearchFallsBackForCompressibleItems(): void
    {
        $box=Container::create('box',Dimensions::mm(100,100,200),quantity:1);
        $items=self::instances('sponge',100,100,100,[
            'quantity'=>2,
            'shapeType'=>ShapeType::COMPRESSIBLE,
            'compressionRatioPpm'=>200_000,
            'maxCompressionPressureKpa'=>50,
        ]);
        $solution=(new HomogeneousBlockSolver())->packOne($box,1,$items,PackingConfig::quality(),new SearchStats(),self::generous());
        self::assertCount(2,$solution->state->placements);
        self::assertCount(0,$solution->unpacked);
        self::assertPhysicallySound($solution->state);
    }

    // ------------------------------------------- the block start of `fast` and `balanced`

    /** @return list<ItemInstance> */
    private static function fourSimilarCartons(): array
    {
        return [...self::instances('b1',350,250,140),...self::instances('b2',350,250,140),...self::instances('b3',350,230,130),...self::instances('b4',350,250,140)];
    }

    /** @return array{0:list<string>,1:\Packvium\Algorithm\PortfolioRun} */
    private static function startSolvers(array $items,array $containers,PackingConfig $config): array
    {
        $run=(new SolverOrchestrator())->solvePortfolio($items,$containers,$config,self::generous());
        return [array_map(static fn($start):string=>explode(':',$start->id,2)[0],$run->starts),$run];
    }

    private static function blockStart(array $items,PackingConfig $config,array $containers): ?HomogeneousBlockSolver
    {
        return (new ReflectionMethod(SolverOrchestrator::class,'blockStart'))->invoke(new SolverOrchestrator(),$items,$config,$containers);
    }

    public static function testFastAndBalancedEndWithABlockStartWhereTheLatticeCanExpressTheRequest(): void
    {
        $containers=[Container::create('box',Dimensions::mm(600,400,250))];
        foreach([PackingConfig::fast(),PackingConfig::balanced()] as $config){
            [$solvers]=self::startSolvers(self::fourSimilarCartons(),$containers,$config);
            self::assertSame('homogeneous_blocks',$solvers[count($solvers)-1]);
            self::assertCount(1,array_keys($solvers,'homogeneous_blocks',true));
        }
    }

    public static function testTheBlockStartWinsOnlyByAStrictlyBetterScore(): void
    {
        // The per-item search needs a second box for these four cartons; the lattice does not.
        $containers=[Container::create('box',Dimensions::mm(600,400,250))];
        [,$improved]=self::startSolvers(self::fourSimilarCartons(),$containers,PackingConfig::balanced());
        self::assertSame(1,min(array_map(static fn($solution):int=>count($solution->containers),$improved->solutions)));
        $inOneBox=array_values(array_filter($improved->solutions,static fn($solution):bool=>count($solution->containers)===1));
        self::assertSame(['homogeneous_blocks:volume'],array_map(static fn($solution):string=>$solution->solverName,$inOneBox));

        // Two cubes that any start stacks into one box: the lattice ties, so its answer is dropped.
        $cubes=[...self::instances('light',100,100,100,['weight'=>1]),...self::instances('heavy',100,100,100,['weight'=>3])];
        $tower=[Container::create('box',Dimensions::mm(100,100,200))];
        [$solvers,$tied]=self::startSolvers($cubes,$tower,PackingConfig::fast());
        self::assertSame('homogeneous_blocks',$solvers[count($solvers)-1]);
        foreach($tied->solutions as $solution)self::assertFalse(str_starts_with($solution->solverName,'homogeneous_blocks'));
    }

    public static function testTheBlockStartStaysOutWhereTheLatticeCannotHonourTheRequest(): void
    {
        $box=[Container::create('box',Dimensions::mm(600,400,250))];
        $cartons=self::fourSimilarCartons();
        $prioritised=[...self::instances('first',350,250,140,['priority'=>5]),...self::instances('rest',350,230,130,['quantity'=>3])];
        $floorOnly=[...self::instances('floor',350,250,140,['mustBeOnFloor'=>true]),...self::instances('free',350,230,130)];
        $starts=new ReflectionMethod(SolverOrchestrator::class,'starts');
        foreach([
            [$cartons,PackingConfig::quality()],
            [$cartons,new PackingConfig(solvers:['extreme_points'])],
            [$prioritised,PackingConfig::balanced()],
            [$floorOnly,PackingConfig::balanced()],
        ] as [$items,$config]){
            $added=array_filter(
                $starts->invoke(new SolverOrchestrator(),$items,$config,$box),
                static fn(array $start):bool=>$start[0] instanceof HomogeneousBlockSolver&&$start[0]->nodeLimit!==null,
            );
            self::assertSame([],$added);
        }
    }

    public static function testACountedLimitStopsTheBlockSolverOnTheNodeThePerNodeWalkStoppedAt(): void
    {
        // The solver counts a whole lattice group in one step and ranks only groups that can
        // lead. Each row is [limit, placements, stopped]: the limit from which that outcome
        // holds, pinned from the per-node walk over every limit from 1 to 7000, so a stop
        // must land on the same node, in a node limit and in an effort budget alike. Only the
        // effort budget reports the stop as a limit: the node limit is a search bound.
        $items=[...self::instances('a',108,76,30,['quantity'=>40]),...self::instances('b',110,43,25,['quantity'=>33]),
            ...self::instances('c',92,81,55,['quantity'=>39]),...self::instances('d',61,47,33,['quantity'=>12])];
        $box=Container::create('box',Dimensions::mm(587,233,220));
        $steps=[
            'count'=>[[1,0,true],[727,40,true],[1580,73,true],[2120,87,true],[2723,99,true],[3065,105,true],[3397,108,true],[3721,108,false]],
            'volume'=>[[1,0,true],[727,36,true],[1578,54,true],[2809,86,true],[3642,94,true],[4508,101,true],[5271,105,true],[5829,106,true],[6350,107,true],[6837,107,false]],
        ];
        foreach($steps as $mode=>$rows){
            $total=$rows[count($rows)-1][0];
            foreach($rows as $row=>[$from,$placed,$stopped]){
                foreach(array_unique([$from-1,$from,$from+1]) as $limit){
                    if($limit<1)continue;
                    [$expectedPlaced,$expectedStopped]=$limit<$from?[$rows[$row-1][1],$rows[$row-1][2]]:[$placed,$stopped];
                    if($limit>$from&&isset($rows[$row+1])&&$limit>=$rows[$row+1][0])continue;
                    $stats=new SearchStats();
                    $solution=(new HomogeneousBlockSolver([],null,[$mode],$limit))->packOne($box,1,$items,PackingConfig::fast(),$stats,self::generous());
                    self::assertSame(min($limit,$total),$stats->searchNodesExpanded,"{$mode} node limit {$limit}");
                    self::assertSame($expectedPlaced,count($solution->state->placements),"{$mode} node limit {$limit}");
                    self::assertFalse($solution->timeLimitReached,"{$mode} node limit {$limit}");
                    $effort=new SearchStats();
                    $budget=self::generous()->withEffort(new EffortBudget(maxSearchNodes:$limit),$effort);
                    $limited=(new HomogeneousBlockSolver([],null,[$mode],1_000_000))->packOne($box,1,$items,PackingConfig::fast(),$effort,$budget);
                    self::assertSame(min($limit,$total),$effort->searchNodesExpanded,"{$mode} effort budget {$limit}");
                    self::assertSame($expectedPlaced,count($limited->state->placements),"{$mode} effort budget {$limit}");
                    self::assertSame($expectedStopped,$limited->timeLimitReached,"{$mode} effort budget {$limit}");
                }
            }
        }
    }

    public static function testLatticeNodeCountsAndLargestBlocksMatchTheWalk(): void
    {
        // The closed-form node count and the early-stopping largest block, against the
        // per-node walk they replace: every (X, Y, Z, capacity) up to 9, 9, 6 and 120.
        $nodes=new ReflectionMethod(HomogeneousBlockSolver::class,'latticeNodes');
        $largest=new ReflectionMethod(HomogeneousBlockSolver::class,'largestBlock');
        for($x=1;$x<=9;$x++)for($y=1;$y<=9;$y++)for($z=1;$z<=6;$z++)for($capacity=1;$capacity<=120;$capacity++){
            $walked=0;$best=[0,0,0,0];
            for($nx=1;$nx<=min($x,$capacity);$nx++)for($ny=1;$ny<=min($y,intdiv($capacity,$nx));$ny++){
                $walked++;
                $nz=min($z,intdiv($capacity,$nx*$ny));
                if($nx*$ny*$nz>$best[0])$best=[$nx*$ny*$nz,$nx,$ny,$nz];
            }
            self::assertSame($walked,$nodes->invoke(null,$x,$y,$capacity));
            $expected=$capacity>=$x*$y*$z?[$x*$y*$z,$x,$y,$z]:$largest->invoke(null,$x,$y,$z,$capacity);
            self::assertSame($best,$expected,"{$x} {$y} {$z} {$capacity}");
        }
    }

    public static function testTheFastBlockStartEnumeratesOneModeAndBalancedBoth(): void
    {
        $box=[Container::create('box',Dimensions::mm(600,400,250))];
        $cartons=self::fourSimilarCartons();
        $fastByVolume=new PackingConfig(profile:SolverProfile::Fast,timeLimitMs:200,topK:1,multiStartOrders:1,objective:'maximum_volume');
        self::assertSame(['count'],self::blockStart($cartons,PackingConfig::fast(),$box)->modes);
        self::assertSame(['volume'],self::blockStart($cartons,$fastByVolume,$box)->modes);
        self::assertSame(['count','volume'],self::blockStart($cartons,PackingConfig::balanced(),$box)->modes);
    }

    /**
     * `quality` with a container-plan beam runs Python's stages -- every greedy order,
     * each item type moved last in the best greedy order, then one wide refinement of the best
     * order found. Pinned from Python on the same request; PHP refined the first two orders
     * whatever they scored, and had no late-type neighbourhoods.
     */
    public static function testAQualityBeamRunsPythonsStagedStarts(): void
    {
        $items=[...self::instances('b',40,40,40,['quantity'=>2]),...self::instances('a',30,30,30)];
        $box=Container::create('c',Dimensions::mm(100,100,100));
        $run=(new SolverOrchestrator())->solvePortfolio($items,[$box],PackingConfig::quality(),self::generous());
        $started=array_map(static fn($record):string=>$record->id,array_values(array_filter($run->starts,static fn($record):bool=>$record->started)));
        self::assertSame([
            'exact_small:small_edge:greedy','exact_small:volume:greedy','exact_small:seeded_2:greedy','exact_small:seeded_3:greedy',
            'exact_small:seeded_4:greedy','exact_small:seeded_5:greedy','homogeneous_blocks:small_edge',
            'extreme_points:small_edge:greedy','extreme_points:volume:greedy','extreme_points:seeded_2:greedy','extreme_points:seeded_3:greedy',
            'extreme_points:seeded_4:greedy','extreme_points:seeded_5:greedy',
            'maximal_spaces:small_edge:greedy','maximal_spaces:volume:greedy','maximal_spaces:seeded_2:greedy','maximal_spaces:seeded_3:greedy',
            'maximal_spaces:seeded_4:greedy','maximal_spaces:seeded_5:greedy','layer:small_edge:greedy',
            'extreme_points:seeded_3:greedy:late_a','extreme_points:seeded_3:greedy:late_b','extreme_points:seeded_3:greedy:beam',
        ],$started);
    }

    public static function testEachQualityStageSearchesAtItsOwnWidth(): void
    {
        $config=new PackingConfig(profile:SolverProfile::Quality,maxCandidatesPerItem:16,containerPlanBeamWidth:16,containerPlanNodeLimit:100_000,accessDirections:['+x']);
        $width=static fn(string $name):PackingConfig=>(new ReflectionMethod(SolverOrchestrator::class,'startConfig'))->invoke(null,$name,$config);
        foreach(['volume:greedy','volume:greedy:late_a'] as $name){
            self::assertSame([1,1,1],[$width($name)->maxCandidatesPerItem,$width($name)->containerPlanBeamWidth,$width($name)->containerPlanNodeLimit]);
            self::assertSame(['+x'],$width($name)->accessDirections);
        }
        self::assertSame([4,4,100_000],[$width('volume:greedy:late_a:beam')->maxCandidatesPerItem,$width('volume:greedy:late_a:beam')->containerPlanBeamWidth,$width('volume:greedy:late_a:beam')->containerPlanNodeLimit]);
        self::assertSame($config,$width('volume:greedy:beam'));
    }

    public static function testANeighbourhoodWaitsForAGreedyExtremePointAnswer(): void
    {
        $stage=new ReflectionMethod(\Packvium\Algorithm\Internal\QualityStages::class,'stagedStart');
        $items=[...self::instances('b',40,40,40),...self::instances('a',30,30,30)];
        $layer=new LayerSolver();
        $layerOnly=[new RawSolution('layer:volume:greedy',[],[],new SearchStats())];
        $completed=['layer:volume:greedy'=>[$layer,'volume:greedy',$items]];
        self::assertSame(null,$stage->invoke(null,'neighborhood:a',$layerOnly,$completed,PackingConfig::quality()));
        $extreme=new ExtremePointSolver();
        $late=[new RawSolution('extreme_points:volume:greedy:late_a',[],[],new SearchStats())];
        $completed=['extreme_points:volume:greedy:late_a'=>[$extreme,'volume:greedy:late_a',$items]];
        self::assertSame(null,$stage->invoke(null,'neighborhood:b',$late,$completed,PackingConfig::quality()));
        [$solver,$name,$order]=$stage->invoke(null,'best:beam',$late,$completed,PackingConfig::quality());
        self::assertSame([$extreme,'volume:greedy:late_a:beam'],[$solver,$name]);
        self::assertSame($items,$order);
    }

    public static function testBeamPackerPrecomputedFutureMatchesStandardEvaluation(): void
    {
        $box = Container::create('box', Dimensions::mm(300, 200, 200), quantity: 1);
        $items = self::instances('small', 50, 50, 50, ['quantity' => 10]);
        $solver = new ExtremePointSolver();
        $solution = $solver->packOne($box, 1, $items, new PackingConfig(profile: SolverProfile::Quality, maxCandidatesPerItem: 4, containerPlanBeamWidth: 4, containerPlanNodeLimit: 20), new SearchStats(), self::generous());
        self::assertTrue($solution->state->placements !== []);
        self::assertPhysicallySound($solution->state);
    }

    public static function testBeamPackerPrecomputedFutureBoundsByPayload(): void
    {
        $box = Container::create('box', Dimensions::mm(300, 200, 200), maxPayload: '1 kg', quantity: 1);
        $items = self::instances('small', 50, 50, 50, ['quantity' => 10, 'weight' => '200 g']);
        $solution = (new ExtremePointSolver())->packOne($box, 1, $items, new PackingConfig(profile: SolverProfile::Quality, maxCandidatesPerItem: 4, containerPlanBeamWidth: 4, containerPlanNodeLimit: 20), new SearchStats(), self::generous());
        self::assertCount(5, $solution->state->placements);
        self::assertPhysicallySound($solution->state);
    }

    public static function testBeamWeightBoundStaysExactAtIntegerMaximum(): void
    {
        $small = new ItemInstance(new Item('small', Dimensions::mm(1, 1, 1), new Weight(1)), 1);
        $large = new ItemInstance(new Item('large', Dimensions::mm(1, 1, 1), new Weight(PHP_INT_MAX)), 1);
        $future = (new ReflectionMethod(BeamPacker::class, 'precomputeFuture'))->invoke(null, [$small, $large], PHP_INT_MAX);
        $count = new ReflectionMethod(BeamPacker::class, 'countWithWeightCapacity');
        self::assertSame(1, $count->invoke(null, $future['weights'], PHP_INT_MAX));
        self::assertSame(0, $count->invoke(null, $future['weights'], 0));
    }

    public static function testBeamPackerPrecomputedFutureDropsTheVolumeBoundForNesting(): void
    {
        $box = Container::create('box', Dimensions::mm(300, 200, 200), quantity: 1);
        $items = self::instances('cup', 50, 50, 50, ['quantity' => 10, 'nestingHeight' => Length::mm(10)]);
        $solution = (new ExtremePointSolver())->packOne($box, 1, $items, new PackingConfig(profile: SolverProfile::Quality, maxCandidatesPerItem: 4, containerPlanBeamWidth: 4, containerPlanNodeLimit: 20), new SearchStats(), self::generous());
        self::assertTrue($solution->state->placements !== []);
        self::assertPhysicallySound($solution->state);
    }

    public static function testBeamPackerKeepsTheGreedyPrefixWhenEffortRunsOutMidGreedy(): void
    {
        // The greedy seed pass itself runs out of effort: every batch it had not placed is
        // reported unplaced, and what it had placed stays physically sound.
        $box = Container::create('box', Dimensions::mm(300, 200, 200), quantity: 1);
        $items = self::instances('small', 50, 50, 50, ['quantity' => 10]);
        $stats = new SearchStats();
        $deadline = self::generous()->withEffort(new EffortBudget(maxCandidatesEvaluated: 1), $stats);
        $config = new PackingConfig(profile: SolverProfile::Quality, maxCandidatesPerItem: 4, containerPlanBeamWidth: 4, containerPlanNodeLimit: 20);
        $solution = (new ExtremePointSolver())->packOne($box, 1, $items, $config, $stats, $deadline);
        self::assertSame(10, count($solution->state->placements) + count($solution->unpacked));
        self::assertTrue($solution->unpacked !== [], 'a one-candidate budget cannot place all ten');
        self::assertPhysicallySound($solution->state);
    }

    public static function testContainerPlanSearchBoundsTheContainersStillNeededByPayload(): void
    {
        // Every container has a payload ceiling, so the plan search's lower bound on the
        // containers still to open counts weight as well as volume. Only one 600 g item fits
        // under each 1 kg ceiling: three items need three containers.
        $items = [Item::create('heavy', Dimensions::mm(40, 40, 40), weight: '600 g', quantity: 3)];
        $containers = [Container::create('box', Dimensions::mm(100, 100, 100), maxPayload: '1 kg', quantity: 5)];
        $config = new PackingConfig(timeLimitMs: 60_000, seed: 1, effortBudget: new EffortBudget(maxSearchNodes: 100_000),
            containerPlanBeamWidth: 4, containerPlanNodeLimit: 64);
        $result = (new \Packvium\Packer($config))->pack($items, $containers);
        self::assertTrue($result->complete());
        self::assertCount(3, $result->containers);
        self::assertSame([], Support::problems($result, $items, $containers));
    }

    public static function testContainerPlanSearchRanksSeveralSurvivingPlansByTheirBound(): void
    {
        // Two container types give each step more than one surviving plan, so the beam is
        // ranked by the payload-aware bound rather than passed through as a single plan.
        $items = [Item::create('heavy', Dimensions::mm(40, 40, 40), weight: '600 g', quantity: 3)];
        $containers = [
            Container::create('cheap', Dimensions::mm(100, 100, 100), maxPayload: '1 kg', costMinor: 10, quantity: 5),
            Container::create('dear', Dimensions::mm(100, 100, 100), maxPayload: '1 kg', costMinor: 20, quantity: 5),
        ];
        $config = new PackingConfig(timeLimitMs: 60_000, seed: 1, effortBudget: new EffortBudget(maxSearchNodes: 100_000),
            containerPlanBeamWidth: 4, containerPlanNodeLimit: 64);
        $result = (new \Packvium\Packer($config))->pack($items, $containers);
        self::assertTrue($result->complete());
        self::assertCount(3, $result->containers);
        self::assertSame([], Support::problems($result, $items, $containers));
    }

    /** Every two envelopes that intersect are a valid nesting pair. */
    private static function assertOnlyAdjacentPairsNest(ContainerState $state): void
    {
        foreach ($state->placements as $index => $placement) {
            foreach (array_slice($state->placements, $index + 1) as $other) {
                if ($placement->envelopeBox()->intersects($other->envelopeBox())) {
                    self::assertTrue(\Packvium\Domain\Nesting::isValidNesting($placement, $other), 'two placements overlap without nesting');
                }
            }
        }
    }

    private static function assertPhysicallySound(ContainerState $state): void
    {
        $boundary = new AxisAlignedBox(new Point(0, 0, 0), $state->container->innerDimensions);
        $boxes = array_map(static fn($p) => $p->envelopeBox(), $state->placements);
        foreach ($boxes as $index => $box) {
            self::assertTrue($boundary->contains($box), 'a placement escaped the container');
            foreach ($state->container->obstacles as $obstacle) {
                foreach ($obstacle->boxes() as $obstacleBox) {
                    self::assertFalse($box->intersects($obstacleBox), 'a placement hit an obstacle');
                }
            }
            for ($other = $index + 1; $other < count($boxes); $other++) {
                self::assertFalse($box->intersects($boxes[$other]), 'two placements overlap');
            }
        }
    }

    private static function space(int $x, int $y, int $z, int $l, int $w, int $h): Space
    {
        return new Space(new Point($x, $y, $z), new Dimensions(new Length($l), new Length($w), new Length($h)));
    }

    private static function solid(int $x, int $y, int $z, int $l, int $w, int $h): AxisAlignedBox
    {
        return new AxisAlignedBox(new Point($x, $y, $z), new Dimensions(new Length($l), new Length($w), new Length($h)));
    }

    // ------------------------------------------------------------------ time budget

    public static function testAFreshDeadlineHasItsWholeBudget(): void
    {
        $deadline = Deadline::ofMilliseconds(1_000);
        self::assertTrue($deadline->remainingNs() > 0);
        self::assertLessThanOrEqual(1_000_000_000, $deadline->remainingNs());
        self::assertFalse($deadline->expired());
    }

    private static function checkBudgetClock(): \Closure
    {
        $reads=0;
        return static function()use(&$reads):int{return $reads++*1_000_000;};
    }

    /** Same idea as checkBudgetClock, but a thousand times faster per read -- stands
     * in for a near-idle machine versus a heavily loaded one, without real timing. */
    private static function fastClock(): \Closure
    {
        $reads=0;
        return static function()use(&$reads):int{return $reads++*1_000;};
    }

    public static function testAnInjectedClockExpiresBeforeTheFirstPlacementWithoutSleeping(): void
    {
        $box=Container::create('c',Dimensions::mm(100,100,100));
        $items=self::instances('a',20,20,20,['quantity'=>2]);
        $config=PackingConfig::balanced();
        $solution=BeamPacker::pack(
            $box,1,$items,$config,\Packvium\Constraint\ConstraintSet::defaults(0.0),
            new SearchStats(),Deadline::ofMilliseconds(1,self::checkBudgetClock()),
            new \Packvium\Extension\DefaultCandidateScorer(),
        );

        self::assertTrue($solution->timeLimitReached);
        self::assertCount(0,$solution->state->placements);
        self::assertSame(
            array_map(static fn($item)=>$item->id(),$items),
            array_map(static fn($item)=>$item->id(),$solution->unpacked),
        );
    }

    public static function testAnInjectedClockExpiresMidSearchWithoutSleeping(): void
    {
        $box=Container::create('c',Dimensions::mm(100,100,100));
        $items=self::instances('a',20,20,20,['quantity'=>8]);
        $config=PackingConfig::balanced();
        $solution=BeamPacker::pack(
            $box,1,$items,$config,\Packvium\Constraint\ConstraintSet::defaults(0.0),
            new SearchStats(),Deadline::ofMilliseconds(8,self::checkBudgetClock()),
            new \Packvium\Extension\DefaultCandidateScorer(),
        );
        $packed=count($solution->state->placements);

        self::assertTrue($solution->timeLimitReached);
        self::assertGreaterThan(0,$packed);
        self::assertTrue($packed<count($items));
        self::assertSame(count($items),$packed+count($solution->unpacked));
    }

    /** 1.9.0 release frontier: twenty late-type neighbourhoods weigh one start between them. */
    public static function testLateTypeNeighbourhoodsWeighOneStartTogetherInTheTimeSlicing(): void
    {
        $weights=new ReflectionMethod(SolverOrchestrator::class,'sliceWeights');
        $solver=new ExtremePointSolver();
        $starts=[[$solver,'small_edge:greedy',[]],[$solver,'volume:greedy',[]],[$solver,'neighborhood:a',[]],[$solver,'neighborhood:b',[]],[$solver,'best:beam',[]]];
        self::assertSame([2,2,1,1,2],$weights->invoke(null,$starts));
        self::assertSame([1,1],$weights->invoke(null,\array_slice($starts,0,2)));
        $frozen=Deadline::ofMilliseconds(1000,static fn():int=>0);
        self::assertSame(250_000_000,$frozen->share(2,8)->remainingNs());
        self::assertSame(1_000_000_000,$frozen->share(3,3)->remainingNs());
        self::assertSame($frozen->share(1,4)->remainingNs(),$frozen->slice(4)->remainingNs());
    }

    /**: the block lattice runs on all the time left; every other start keeps its share. */
    public static function testTheBlockStartRunsOnAllTheTimeLeft(): void
    {
        self::assertTrue(SolverOrchestrator::runsUnsliced(new HomogeneousBlockSolver()));
        self::assertFalse(SolverOrchestrator::runsUnsliced(new ExtremePointSolver()));
    }

    public static function testASliceKeepsTheInjectedClock(): void
    {
        $clock=self::checkBudgetClock();
        $parent=Deadline::ofMilliseconds(10,$clock);
        $child=$parent->slice(2);

        self::assertFalse($child->expired());
        while(!$child->expired()){}
        self::assertTrue($parent->remainingNs()<10*1_000_000);
        while(!$parent->expired()){}
    }

    public static function testPackerPassesTheInjectedClockToTheWholePortfolio(): void
    {
        $result=(new \Packvium\Packer(
            new PackingConfig(timeLimitMs:1),
            clock:self::checkBudgetClock(),
        ))->pack(
            [Item::create('a',Dimensions::mm(20,20,20),quantity:8)],
            [Container::create('c',Dimensions::mm(100,100,100))],
        );

        self::assertTrue($result->algorithm->timeLimitReached);
        self::assertSame('time_limit',$result->termination->code);
    }

    public static function testAnExhaustedDeadlineRaisesRatherThanReturningQuietly(): void
    {
        $expired = new Deadline(0);
        self::assertTrue($expired->expired());
        self::assertThrows(TimeLimitReached::class, static fn() => $expired->check());
    }

    public static function testADeadlineUntilAnAbsoluteInstantHonoursThatInstant(): void
    {
        // The forked starts share one absolute instant rather than a sliced budget.
        self::assertTrue(Deadline::until(hrtime(true) - 1)->expired(), 'an instant already passed is expired');
        $ample = Deadline::until(hrtime(true) + 60_000_000_000);
        self::assertFalse($ample->expired());
        self::assertTrue($ample->usesRealClock());
    }

    public static function testASliceIsNeverTooSmallToPlaceAnything(): void
    {
        // A long multi-start list would otherwise hand out budgets no solver can use.
        $deadline = new Deadline(500 * Deadline::MINIMUM_SLICE_NS);
        self::assertTrue($deadline->slice(10_000)->remainingNs() >= Deadline::MINIMUM_SLICE_NS - 1_000_000);
    }

    public static function testASliceNeverExceedsWhatIsLeft(): void
    {
        $deadline = Deadline::ofMilliseconds(1_000);
        self::assertLessThanOrEqual($deadline->remainingNs() + 1_000_000, $deadline->slice(4)->remainingNs());
    }

    // ------------------------------------------------------- effort budgets

    public static function testAnEffortLimitBelowOneIsRefused(): void
    {
        // A limit of zero or less would stop every search before its first step.
        $limits = [
            static fn(int $v) => new EffortBudget($v),
            static fn(int $v) => new EffortBudget(null, $v),
            static fn(int $v) => new EffortBudget(null, null, $v),
            static fn(int $v) => new EffortBudget(null, null, null, $v),
        ];
        foreach ($limits as $build) {
            foreach ([0, -1] as $value) {
                self::assertThrows(InvalidArgumentException::class, static fn() => $build($value));
            }
            self::assertSame(1, array_sum(array_filter((array) $build(1))));
        }
    }

    public static function testAMaxContainersBelowOneIsRefused(): void
    {
        // `-1` would otherwise answer with no containers at all.
        foreach ([0, -1] as $maxContainers) {
            self::assertThrows(InvalidArgumentException::class,
                static fn() => new PackingConfig(maxContainers: $maxContainers));
        }
        self::assertSame(1, (new PackingConfig(maxContainers: 1))->maxContainers);
    }

    public static function testAnEffortBudgetBoundsSearchNodesRegardlessOfClockSpeed(): void
    {
        // The reproducibility the effort budget promises: a caller who bounds by effort alone
        // gets the same stopping point under a slow clock and a fast one, because
        // nothing in the stopping decision depends on elapsed time.
        $box = Container::create('c', Dimensions::mm(200, 200, 200));
        $order = self::instances('cube', 20, 20, 20, ['quantity' => 20]);
        $budget = new EffortBudget(maxSearchNodes: 5);
        $config = new PackingConfig(timeLimitMs: 60_000, multiStartOrders: 1, effortBudget: $budget);

        $run = static fn(\Closure $clock) => (new SolverOrchestrator())->solvePortfolio($order, [$box], $config, new Deadline($config->timeLimitMs * 1_000_000, $clock));

        $slow = $run(self::checkBudgetClock());
        $fast = $run(self::fastClock());
        $placedKey = static fn($solution) => array_map(
            static fn($p) => $p->instance->id() . '@' . $p->position->x . ',' . $p->position->y . ',' . $p->position->z,
            $solution->solutions[0]->containers[0]->placements,
        );
        self::assertSame($placedKey($slow), $placedKey($fast));
        self::assertCount(5, $slow->solutions[0]->containers[0]->placements);
    }

    public static function testAnEffortBudgetLeavesTimeOnlyBehaviourUnchangedWhenAbsent(): void
    {
        $deadline = new Deadline(1_000_000);
        self::assertFalse($deadline->expired());
        self::assertFalse($deadline->effortExceeded());
    }

    public static function testAnEffortBudgetDoesNotOverrideATighterWallClock(): void
    {
        // The wall clock stays a live safety cutoff even with an effort budget set.
        $stats = new SearchStats();
        $alreadyExpired = new Deadline(-1);
        $bounded = $alreadyExpired->withEffort(new EffortBudget(maxSearchNodes: 1_000_000), $stats);
        self::assertTrue($bounded->expired());
    }

    public static function testAnEffortBudgetSearchNodeCountActuallyStopsTheSearch(): void
    {
        $stats = new SearchStats();
        $generousTime = Deadline::ofMilliseconds(60_000);
        $bounded = $generousTime->withEffort(new EffortBudget(maxSearchNodes: 3), $stats);
        self::assertFalse($bounded->expired());
        $stats->searchNodesExpanded = 3;
        self::assertTrue($bounded->expired());
    }

    public static function testMaxRestartsBoundsThePortfolioStartCount(): void
    {
        $items = [
            ...self::instances('a', 20, 20, 20),
            ...self::instances('b', 15, 15, 15),
            ...self::instances('c', 10, 10, 10),
        ];
        $box = Container::create('box', Dimensions::mm(200, 200, 200));
        $budget = new EffortBudget(maxRestarts: 2);
        $config = new PackingConfig(solvers: ['extreme_points'], multiStartOrders: 8, effortBudget: $budget);

        $run = (new SolverOrchestrator())->solvePortfolio($items, [$box], $config, Deadline::ofMilliseconds(5_000));

        self::assertCount(2, $run->starts);
    }

    /** The orchestrator's run given the request's own bound, as `Packer` calls it. */
    private static function boundedRun(array $items,array $containers,PackingConfig $config,?Deadline $deadline=null): PortfolioRun
    {
        $bound=ObjectiveBounds::forRequest($items,$containers,$config->objective,$config);
        return (new SolverOrchestrator())->solvePortfolio($items,$containers,$config,$deadline??self::generous(),[],$bound);
    }

    /** @return list<string> */
    private static function started(PortfolioRun $run): array
    {
        return array_values(array_map(
            static fn($start):string=>$start->id,
            array_filter($run->starts,static fn($start):bool=>$start->started),
        ));
    }

    public static function testACompleteLatticeThatAttainsTheBoundEndsTheSearch(): void
    {
        // 2,000 identical cubes used to take the full 60s limit under the default balanced
        // portfolio, with extreme_points alone reaching only 297/2000 -- grid's already-complete
        // answer sat unused the whole time.
        $items = self::instances('cube', 20, 20, 20, ['quantity' => 2000]);
        $box = Container::create('box', Dimensions::mm(400, 400, 400), quantity: 20);
        $config = PackingConfig::balanced(60_000);

        $run = self::boundedRun($items, [$box], $config, Deadline::ofMilliseconds(60_000));

        self::assertCount(1, $run->solutions);
        self::assertSame('grid:volume', $run->solutions[0]->solverName);
        self::assertSame([], $run->solutions[0]->unpacked);
        self::assertSame(['grid:volume'], self::started($run));
    }

    public static function testALatticeAboveTheBoundLeavesOnlyTheBlockStartToRun(): void
    {
        // Six lie flat in this box as one lattice, and seven with two turned into the strip it leaves.
        $items=self::instances('carton',100,200,200,['quantity'=>14]);
        $box=[Container::create('box',Dimensions::mm(500,300,200))];
        foreach([SolverProfile::Fast,SolverProfile::Balanced,SolverProfile::Quality] as $profile){
            foreach([true,false] as $coordinates){
                $run=self::boundedRun($items,$box,new PackingConfig(profile:$profile,timeLimitMs:60_000,requirePlacementCoordinates:$coordinates));
                self::assertSame(['grid','homogeneous_blocks'],array_map(static fn(string $id):string=>explode(':',$id,2)[0],self::started($run)));
                $containers=[];
                foreach($run->solutions as $solution)$containers[explode(':',$solution->solverName,2)[0]]=count($solution->containers);
                self::assertSame(['grid'=>3,'homogeneous_blocks'=>2],$containers);
            }
        }
    }

    public static function testARestartBudgetOfTwoStillBuysTheBlockStartAfterALattice(): void
    {
        $items=self::instances('carton',100,200,200,['quantity'=>14]);
        $box=[Container::create('box',Dimensions::mm(500,300,200))];
        foreach([1=>['grid'],2=>['grid','homogeneous_blocks'],8=>['grid','homogeneous_blocks']] as $restarts=>$expected){
            foreach([1,2] as $parallel){
                $config=new PackingConfig(timeLimitMs:60_000,effortBudget:new EffortBudget(maxRestarts:$restarts),parallelStarts:$parallel);
                $run=self::boundedRun($items,$box,$config,Deadline::ofMilliseconds(60_000));
                self::assertSame($expected,array_map(static fn(string $id):string=>explode(':',$id,2)[0],self::started($run)));
                self::assertCount($restarts,$run->starts);
            }
        }
    }

    public static function testAnIncompleteLatticeIsCompletedByTheBlockStartUnderFast(): void
    {
        $box=Container::create('box',Dimensions::mm(500,300,200),quantity:1);
        $run=self::boundedRun(self::instances('carton',100,200,200,['quantity'=>7]),[$box],PackingConfig::fast());
        self::assertSame([1,0],array_map(static fn($solution):int=>count($solution->unpacked),$run->solutions));
    }

    public static function testALatticeAnswerStandsWhereABlockStartWouldScanTooMuch(): void
    {
        // 3,600 cartons at six a box are above the bound, and 3,600 x 600 containers is past the scan limit.
        $items=self::instances('carton',100,200,200,['quantity'=>3_600]);
        $box=[Container::create('box',Dimensions::mm(500,300,200))];
        foreach([true,false] as $coordinates){
            $run=self::boundedRun($items,$box,new PackingConfig(profile:SolverProfile::Fast,timeLimitMs:60_000,requirePlacementCoordinates:$coordinates));
            self::assertSame(['grid:volume'],self::started($run));
            self::assertCount(600,$run->solutions[0]->containers);
        }
    }

    // --------------------------------------------------------------- solver metrics

    public static function testCandidateMetricsCountGeometryAndSupportWork(): void
    {
        $box=Container::create('c',Dimensions::mm(100,100,100));
        [$base,$upper]=self::instances('a',40,40,40,['quantity'=>2]);
        $config=new PackingConfig(minimumSupportRatio:0.5);
        $constraints=\Packvium\Constraint\ConstraintSet::defaults(0.5);
        $scorer=new \Packvium\Extension\DefaultCandidateScorer();
        $state=new ContainerState($box,1);
        $first=\Packvium\Algorithm\CandidateFinder::find(
            $state,$base,$config,$constraints,new SearchStats(),self::generous(),$scorer,1,
        )[0];
        $state=BeamPacker::extended($state,$base,$first);
        $stats=new SearchStats();

        \Packvium\Algorithm\CandidateFinder::find(
            $state,$upper,$config,$constraints,$stats,self::generous(),$scorer,
        );
        $metrics=$stats->metrics();

        self::assertGreaterThan(0,$metrics->candidatePointsConsidered);
        self::assertSame($stats->placementsAttempted,$metrics->orientationsConsidered);
        self::assertSame($stats->candidatesEvaluated,$metrics->feasibleCandidates);
        self::assertGreaterThan(0,$metrics->collisionChecks);
        self::assertGreaterThan(0,$metrics->supportChecks);
    }

    public static function testBoundedCandidatesPreserveFullSortTiesAndScorerCalls(): void
    {
        $state=new ContainerState(Container::create('c',Dimensions::mm(100,100,100)),1);
        [$item]=self::instances('a',30,20,10);
        $points=array_map(static fn(int $x):Point=>new Point(Length::mm($x)->ticks,0,0),[95,40,20,0]);
        $custom=new class implements \Packvium\Extension\CandidateScorer {
            public array $calls=[];
            public function score(ContainerState $state,Point $point,Dimensions $envelope):array
            {
                $this->calls[]=[$point,$envelope];
                // Negative, large integer keys and deliberate rotation ties. Later
                // origins outrank earlier ones, requiring eviction from a full heap.
                return [-$point->x,-PHP_INT_MAX,$envelope->height->ticks];
            }
        };
        foreach([0,1] as $clearance){
            $config=new PackingConfig(clearance:Length::mm($clearance));
            $constraints=ConstraintSet::defaults($config->minimumSupportRatio);
            foreach([new DefaultCandidateScorer(),$custom] as $scorer){
                $custom->calls=[];
                $fullStats=new SearchStats();
                $every=CandidateFinder::find($state,$item,$config,$constraints,$fullStats,self::generous(),$scorer,null,$points);
                $calls=$custom->calls;
                self::assertGreaterThan(7,count($every));
                self::assertTrue(count(array_unique(array_map(static fn($c):string=>json_encode($c->score),$every)))<count($every));
                foreach([1,2,3,7,128] as $width){
                    $custom->calls=[];
                    $stats=new SearchStats();
                    $selected=CandidateFinder::find($state,$item,$config,$constraints,$stats,self::generous(),$scorer,$width,$points);
                    self::assertTrue($selected==array_slice($every,0,$width));
                    self::assertTrue($stats==$fullStats);
                    self::assertTrue($custom->calls==$calls);
                }
            }
        }
    }

    public static function testTheInlinedDefaultScoreSelectsWhatDefaultCandidateScorerWould(): void
    {
        // CandidateFinder builds DefaultCandidateScorer's key itself and skips a position whose
        // height already loses. A scorer that only delegates to it takes the generic path, so
        // both must select the same candidates and count the same work, reserve path included.
        $delegating=new class implements \Packvium\Extension\CandidateScorer {
            public function score(ContainerState $state,Point $point,Dimensions $envelope):array
            {
                return (new DefaultCandidateScorer())->score($state,$point,$envelope);
            }
        };
        [$base]=self::instances('base',40,40,30);
        [$plain]=self::instances('a',30,20,10);
        [$nesting]=self::instances('cup',30,20,10,['nestingHeight'=>Length::mm(4)]);
        $points=array_map(
            static fn(array $origin):Point=>new Point(...array_map(static fn(int $mm):int=>Length::mm($mm)->ticks,$origin)),
            [[60,60,50],[0,50,0],[0,0,30],[50,0,0],[0,0,0],[60,0,30],[10,60,50],[70,70,0]],
        );
        foreach([0.0,0.25] as $reserve){
            $state=new ContainerState(Container::create('c',Dimensions::mm(100,100,100),voidFillReserveRatio:$reserve),1);
            $config=new PackingConfig();
            $constraints=ConstraintSet::defaults($config->minimumSupportRatio);
            $state=BeamPacker::extended($state,$base,CandidateFinder::find(
                $state,$base,$config,$constraints,new SearchStats(),self::generous(),new DefaultCandidateScorer(),1,
            )[0]);
            foreach([$plain,$nesting] as $item){
                foreach([null,1,2,3,128] as $width){
                    $inlined=new SearchStats();$delegated=new SearchStats();
                    $expected=CandidateFinder::find($state,$item,$config,$constraints,$delegated,self::generous(),$delegating,$width,$points);
                    $actual=CandidateFinder::find($state,$item,$config,$constraints,$inlined,self::generous(),new DefaultCandidateScorer(),$width,$points);
                    self::assertGreaterThan(0,count($expected));
                    self::assertTrue($actual==$expected);
                    self::assertTrue($inlined==$delegated);
                }
            }
        }
    }

    public static function testSpaceAndNodeMetricsCountTheirOwnSolverWork(): void
    {
        $stats=new SearchStats();
        SpaceSubtraction::subtractAll(
            [self::space(0,0,0,100,100,100)],
            [self::solid(20,20,20,30,30,30)],
            $stats,
        );
        $box=Container::create('c',Dimensions::mm(100,100,100));
        $config=PackingConfig::balanced();
        BeamPacker::pack(
            $box,1,self::instances('a',20,20,20,['quantity'=>2]),$config,
            \Packvium\Constraint\ConstraintSet::defaults(0.0),$stats,self::generous(),
            new \Packvium\Extension\DefaultCandidateScorer(),
        );

        self::assertGreaterThan(0,$stats->spacePartitions);
        self::assertGreaterThan(0,$stats->searchNodesExpanded);
    }

    public static function testAxleBalancedPointsScanFloorRowsInAscendingY(): void
    {
        // Python and Rust sort the floor y-values; PHP scanned them in insertion order,
        // which moved where a counted stop landed (S12).
        $container = Container::create('axled', Dimensions::mm(1000, 100, 100),
            axles: [new Axle(Length::mm(100), Weight::of(300, 'kg')), new Axle(Length::mm(900), Weight::of(300, 'kg'))]);
        $state = new ContainerState($container, 1);
        $mm = Length::mm(1)->ticks;
        $state->points = ['a' => new Point(0, 50 * $mm, 0), 'b' => new Point(0, 0, 0),
            'c' => new Point(0, 20 * $mm, 0), 'd' => new Point(0, 70 * $mm, 10 * $mm)];
        [$item] = Item::create('i', Dimensions::mm(200, 10, 10), '400 kg')->instances();
        $dims = $item->item->dimensions;
        $forms = [[Rotation::LWH, $dims, $dims, 200 * $mm, 10 * $mm, 10 * $mm]];
        $method = new ReflectionMethod(CandidateFinder::class, 'axleBalancedPoints');
        $method->setAccessible(true);
        $points = $method->invoke(null, $state, $item, $forms, 1000 * $mm);
        // 400 kg over axles 800 mm apart reaches a 300 kg limit with its centre at 300 or 700 mm.
        self::assertSame([200 * $mm, 200 * $mm, 200 * $mm, 600 * $mm, 600 * $mm, 600 * $mm],
            array_map(static fn(Point $point): int => $point->x, $points));
        foreach (array_chunk($points, 3) as $row)
            self::assertSame([0, 20 * $mm, 50 * $mm], array_map(static fn(Point $point): int => $point->y, $row));
    }

    // ------------------------------------------------------------ seeded randomness

    public static function testTheSameSeedReplaysTheSameSequence(): void
    {
        // Reproducibility is a documented promise, and the multi-start orderings are
        // drawn from here.
        $first = array_map(static fn() => (new DeterministicRandom(42))->nextInt(1_000), range(1, 3));
        $again = array_map(static fn() => (new DeterministicRandom(42))->nextInt(1_000), range(1, 3));
        self::assertSame($first, $again);
    }

    public static function testShufflesAreReproducibleAndArePermutations(): void
    {
        $values = range(0, 19);
        $once = (new DeterministicRandom(7))->shuffled($values);
        self::assertSame($once, (new DeterministicRandom(7))->shuffled($values));

        $sorted = $once;
        sort($sorted);
        self::assertSame($values, $sorted);
        self::assertNotSame($values, $once, 'a shuffle that changes nothing is not a shuffle');
    }

    public static function testDifferentSeedsDiverge(): void
    {
        $values = range(0, 19);
        self::assertNotSame((new DeterministicRandom(1))->shuffled($values),
            (new DeterministicRandom(2))->shuffled($values));
    }

    public static function testDegenerateBoundsAreAnsweredWithoutDrawing(): void
    {
        $rng = new DeterministicRandom(3);
        self::assertSame(0, $rng->nextInt(0));
        self::assertSame(0, $rng->nextInt(1));
    }

    public static function testDrawsStayInRangeAndReachEveryValue(): void
    {
        // Rejection sampling removes the modulo bias a plain `% upper` would leave.
        $rng = new DeterministicRandom(11);
        $counts = [0, 0, 0];
        for ($draw = 0; $draw < 3_000; $draw++) {
            $counts[$rng->nextInt(3)]++;
        }
        foreach ($counts as $value => $count) {
            self::assertTrue($count > 300 && $count < 1_700, "value {$value} appeared {$count} times");
        }
    }

    public static function testTheSequenceMatchesPythonForTheSameSeed(): void
    {
        // Golden vectors taken from the Python generator. The two implementations must
        // draw identically or the seeded multi-start orderings diverge and the languages
        // stop agreeing on the chosen packing. The mirror of this test lives in
        // packvium-python/tests/test_solvers.py.
        $rng = new DeterministicRandom(42);
        $draws = [];
        for ($index = 0; $index < 5; $index++) {
            $draws[] = $rng->nextInt(100);
        }
        self::assertSame([98, 91, 19, 44, 31], $draws);
        self::assertSame([2, 1, 0], (new DeterministicRandom(42))->shuffled([0, 1, 2]));
        self::assertSame([1, 2, 4, 3, 5, 0], (new DeterministicRandom(7))->shuffled(range(0, 5)));
    }

    public static function testANegativeSeedShufflesAsPythonDoes(): void
    {
        // Python reduces a negative seed to its non-negative residue modulo 2^31; PHP's
        // remainder keeps the sign and once indexed negative keys under `quality`.
        $values = range(0, 9);
        self::assertSame([5, 0, 3, 4, 8, 7, 6, 9, 2, 1], (new DeterministicRandom(-7))->shuffled($values));
        self::assertSame((new DeterministicRandom(2_147_483_641))->shuffled($values),
            (new DeterministicRandom(-7))->shuffled($values));
    }

    // ----------------------------------------------------------------- group batches

    public static function testUngroupedItemsAreOfferedOneAtATime(): void
    {
        $items = self::instances('a', 10, 10, 10, ['quantity' => 3]);
        self::assertSame([[$items[0]], [$items[1]], [$items[2]]], GroupBatcher::batches($items));
    }

    public static function testAGroupIsCollectedIntoASingleBatch(): void
    {
        // Group members share a container, so a solver is offered all of them at once
        // and can reject them as a whole.
        $pair = self::instances('pair', 10, 10, 10, ['quantity' => 2, 'group' => 'kit']);
        $loose = self::instances('loose', 10, 10, 10);
        self::assertSame([$pair, [$loose[0]]], GroupBatcher::batches([$pair[0], $loose[0], $pair[1]]));
    }

    public static function testAGroupKeepsThePositionOfItsFirstMember(): void
    {
        $pair = self::instances('pair', 10, 10, 10, ['quantity' => 2, 'group' => 'kit']);
        $loose = self::instances('loose', 10, 10, 10);
        self::assertSame([[$loose[0]], $pair], GroupBatcher::batches([$loose[0], $pair[0], $pair[1]]));
    }

    public static function testFlattenIsTheInverseOfBatching(): void
    {
        $items = array_merge(
            self::instances('pair', 10, 10, 10, ['quantity' => 2, 'group' => 'kit']),
            self::instances('loose', 10, 10, 10),
        );
        self::assertSame($items, GroupBatcher::flatten(GroupBatcher::batches($items)));
    }

    // ---------------------------------------------------------------- maximal spaces

    public static function testCarvingNothingLeavesTheSpaceUntouched(): void
    {
        $whole = self::space(0, 0, 0, 100, 100, 100);
        self::assertCount(1, SpaceSubtraction::subtractAll([$whole], []));
    }

    public static function testCarvingTheWholeSpaceLeavesNothing(): void
    {
        self::assertSame([], SpaceSubtraction::subtractAll(
            [self::space(0, 0, 0, 100, 100, 100)], [self::solid(0, 0, 0, 100, 100, 100)]));
    }

    public static function testNoRemainingSpaceOverlapsTheCarvedSolid(): void
    {
        $obstacle = self::solid(20, 20, 0, 30, 30, 100);
        foreach (SpaceSubtraction::subtractAll([self::space(0, 0, 0, 100, 100, 100)], [$obstacle]) as $remaining) {
            self::assertFalse((new AxisAlignedBox($remaining->origin, $remaining->dimensions))->intersects($obstacle));
        }
    }

    public static function testNoRemainingSpaceIsContainedInAnother(): void
    {
        // Without this filter every placement multiplies the space list and the solver
        // degenerates into an exponential scan of overlapping duplicates.
        $spaces = SpaceSubtraction::subtractAll(
            [self::space(0, 0, 0, 100, 100, 100)], [self::solid(20, 20, 20, 30, 30, 30)]);
        foreach ($spaces as $index => $one) {
            foreach ($spaces as $position => $other) {
                if ($position === $index) {
                    continue;
                }
                self::assertFalse(
                    (new AxisAlignedBox($other->origin, $other->dimensions))
                        ->contains(new AxisAlignedBox($one->origin, $one->dimensions)),
                );
            }
        }
    }

    public static function testTheFreeSpaceListNeverExceedsTheBudget(): void
    {
        // Adversarial size variety defeats the containment-dominance filter above --
        // each carve keeps producing slabs that merely overlap rather than nest -- so
        // the surviving list would otherwise grow roughly linearly with no bound
        //. Sizes and offsets are a fixed deterministic pattern, not
        // randomness, so a failure reproduces from the test alone.
        $spaces = [self::space(0, 0, 0, 3000, 3000, 3000)];
        for ($k = 0; $k < 120; $k++) {
            $size = 20 + ($k * 7) % 60;
            $x = ($k * 131) % 2900;
            $y = ($k * 277) % 2900;
            $z = ($k * 419) % 2900;
            $spaces = SpaceSubtraction::subtractAll($spaces, [self::solid($x, $y, $z, $size, $size, $size)]);
            self::assertLessThanOrEqual(SpaceSubtraction::MAX_MAXIMAL_SPACES, count($spaces));
        }
    }

    public static function testTheFreeSpaceOrderIsPinned(): void
    {
        // Both solvers that carve read spaces in this order, so a faster carve must keep it
        // exactly: origin z, y, x, then largest first among spaces sharing an origin, then
        // first seen, with the budget cut applied. The digest is of the order the
        // per-object implementation produced on 90 two-box carves that reach the budget and
        // share origins 7011 times.
        $spaces = [self::space(0, 0, 0, 3000, 2000, 1500)];
        $trace = '';
        $stats = new SearchStats();
        for ($k = 0; $k < 90; $k++) {
            [$l, $w, $h] = [40 + ($k * 37) % 300, 30 + ($k * 53) % 250, 20 + ($k * 71) % 200];
            [$x, $y, $z] = [($k * 131) % 2700, $k % 3 === 0 ? 0 : ($k * 277) % 1750, $k % 4 === 0 ? 0 : ($k * 419) % 1300];
            $spaces = SpaceSubtraction::subtractAll($spaces, [self::solid($x, $y, $z, $l, $w, $h), self::solid($x, $y, $z, $l, $w, intdiv($h, 2))], $stats);
            foreach ($spaces as $space) {
                $trace .= "{$space->origin->x},{$space->origin->y},{$space->origin->z},{$space->dimensions->length->ticks},{$space->dimensions->width->ticks},{$space->dimensions->height->ticks};";
            }
            $trace .= '|';
        }
        self::assertSame('c31307d3e1c0344553ca30788d4fe779', md5($trace));
        self::assertSame(50816, $stats->spacePartitions);
    }

    public static function testAnAdversarialItemMixStillPlacesCompletelyWithinTheSpaceBudget(): void
    {
        // The same growth pattern, driven through the real solver: varied item sizes
        // that keep carving non-nested residual spaces. Without a budget this reaches
        // several hundred surviving spaces for 200 items; capped, the solver still
        // places every one soundly.
        $sizes = [8, 12, 16, 20, 24, 10, 14, 18, 22, 26];
        $items = [];
        for ($k = 0; $k < 200; $k++) {
            $l = $sizes[$k % count($sizes)];
            $w = $sizes[($k * 3) % count($sizes)];
            $h = $sizes[($k * 7) % count($sizes)];
            $items = [...$items, ...self::instances("i{$k}", $l, $w, $h)];
        }
        $box = Container::create('c', Dimensions::mm(600, 600, 600));
        // The wall clock here is a hang guard, never part of what this test asserts, so
        // it is set where no plausible host reaches it: the workload measured 88s on a
        // loaded developer machine and the earlier 60s valve cut it off at 166 of 200
        // items, which reported as a packing defect when it was a stopwatch. A budget
        // that binds turns this into a test of how busy the machine was -- 's
        // class of failure -- so the deadline is asserted not to have fired below rather
        // than tuned until it usually does not.
        $timeLimitMs = 600_000;
        $config = PackingConfig::balanced($timeLimitMs);
        $deadline = Deadline::ofMilliseconds($timeLimitMs);

        $solution = (new MaximalSpaceSolver())->packOne(
            $box, 1, $items, $config, new SearchStats(), $deadline
        );

        self::assertFalse(
            $deadline->expired(),
            'the deadline fired, so this run measured the host rather than the space budget'
        );
        self::assertSame([], $solution->unpacked);
        self::assertCount(200, $solution->state->placements);
        self::assertPhysicallySound($solution->state);
    }

    public static function testEveryFreePointIsStillCoveredAfterCarving(): void
    {
        // The decisive property of a maximal-space decomposition: carving may not lose
        // room. Sampled on a lattice across the container.
        $obstacles = [self::solid(20, 20, 0, 30, 30, 100), self::solid(70, 0, 0, 30, 100, 40)];
        $spaces = SpaceSubtraction::subtractAll([self::space(0, 0, 0, 100, 100, 100)], $obstacles);
        for ($x = 0; $x < 100; $x += 7) {
            for ($y = 0; $y < 100; $y += 7) {
                for ($z = 0; $z < 100; $z += 13) {
                    $point = new Point($x, $y, $z);
                    $blocked = false;
                    foreach ($obstacles as $obstacle) {
                        $blocked = $blocked || $obstacle->containsPoint($point);
                    }
                    if ($blocked) {
                        continue;
                    }
                    $covered = false;
                    foreach ($spaces as $space) {
                        $covered = $covered
                            || (new AxisAlignedBox($space->origin, $space->dimensions))->containsPoint($point);
                    }
                    self::assertTrue($covered, "lost free point {$x},{$y},{$z}");
                }
            }
        }
    }

    // ------------------------------------------------------------------- solvers

    /** @return list<array{0:string,1:object}> */
    private static function solvers(): array
    {
        return [
            ['extreme_points', new ExtremePointSolver()],
            ['layer', new LayerSolver()],
            ['grid', new GridSolver()],
            ['maximal_spaces', new MaximalSpaceSolver()],
            ['exact_small', new ExactSmallSolver()],
        ];
    }

    public static function testEverySolverFillsAnExactlyDivisibleContainer(): void
    {
        $box = Container::create('c', Dimensions::mm(200, 200, 200));
        $items = self::instances('cube', 100, 100, 100, ['quantity' => 4]);
        foreach (self::solvers() as [$name, $solver]) {
            $solution = $solver->packOne($box, 1, $items, PackingConfig::balanced(), new SearchStats(), self::generous());
            self::assertCount(4, $solution->state->placements, $name);
            self::assertSame([], $solution->unpacked, $name);
            self::assertPhysicallySound($solution->state);
        }
    }

    public static function testEverySolverRespectsAnObstacle(): void
    {
        $post = new Obstacle('post', new AxisAlignedBox(new Point(0, 0, 0), Dimensions::mm(50, 50, 100)));
        $box = Container::create('c', Dimensions::mm(100, 100, 100), obstacles: [$post]);
        $items = self::instances('a', 40, 40, 40, ['quantity' => 2]);
        foreach (self::solvers() as [$name, $solver]) {
            $solution = $solver->packOne($box, 1, $items, PackingConfig::balanced(), new SearchStats(), self::generous());
            self::assertPhysicallySound($solution->state);
        }
    }

    public static function testAMultiBoxObstacleBlocksEveryOneOfItsBoxes(): void
    {
        // A wheel-arch-style union: both boxes must be avoided, not just
        // the first one an obstacle happened to be constructed with.
        $near = new AxisAlignedBox(new Point(0, 0, 0), Dimensions::mm(40, 100, 100));
        $far = new AxisAlignedBox(new Point(Length::mm(60)->ticks, 0, 0), Dimensions::mm(40, 100, 100));
        $arch = new Obstacle('arch', $near, [$far]);
        $box = Container::create('c', Dimensions::mm(100, 100, 100), obstacles: [$arch]);
        $items = self::instances('gap-filler', 20, 100, 100);
        $solution = (new ExtremePointSolver())->packOne($box, 1, $items, PackingConfig::balanced(), new SearchStats(), self::generous());
        self::assertCount(1, $solution->state->placements);
        $placed = $solution->state->placements[0]->envelopeBox();
        self::assertFalse($placed->intersects($near));
        self::assertFalse($placed->intersects($far));
    }

    public static function testEverySolverReportsWhatItCouldNotPlace(): void
    {
        $box = Container::create('c', Dimensions::mm(100, 100, 100));
        $items = self::instances('cube', 90, 90, 90, ['quantity' => 3]);
        foreach (self::solvers() as [$name, $solver]) {
            $solution = $solver->packOne($box, 1, $items, PackingConfig::balanced(), new SearchStats(), self::generous());
            $placed = array_map(static fn($p): string => $p->instance->id(), $solution->state->placements);
            $unpacked = array_map(static fn($i): string => $i->id(), $solution->unpacked);
            $accounted = array_merge($placed, $unpacked);
            sort($accounted);
            self::assertSame(['cube#1', 'cube#2', 'cube#3'], $accounted, $name);
            self::assertSame([], array_intersect($placed, $unpacked), $name);
        }
    }

    // ------------------------------------------------------------- lattice solver

    public static function testTheLatticeAppliesToOneGeometricallyFungibleProfile(): void
    {
        self::assertTrue((new GridSolver())->supports(self::instances('a', 10, 10, 10, ['quantity' => 4])));
        self::assertFalse((new GridSolver())->supports(array_merge(
            self::instances('a', 10, 10, 10), self::instances('b', 20, 20, 20))));
        self::assertFalse((new GridSolver())->supports([]));
    }

    public static function testTheLatticeAdmitsADeclaredTypeThatIsARotationOfAnother(): void
    {
        // Two declared types whose dimensions are 90-degree rotations
        // of each other, with full rotation freedom, are the same physical item for
        // lattice purposes -- a real catalog pattern (the same carton under two SKUs).
        self::assertTrue((new GridSolver())->supports(array_merge(
            self::instances('a', 6, 12, 20, ['quantity' => 11]), self::instances('b', 12, 6, 20))));
    }

    public static function testTheLatticeKeepsDifferentDeclaredNestingTypesOutOfOneColumn(): void
    {
        // Nesting permits physical overlap only within one declared item type. Equal
        // profiles previously borrowed the first type's 60mm lattice step and placed
        // the second type illegally above it in this 160mm-high container.
        $box = Container::create('c', Dimensions::mm(100, 100, 160));
        $nesting = ['nestingHeight' => Length::mm(40), 'allowedRotations' => [Rotation::LWH]];
        $items = [
            ...self::instances('a', 100, 100, 100, $nesting),
            ...self::instances('b', 100, 100, 100, $nesting),
        ];
        $solver = new GridSolver();

        self::assertFalse($solver->supports($items));
        $solution = $solver->packOne(
            $box, 1, $items, PackingConfig::fast(), new SearchStats(), self::generous(),
        );

        self::assertCount(1, $solution->state->placements);
        self::assertCount(1, $solution->unpacked);
        self::assertPhysicallySound($solution->state);
    }

    public static function testALatticeNestsADeepColumnInPairs(): void
    {
        // A third 120mm cup sunk 100mm into the second would reach 80mm into the first,
        // and only an adjacent pair may overlap, so each pair is 140mm tall.
        $nesting = ['quantity' => 5, 'nestingHeight' => Length::mm(100), 'allowedRotations' => [Rotation::LWH]];
        $heights = static function (int $room) use ($nesting): array {
            $solution = (new GridSolver())->packOne(
                Container::create('c', Dimensions::mm(100, 100, $room)), 1,
                self::instances('cup', 100, 100, 120, $nesting), PackingConfig::fast(), new SearchStats(), self::generous(),
            );
            self::assertOnlyAdjacentPairsNest($solution->state);
            return array_map(static fn($placement): int => intdiv($placement->position->z, 16000), $solution->state->placements);
        };

        self::assertSame([0, 20, 140, 160, 280], $heights(400));
        self::assertSame([0, 20, 140, 160], $heights(399));
    }

    public static function testALatticeChainsAColumnNestingAtMostHalfItsHeight(): void
    {
        $nesting = ['quantity' => 3, 'nestingHeight' => Length::mm(50), 'allowedRotations' => [Rotation::LWH]];
        $solution = (new GridSolver())->packOne(
            Container::create('c', Dimensions::mm(100, 100, 200)), 1,
            self::instances('cup', 100, 100, 100, $nesting), PackingConfig::fast(), new SearchStats(), self::generous(),
        );

        self::assertSame([0, 800000, 1600000], array_map(static fn($placement): int => $placement->position->z, $solution->state->placements));
        self::assertOnlyAdjacentPairsNest($solution->state);
    }

    public static function testTwelveRotationEquivalentItemsSplitAcrossTwoTypesStillShareOneContainer(): void
    {
        $box = Container::create('c', Dimensions::mm(25, 36, 21));
        $a = self::instances('a', 6, 12, 20, ['quantity' => 11]);
        $b = self::instances('b', 12, 6, 20);
        $solution = (new GridSolver())->packOne($box, 1, [...$a, ...$b], PackingConfig::balanced(), new SearchStats(), self::generous());

        self::assertSame([], $solution->unpacked);
        self::assertCount(12, $solution->state->placements);
        foreach ($solution->state->placements as $placement) {
            // The invariant a mixed-declared-type lattice must never break: the
            // stored rotation, applied to that instance's own declared dimensions,
            // must reproduce the physical box actually placed -- not a rotation
            // borrowed from a different declared type sharing the same lattice.
            self::assertEquals($placement->instance->item->dimensions->rotated($placement->rotation), $placement->dimensions);
        }
    }

    public static function testTheLatticeFallsBackRatherThanPlacingMixedTypesAtTheWrongSize(): void
    {
        // packOne is not only ever reached through the orchestrator's pre-filter -- a
        // caller naming solvers explicitly, or a future extension, could hand it a
        // mixed-type list directly. Without its own guard it would place every item at
        // the first item's envelope size, which is silently wrong geometry, not merely
        // a missed placement.
        $box = Container::create('c', Dimensions::mm(100, 100, 100));
        $small = self::instances('small', 20, 20, 20, ['quantity' => 2]);
        $big = self::instances('big', 80, 80, 80);
        $solution = (new GridSolver())->packOne($box, 1, [...$small, ...$big], PackingConfig::balanced(), new SearchStats(), self::generous());

        foreach ($solution->state->placements as $placement) {
            self::assertEquals($placement->instance->item->dimensions->rotated($placement->rotation), $placement->dimensions);
        }
    }

    public static function testTheLatticeKeepsAnItemThatRefusesItsOwnGroupOnTheFloor(): void
    {
        // Every lattice edge joins two items of one type, so a type whose list omits its
        // own group caps the lattice at one layer; accepting it restores the column.
        $box = Container::create('c', Dimensions::mm(100, 100, 100));
        $refusing = self::instances('a', 40, 40, 40, ['quantity' => 8, 'stackingGroup' => 'A', 'acceptsStackingGroups' => ['B']]);
        $solution = (new GridSolver())->packOne($box, 1, $refusing, PackingConfig::fast(), new SearchStats(), self::generous());
        foreach ($solution->state->placements as $placement) {
            self::assertSame(0, $placement->envelopeOrigin->z);
        }
        self::assertPhysicallySound($solution->state);
        $accepting = self::instances('a', 40, 40, 40, ['quantity' => 8, 'stackingGroup' => 'A', 'acceptsStackingGroups' => ['A']]);
        $stacked = (new GridSolver())->packOne($box, 1, $accepting, PackingConfig::fast(), new SearchStats(), self::generous());
        self::assertTrue(max(array_map(static fn($p) => $p->envelopeOrigin->z, $stacked->state->placements)) > 0);
        $other = self::instances('b', 40, 40, 40, ['stackingGroup' => 'B']);
        self::assertFalse((new GridSolver())->supports([...self::instances('a', 40, 40, 40, ['stackingGroup' => 'A']), ...$other]));
    }

    public static function testBlockSearchDelegatesWhenAnItemDeclaresAStackingGroupList(): void
    {
        $box = Container::create('box', Dimensions::mm(100, 100, 200), quantity: 1);
        $items = [...self::instances('a', 100, 100, 100, ['acceptsStackingGroups' => ['A']]),
                  ...self::instances('b', 100, 100, 100, ['stackingGroup' => 'B'])];
        $solution = (new HomogeneousBlockSolver())->packOne($box, 1, $items, PackingConfig::quality(), new SearchStats(), self::generous());
        self::assertSame(1, count($solution->state->placements));
        self::assertSame(1, count($solution->unpacked));
        self::assertPhysicallySound($solution->state);
    }

    public static function testTheLatticeKeepsNonStackableItemsOnTheFloor(): void
    {
        // A regular stack cannot express a per-item rule, so the rule is folded into the
        // layer count before any placement is made.
        $box = Container::create('c', Dimensions::mm(100, 100, 100));
        $items = self::instances('flat', 40, 40, 40, ['quantity' => 8, 'stackable' => false]);
        $solution = (new GridSolver())->packOne($box, 1, $items, PackingConfig::fast(), new SearchStats(), self::generous());

        foreach ($solution->state->placements as $placement) {
            self::assertSame(0, $placement->envelopeOrigin->z);
        }
        self::assertPhysicallySound($solution->state);
    }

    public static function testTheLatticeHonoursAFloorOnlyItem(): void
    {
        $box = Container::create('c', Dimensions::mm(100, 100, 100));
        $items = self::instances('f', 40, 40, 40, ['quantity' => 8, 'mustBeOnFloor' => true]);
        $solution = (new GridSolver())->packOne($box, 1, $items, PackingConfig::fast(), new SearchStats(), self::generous());
        foreach ($solution->state->placements as $placement) {
            self::assertSame(0, $placement->envelopeOrigin->z);
        }
    }

    public static function testTheLatticeIsAllOrNothingForAGroup(): void
    {
        // Half a group in a container is worse than none of it.
        $box = Container::create('c', Dimensions::mm(100, 100, 100));
        $items = self::instances('kit', 90, 90, 90, ['quantity' => 2, 'group' => 'kit']);
        $solution = (new GridSolver())->packOne($box, 1, $items, PackingConfig::fast(), new SearchStats(), self::generous());

        self::assertSame([], $solution->state->placements);
        self::assertCount(2, $solution->unpacked);
    }

    public static function testTheLatticeRespectsAPayloadCeiling(): void
    {
        $box = Container::create('c', Dimensions::mm(200, 200, 200), maxPayload: '2 kg');
        $items = self::instances('w', 100, 100, 100, ['quantity' => 8, 'weight' => '1 kg']);
        $solution = (new GridSolver())->packOne($box, 1, $items, PackingConfig::fast(), new SearchStats(), self::generous());
        self::assertCount(2, $solution->state->placements);
    }

    public static function testTheMaterializedLatticeCapsAUniformColumnByCumulativeTopLoad(): void
    {
        $box = Container::create('c', Dimensions::mm(100, 100, 1000));
        $items = self::instances('rated', 100, 100, 100, [
            'quantity' => 10, 'weight' => '1 kg', 'maxTopLoad' => '2 kg',
        ]);

        $solution = (new GridSolver())->packOne(
            $box, 1, $items, PackingConfig::fast(requirePlacementCoordinates: true),
            new SearchStats(), self::generous(),
        );

        self::assertCount(3, $solution->state->placements);
        self::assertCount(7, $solution->unpacked);
        self::assertSame(
            [0, Length::mm(100)->ticks, Length::mm(200)->ticks],
            array_map(static fn(Placement $placement): int => $placement->envelopeOrigin->z, $solution->state->placements),
        );
        self::assertNull(LoadCalculator::overloaded(LoadCalculator::units($solution->state->placements)));
    }

    public static function testTheCompactLatticeUsesTheSameCumulativeTopLoadCap(): void
    {
        $box = Container::create('c', Dimensions::mm(100, 100, 1000));
        $items = self::instances('rated', 100, 100, 100, [
            'quantity' => 10, 'weight' => '1 kg', 'maxTopLoad' => '2 kg',
        ]);

        $solution = (new GridSolver())->packOne(
            $box, 1, $items, PackingConfig::fast(requirePlacementCoordinates: false),
            new SearchStats(), self::generous(),
        );

        self::assertSame([], $solution->state->placements);
        self::assertNotNull($solution->state->latticeSummary);
        self::assertSame(3, $solution->state->latticeSummary->count);
        self::assertCount(7, $solution->unpacked);
        $expanded = $solution->state->latticeSummary->expand($items);
        self::assertNull(LoadCalculator::overloaded(LoadCalculator::units($expanded)));
    }

    public static function testTheLatticeNestsIdenticalItemsReducingTheStackedHeight(): void
    {
        // A 100mm item nesting 40mm into the one below only advances the stack by
        // 60mm per layer, fitting a third layer into a 220mm container that would
        // otherwise only ever hold two at the full 100mm step.
        $box = Container::create('c', Dimensions::mm(100, 100, 220));
        $items = self::instances('crate', 100, 100, 100, ['quantity' => 10, 'nestingHeight' => Length::mm(40)]);
        $solution = (new GridSolver())->packOne($box, 1, $items, PackingConfig::fast(), new SearchStats(), self::generous());
        self::assertCount(3, $solution->state->placements);
        $zs = array_values(array_unique(array_map(static fn($p) => $p->envelopeOrigin->z, $solution->state->placements)));
        sort($zs);
        self::assertSame([0, Length::mm(60)->ticks, Length::mm(120)->ticks], $zs);
        $boundary = new AxisAlignedBox(new Point(0, 0, 0), $box->innerDimensions);
        foreach ($solution->state->placements as $p) {
            self::assertTrue($boundary->contains($p->envelopeBox()));
        }
    }

    public static function testGeneralSolverUsesExactNestedVolumeAtTheReserveBoundary(): void
    {
        $box = Container::create('c', Dimensions::mm(100, 100, 200), voidFillReserveRatio: 0.25);
        $items = self::instances('crate', 100, 100, 100, ['quantity' => 2, 'nestingHeight' => Length::mm(50)]);

        // A reserve disables the closed-form lattice, so this reaches the general
        // solver's inside-envelope point and exact append-volume admission.
        $solution = (new GridSolver())->packOne(
            $box,
            1,
            $items,
            PackingConfig::fast(),
            new SearchStats(),
            self::generous(),
        );

        self::assertCount(2, $solution->state->placements);
        self::assertSame(
            [0, Length::mm(50)->ticks],
            array_map(static fn($p) => $p->envelopeOrigin->z, $solution->state->placements),
        );
        self::assertSame(
            BigInt::divide(
                BigInt::multiply($box->innerDimensions->volumeString(), '3'),
                '4',
            ),
            $solution->state->usedVolume,
        );
    }

    public static function testNestingHeightReducesToTheOrdinaryLatticeWhenUnset(): void
    {
        $box = Container::create('c', Dimensions::mm(100, 100, 220));
        $items = self::instances('crate', 100, 100, 100, ['quantity' => 10]);
        $solution = (new GridSolver())->packOne($box, 1, $items, PackingConfig::fast(), new SearchStats(), self::generous());
        self::assertCount(2, $solution->state->placements);
    }

    public static function testTheLatticeDefersToTheGeneralSolverWhenAStackDensityLimitIsSet(): void
    {
        // Its single-layer heuristic only ever reasons about one item resting on one
        // other, never the cumulative load a tall column presses through its own
        // footprint, so it must hand off rather than silently ignore the limit.
        $box = Container::create('c', Dimensions::mm(1000, 1000, 300), maxStackDensity: '500 kg');
        $items = self::instances('cube', 1000, 1000, 100, ['quantity' => 3, 'weight' => '400 kg']);
        $solution = (new GridSolver())->packOne($box, 1, $items, PackingConfig::balanced(), new SearchStats(), self::generous());
        self::assertCount(1, $solution->state->placements);
    }

    // ------------------------------------------------ quantity compression

    public static function testTheLatticeIgnoresRequirePlacementCoordinatesByDefault(): void
    {
        $box = Container::create('c', Dimensions::mm(1000, 1000, 1000));
        $items = self::instances('cube', 100, 100, 100, ['quantity' => 50]);
        $default = (new GridSolver())->packOne($box, 1, $items, PackingConfig::fast(), new SearchStats(), self::generous());
        $explicitTrue = (new GridSolver())->packOne($box, 1, $items, PackingConfig::fast(requirePlacementCoordinates: true), new SearchStats(), self::generous());
        self::assertNull($default->state->latticeSummary);
        self::assertNull($explicitTrue->state->latticeSummary);
        self::assertCount(50, $default->state->placements);
        self::assertCount(50, $explicitTrue->state->placements);
    }

    public static function testTheLatticeCompactFastPathBuildsNoPerItemPlacement(): void
    {
        // The whole point of this path: opting out of coordinates must not construct
        // one Placement per instance.
        $box = Container::create('c', Dimensions::mm(3000, 3000, 3000));
        $items = self::instances('cube', 100, 100, 100, ['quantity' => 10_000]);
        $solution = (new GridSolver())->packOne($box, 1, $items, PackingConfig::fast(requirePlacementCoordinates: false), new SearchStats(), self::generous());
        self::assertSame([], $solution->state->placements);
        self::assertNotNull($solution->state->latticeSummary);
        self::assertSame(10_000, $solution->state->latticeSummary->count);
        self::assertSame([], $solution->unpacked);
    }

    public static function testTheLatticeCompactFastPathReconstructsIdenticalPlacements(): void
    {
        $box = Container::create('c', Dimensions::mm(370, 370, 370));
        $items = self::instances('cube', 100, 100, 100, ['quantity' => 137]);
        $compact = (new GridSolver())->packOne($box, 1, $items, PackingConfig::fast(requirePlacementCoordinates: false), new SearchStats(), self::generous());
        $expanded = (new GridSolver())->packOne($box, 1, $items, PackingConfig::fast(), new SearchStats(), self::generous());
        self::assertSame(count($expanded->state->placements), $compact->state->latticeSummary->count);
        $rebuilt = $compact->state->latticeSummary->expand($items);
        self::assertEquals($expanded->state->placements, $rebuilt);
    }

    public static function testTheLatticeCompactFastPathNeverEngagesWithNestingHeight(): void
    {
        $box = Container::create('c', Dimensions::mm(100, 100, 220));
        $items = self::instances('crate', 100, 100, 100, ['quantity' => 10, 'nestingHeight' => Length::mm(40)]);
        $solution = (new GridSolver())->packOne($box, 1, $items, PackingConfig::fast(requirePlacementCoordinates: false), new SearchStats(), self::generous());
        self::assertNull($solution->state->latticeSummary);
        self::assertCount(3, $solution->state->placements);
    }

    /** @return list<array{0:int,1:int,2:int}> */
    private static function latticeSummaryCases(): array
    {
        return [[100, 100, 1], [200, 100, 7], [300, 200, 47], [170, 130, 900], [1000, 1000, 3000]];
    }

    public static function testLatticeSummaryAggregatesMatchBruteForceExpansion(): void
    {
        // Cross-checks the closed-form LatticeSummary aggregates -- weight, used
        // volume, top height, centre of mass -- against the existing per-placement
        // functions run over a full expansion, across shapes exercising a partial top
        // layer, a partial top row, and an exact fit.
        foreach (self::latticeSummaryCases() as [$length, $width, $quantity]) {
            $box = Container::create('c', Dimensions::mm($length, $width, 5000));
            $items = self::instances('cube', 100, 100, 50, ['quantity' => $quantity, 'weight' => '2 kg']);
            $compact = (new GridSolver())->packOne($box, 1, $items, PackingConfig::fast(requirePlacementCoordinates: false), new SearchStats(), self::generous());
            $summary = $compact->state->latticeSummary;
            self::assertNotNull($summary);
            $expanded = $summary->expand($items);

            $bruteWeight = 0;
            foreach ($expanded as $p) { $bruteWeight += $p->instance->weight()->ticks; }
            self::assertSame($bruteWeight, $summary->totalWeightTicks());
            self::assertSame(\Packvium\Domain\Nesting::usedVolume($expanded), $summary->usedVolumeString());
            $bruteMaxZ = 0;
            foreach ($expanded as $p) { $bruteMaxZ = max($bruteMaxZ, $p->envelopeBox()->z2()); }
            self::assertSame($bruteMaxZ, $summary->maxZTicks());
            $inner = $box->innerDimensions;
            self::assertSame(
                \Packvium\Domain\CentreOfMass::offsetPpm($inner, $expanded),
                $summary->centreOfMassOffsetPpm($inner->length->ticks, $inner->width->ticks),
            );
        }
    }

    // --------------------------------------------------------------- exact search

    public static function testIsBetterStatePrefersMoreItemsRegardlessOfVolume(): void
    {
        $box = Container::create('c', Dimensions::mm(200, 200, 200));
        [$big] = self::instances('big', 150, 150, 150);
        [$smallA, $smallB] = self::instances('small', 20, 20, 20, ['quantity' => 2]);
        $fewerButBigger = self::extend(new ContainerState($box, 1), $big);
        $moreButSmaller = self::extend(self::extend(new ContainerState($box, 2), $smallA), $smallB);
        self::assertTrue(ExactSmallSolver::isBetterState($moreButSmaller, $fewerButBigger));
        self::assertFalse(ExactSmallSolver::isBetterState($fewerButBigger, $moreButSmaller));
    }

    public static function testIsBetterStateBreaksAnItemCountTieByPlacedVolume(): void
    {
        // The bug this closes: a branch-and-bound search that only compared item
        // counts could let more search time replace a well-arranged tie with a
        // worse-arranged one, silently discarding the two objective keys (unused
        // volume, stack height) it never looked at.
        $box = Container::create('c', Dimensions::mm(200, 200, 200));
        [$small] = self::instances('small', 20, 20, 20);
        [$big] = self::instances('big', 80, 80, 80);
        $smallerState = self::extend(new ContainerState($box, 1), $small);
        $biggerState = self::extend(new ContainerState($box, 2), $big);
        self::assertTrue(ExactSmallSolver::isBetterState($biggerState, $smallerState));
        self::assertFalse(ExactSmallSolver::isBetterState($smallerState, $biggerState));
    }

    public static function testIsBetterStateDoesNotReplaceAnEqualState(): void
    {
        $box = Container::create('c', Dimensions::mm(200, 200, 200));
        [$item] = self::instances('a', 50, 50, 50);
        $state = self::extend(new ContainerState($box, 1), $item);
        self::assertFalse(ExactSmallSolver::isBetterState($state, $state));
    }

    public static function testExactEqualCountBoundKeepsALargerRemainingItemReachable(): void
    {
        $box = Container::create('c', Dimensions::mm(10, 10, 10));
        [$small] = self::instances('small', 4, 10, 10);
        [$large] = self::instances('large', 7, 10, 10);

        $solution = (new ExactSmallSolver())->packOne(
            $box, 1, [$small, $large], PackingConfig::exactSmall(), new SearchStats(), self::generous(),
        );

        self::assertSame(['large'], array_map(
            static fn(Placement $placement): string => $placement->instance->item->id,
            $solution->state->placements,
        ));
        self::assertSame(['small'], array_map(
            static fn(ItemInstance $item): string => $item->item->id,
            $solution->unpacked,
        ));
    }

    public static function testTheExactSolverRanksVolumeFirstWhenTheObjectiveDoes(): void
    {
        $box = Container::create('c', Dimensions::mm(10, 10, 10));
        $items = [...self::instances('small', 3, 10, 10, ['quantity' => 2]), ...self::instances('large', 8, 10, 10)];

        foreach (['default' => ['small', 'small'], 'maximum_volume' => ['large']] as $objective => $kept) {
            $solution = (new ExactSmallSolver())->packOne(
                $box, 1, $items, new PackingConfig(profile: SolverProfile::ExactSmall, objective: $objective),
                new SearchStats(), self::generous(),
            );
            $ids = array_map(static fn(Placement $placement): string => $placement->instance->item->id, $solution->state->placements);
            sort($ids);
            self::assertSame($kept, $ids, $objective);
        }
    }

    public static function testIsBetterStateComparesPlacedPhysicalVolumeExactlyBeyondFloatPrecision(): void
    {
        $twoToThe53 = 9_007_199_254_740_992;
        $smallDimensions = new Dimensions(new Length($twoToThe53), new Length(1), new Length(1));
        $largeDimensions = new Dimensions(new Length($twoToThe53 + 1), new Length(1), new Length(1));
        $box = Container::create('c', new Dimensions(new Length($twoToThe53 + 2), new Length(2), new Length(2)));
        $origin = new Point(0, 0, 0);
        [$smallItem] = Item::create('small', $smallDimensions)->instances();
        [$largeItem] = Item::create('large', $largeDimensions)->instances();
        $smallState = new ContainerState($box, 1);
        $largeState = new ContainerState($box, 2);
        $smallState->addDirect(new Placement($smallItem, $origin, Rotation::LWH, $smallDimensions, $origin, $smallDimensions));
        $largeState->addDirect(new Placement($largeItem, $origin, Rotation::LWH, $largeDimensions, $origin, $largeDimensions));

        self::assertSame($smallDimensions->volumeScore(), $largeDimensions->volumeScore());
        self::assertTrue(BigInt::compare($largeDimensions->volumeString(), $smallDimensions->volumeString()) > 0);
        self::assertTrue(ExactSmallSolver::isBetterState($largeState, $smallState));
        self::assertFalse(ExactSmallSolver::isBetterState($smallState, $largeState));
    }

    public static function testInactiveSupportDiagnosisDoesNotReplayAGridContainer(): void
    {
        $box = Container::create('c', Dimensions::mm(100, 100, 100), quantity: 1);
        $items = self::instances('cube', 100, 100, 100, ['quantity' => 2]);
        $config = PackingConfig::fast();
        $solution = (new GridSolver())->packOne($box, 1, $items, $config, new SearchStats(), self::generous());
        self::assertCount(1, $solution->state->placements);
        self::assertCount(1, $solution->unpacked);

        // A deliberately non-Placement sentinel makes any attempted state replay fail.
        // The inactive SupportConstraint must be classified before the packed scene is
        // touched, so this asserts operation behaviour without a wall-clock threshold.
        $packed = new PackedContainer($box, 1, [new \stdClass()]);
        $diagnose = new ReflectionMethod(SolverOrchestrator::class, 'supportIsTheBlocker');
        $diagnose->setAccessible(true);
        self::assertFalse($diagnose->invoke(
            new SolverOrchestrator(), $solution->unpacked[0], [$packed], $config,
        ));
    }

    public static function testTheExactSolverRefusesAnOrderBeyondItsLimit(): void
    {
        $box = Container::create('c', Dimensions::mm(1_000, 1_000, 1_000));
        $items = self::instances('a', 10, 10, 10, ['quantity' => 9]);
        self::assertThrows(InvalidArgumentException::class, static fn() => (new ExactSmallSolver())
            ->packOne($box, 1, $items, new PackingConfig(exactItemLimit: 8), new SearchStats(), self::generous()));
    }

    public static function testACompletedDiscreteExactSearchDoesNotClaimGlobalExhaustiveness(): void
    {
        // Candidate enumeration is not a certificate for the public objective vector.
        $box = Container::create('c', Dimensions::mm(200, 200, 200));
        $items = self::instances('cube', 100, 100, 100, ['quantity' => 4]);
        $solution = (new ExactSmallSolver())
            ->packOne($box, 1, $items, PackingConfig::exactSmall(), new SearchStats(), self::generous());
        self::assertFalse($solution->exhaustive);
    }

    public static function testAGreedyGroupBatchForfeitsTheExhaustivenessClaim(): void
    {
        // A multi-item batch is placed greedily rather than enumerated, so the tree is
        // no longer a complete search of the placement space.
        $box = Container::create('c', Dimensions::mm(200, 200, 200));
        $items = self::instances('kit', 100, 100, 100, ['quantity' => 2, 'group' => 'kit']);
        $solution = (new ExactSmallSolver())
            ->packOne($box, 1, $items, PackingConfig::exactSmall(), new SearchStats(), self::generous());
        self::assertFalse($solution->exhaustive);
    }

    public static function testContainerStateIncrementalPlacementSignature(): void
    {
        $box = Container::create('c', Dimensions::mm(300, 300, 300));
        $state = new ContainerState($box, 1);
        self::assertSame('', $state->placementSignature());

        $items = self::instances('item', 100, 100, 100, ['quantity' => 2]);
        $p1 = new Placement(
            $items[0],
            new Point(0, 0, 0),
            Rotation::LWH,
            $items[0]->item->dimensions,
            new Point(0, 0, 0),
            $items[0]->item->dimensions,
            1.0
        );
        $state->add($p1);
        $expected1 = $items[0]->id() . '@0,0,0';
        self::assertSame($expected1, $state->placementSignature());

        $p2 = new Placement(
            $items[1],
            new Point(100 * 16000, 0, 0),
            Rotation::LWH,
            $items[1]->item->dimensions,
            new Point(100 * 16000, 0, 0),
            $items[1]->item->dimensions,
            1.0
        );
        $state->add($p2);
        $expected2 = $expected1 . '|' . $items[1]->id() . '@1600000,0,0';
        self::assertSame($expected2, $state->placementSignature());

        // Cloning preserves signature and branches independently
        $clone = $state->copy();
        self::assertSame($expected2, $clone->placementSignature());

        // Reflection test for BeamPacker::signature
        $sigMethod = new ReflectionMethod(BeamPacker::class, 'signature');
        self::assertSame($expected2, $sigMethod->invoke(null, $state));
    }

    public static function testDirectPlacementsBuildSignatureOnlyWhenRequested(): void
    {
        $box = Container::create('c', Dimensions::mm(300, 100, 100));
        $items = self::instances('item', 100, 100, 100, ['quantity' => 2]);
        $state = new ContainerState($box, 1);
        foreach ($items as $index => $item) {
            $origin = new Point($index * 1600000, 0, 0);
            $state->addDirect(new Placement(
                $item, $origin, Rotation::LWH, $item->dimensions(), $origin, $item->dimensions()
            ));
        }
        $expected = $items[0]->id() . '@0,0,0|' . $items[1]->id() . '@1600000,0,0';
        self::assertSame($expected, $state->placementSignature());
        self::assertSame($expected, $state->copy()->placementSignature());
    }

    public static function testNumericLookingContainerIdsTieBreakByCodePointNotByNumericValue(): void
    {
        // Two identical containers differ only by id; "10" precedes "9" by code point,
        // as in the other engines, though 9 < 10 as numbers.
        $items = [Support::item('9', 100, 100, 100), Support::item('10', 100, 100, 100)];
        $containers = [
            Support::box('9', 100, 100, 100, ['quantity' => 1]),
            Support::box('10', 100, 100, 100, ['quantity' => 1]),
        ];
        foreach ([PackingConfig::balanced(), PackingConfig::quality()] as $config) {
            $result = Support::pack($items, $containers, $config);
            self::assertSame(
                ['10', '9'],
                array_map(static fn($c): string => $c->container->id, $result->containers),
            );
        }
    }

    public static function testASupportDiagnosticThatRunsOutOfBudgetGivesNoVerdictInsteadOfThrowing(): void
    {
        // The post-solve "was support the blocker?" replay has its own budget; when a
        // search inside it is cut, the diagnostic must stay silent, not escape `pack()`.
        $scorer = new class implements CandidateScorer {
            public function score(ContainerState $state, Point $point, Dimensions $envelope): array
            {
                throw new TimeLimitReached();
            }
        };
        $box = Support::box('box', 200, 200, 200);
        $item = Support::item('cube', 50, 50, 50);
        $method = new ReflectionMethod(SolverOrchestrator::class, 'supportIsTheBlocker');
        $method->setAccessible(true);

        $verdict = $method->invoke(
            new SolverOrchestrator(candidateScorer: $scorer),
            $item->instances()[0],
            [new PackedContainer($box, 1, [])],
            new PackingConfig(minimumSupportRatio: 0.5),
        );

        self::assertFalse($verdict);
    }
}
