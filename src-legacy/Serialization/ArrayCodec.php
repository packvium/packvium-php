<?php
declare(strict_types=1);
namespace Packvium\Serialization;
use ArithmeticError;
use InvalidArgumentException;
use Packvium\Algorithm\EffortBudget;
use Packvium\Config\{PackingConfig,SolverProfile};
use Packvium\Domain\{Axle,AxisAlignedBox,Compression,Container,Dimensions,FixedPlacement,HullShape,Item,MadeToMeasure,Obstacle,OverhangLimit,Point,RateTable,Rotation,ShapeType};
use Packvium\Extension\ExtensionRegistry;
use Packvium\Packer;
use Packvium\Policy\PolicyRuleSet;
use Packvium\Result\PackingResult;
use Packvium\Support\{FixedPlacementShape,JsonValue,MeasureReading,ObjectRefusal,RequestRules};
use Packvium\Unit\{Length,Weight};
use Throwable;
use TypeError;
use ValueError;
final class ArrayCodec
{
    // Each limit by value, as admission read it: `1000.0` is the integer 1000 (JavaScript cannot tell them apart).
    private static function effortBudget(?array $r):?EffortBudget{if($r===null)return null;$limit=static function (string $name) use ($r): ?int {
        return isset($r[$name])?\Packvium\Support\JsonValue::integer($r[$name]):null;
    };
        return new EffortBudget($limit('max_candidates_evaluated'),$limit('max_placement_attempts'),$limit('max_search_nodes'),$limit('max_restarts'));}
    /** @return array{0:Axle,1:Axle}|null */
    private static function axles(?array $r,string $unit):?array{if($r===null)return null;[$front,$rear]=$r;return [new Axle(Length::parse($front['position'],$unit),isset($front['max_load'])?Weight::parse($front['max_load']):null),new Axle(Length::parse($rear['position'],$unit),isset($rear['max_load'])?Weight::parse($rear['max_load']):null)];}
    /**
     * Public request fields this engine does not implement yet, by the scope they appear in.
     *
     * Empty today, and that is the point: the lists exist so that adding a public field to
     * the schema before this engine implements it is a *rejection* rather than a silent
     * omission. `pack()` reads the keys it knows and ignores the rest, so without this guard
     * an unimplemented field would produce a confident answer computed as though the caller
     * had never sent it -- indistinguishable, from the outside, from an engine that honoured
     * it. The JavaScript fallback has carried the same table since it was the only engine
     * behind on features; this is its counterpart, so a staged rollout works the same way in
     * every implementation.
     *
     * A name added here must also be recorded in `conformance/public-field-matrix.json` with
     * a `rejected:unsupported_feature` support level for PHP, which is what makes the
     * conformance corpus assert the rejection instead of merely tolerating it.
     *
     * @var array<string,list<string>>
     */
    public const UNSUPPORTED_FIELDS=[
        // `fixed_placements` left this list in 1.4.0, when this engine gained seeding,
        // admission and the fixed-placement validator rule (docs/PLAN-REVISIONS.md).
        'request'=>[],'configuration'=>[],
        // `hull_vertices`, `compression_ratio` and `max_compression_pressure_kpa` left this
        // list in, when PHP gained both the solver behaviour and the independent
        // validation the staged rollout requires. Rust and the JavaScript fallback still
        // carry them.
        // `access_directions` left this list in, which wired the reserved field
        // through to `StopAccessibilityConstraint` in all four engines at once, and
        // `pallet_overhang_limit` in, which did the same for the pallet deck.
        'item'=>[],'container'=>[]];

    /**
     * `item.shape_type` values this engine does not implement.
     *
     * Empty since: this engine implements every value the schema defines. The guard
     * stays because the next reserved value will need it, and because `rejectUnsupported`
     * takes its lists as parameters precisely so it remains testable when they are empty.
     *
     * Presence is the wrong test for this one field: `rigid_cuboid` is the default and is
     * implemented, so a caller that spells the default out must be served, not refused.
     * What is unimplemented is a *value*, and the refusal has to name it -- an engine that
     * packed a `convex_hull` item as its bounding box would return a plan that looks valid
     * and does not physically fit.
     *
     * @var list<string>
     */
    public const UNSUPPORTED_SHAPE_TYPES=[];

    /**
     * @param array<string,list<string>> $unsupported
     *
     * The lists are a parameter rather than read from the constant directly so the guard
     * itself is testable. With every list empty -- the correct state whenever this engine is
     * caught up -- a test can only prove that nothing is rejected, which is equally true of
     * a guard that does nothing at all.
     */
    public static function rejectUnsupported(array $data,?array $unsupported=null,?array $shapeTypes=null):void
    {
        $unsupported = $unsupported ?? self::UNSUPPORTED_FIELDS;
        $shapeTypes = $shapeTypes ?? self::UNSUPPORTED_SHAPE_TYPES;
        // Keyed by name, not appended per occurrence: fifty containers carrying one
        // unimplemented field are one complaint, not fifty.
        $found=[];
        // Top-level scope: a block such as `policy` describes the whole request rather
        // than one item or container, so no per-entry loop below would ever see it.
        foreach($unsupported['request']??[] as $key){
            if(array_key_exists($key,$data))$found[$key]=true;
        }
        // A block of the wrong type is the request rules' refusal to make, with its pointer;
        // this guard only has to stay quiet about it.
        $configuration=is_array($data['configuration']??null)?$data['configuration']:[];
        foreach($unsupported['configuration']??[] as $key){
            if(array_key_exists($key,$configuration))$found["configuration.{$key}"]=true;
        }
        foreach(['item'=>'items','container'=>'containers'] as $scope=>$collection){
            foreach(self::entries($data,$collection) as $entry){
                if(!is_array($entry))continue;
                foreach($unsupported[$scope]??[] as $key){
                    if(array_key_exists($key,$entry))$found["{$scope}.{$key}"]=true;
                }
            }
        }
        foreach(self::madeToMeasureCombinations($data) as $name)$found[$name]=true;
        foreach(self::palletOverhangCombinations($data) as $name)$found[$name]=true;
        foreach(self::entries($data,'items') as $entry){
            if(!is_array($entry))continue;
            $shape=$entry['shape_type']??null;
            if(is_string($shape)&&in_array($shape,$shapeTypes,true))
                $found["item.shape_type={$shape}"]=true;
        }
        if($found===[])return;
        $names=array_keys($found);
        sort($names);
        throw new UnsupportedFeatureException(
            'unsupported_feature: the PHP engine does not yet implement '.implode(', ',$names)
            .'; the request was rejected instead of silently ignoring public fields'
        );
    }

    /**
     * The made-to-measure combinations 1.6 refuses (D10, docs/MADE-TO-MEASURE-CONTAINERS.md).
     * Each reads a container dimension or position the fabricated box does not keep. Checked on
     * the raw request, before any request error. O(containers + fixed placements).
     *
     * @param array<string,mixed> $data
     * @return list<string>
     */
    public static function madeToMeasureCombinations(array $data):array
    {
        $found=[];$measured=[];
        foreach(self::entries($data,'containers') as $entry){
            if(!is_array($entry)||($entry['made_to_measure']??null)===null)continue;
            if(is_string($entry['id']??null))$measured[$entry['id']]=true;
            if(($entry['axles']??null)!==null)$found['container.made_to_measure+axles']=true;
            $obstacles=$entry['obstacles']??null;
            if(JsonValue::isList($obstacles)&&$obstacles!==[])$found['container.made_to_measure+obstacles']=true;
        }
        $fixed=$data['fixed_placements']??null;
        if($measured!==[]&&is_array($fixed)){
            foreach($fixed as $entry){
                $type=is_array($entry)?($entry['container_type']??null):null;
                if(is_string($type)&&isset($measured[$type])){$found['fixed_placements+container.made_to_measure']=true;break;}
            }
        }
        return array_keys($found);
    }

    /**
     * The combinations a pallet with an overhang limit refuses. Obstacles and axles
     * are positioned in the declared frame the widened frame moves; doors and route corridors
     * would need a wall the overhang crosses; a reserve is a share of a volume the limit leaves
     * undefined; a made-to-measure box has no deck. A flat bag is refused beside it as a request
     * error instead. Checked on the raw request. O(items + containers).
     *
     * @param array<string,mixed> $data
     * @return list<string>
     */
    public static function palletOverhangCombinations(array $data):array
    {
        $found=[];$pallets=false;
        foreach(self::entries($data,'containers') as $entry){
            if(!is_array($entry)||($entry['pallet_overhang_limit']??null)===null)continue;
            $pallets=true;
            $directions=$entry['access_directions']??null;
            $obstacles=$entry['obstacles']??null;
            $reserve=$entry['void_fill_reserve_ratio']??null;
            $present=['access_directions'=>JsonValue::isList($directions)&&$directions!==[],'axles'=>($entry['axles']??null)!==null,
                'made_to_measure'=>($entry['made_to_measure']??null)!==null,'obstacles'=>JsonValue::isList($obstacles)&&$obstacles!==[],
                'void_fill_reserve_ratio'=>(is_int($reserve)||is_float($reserve))&&$reserve>0];
            foreach($present as $name=>$set)if($set)$found["container.pallet_overhang_limit+{$name}"]=true;
        }
        if($pallets)
            foreach(self::entries($data,'items') as $item)
                if(is_array($item)&&($item['stop_index']??null)!==null){$found['container.pallet_overhang_limit+item.stop_index']=true;break;}
        return array_keys($found);
    }

    /** @return array<array-key,mixed> a collection to scan, or nothing when it is not one */
    /**
     * The output unit a request without `output.length_unit` is written in: the
     * request's own `units.length`, spelt as the schema's output code, so `Inches` is `in`.
     * A unit no output code names -- the internal `tick` -- gives `mm`, the default of both blocks.
     */
    private static function outputLengthCode(string $requestUnit):string
    {
        $multiplier=Length::multiplier($requestUnit);
        foreach(['mm','cm','m','in','ft'] as $code)if(Length::multiplier($code)===$multiplier)return $code;
        return 'mm';
    }
    private static function entries(array $data,string $collection):array{$entries=$data[$collection]??[];return is_array($entries)?$entries:[];}

    /**
     * Solve a JSON request decoded with `json_decode(..., true)`.
     *
     * A request no engine may answer is refused with `InvalidRequestException` (or its
     * subclass `FixedPlacementException`) naming the bad value: first the schema's rules over
     * the raw JSON, then -- for anything those rules do not name -- whatever failed while the
     * model was built, as reason `invalid_value`. The solve itself is never wrapped, so a
     * solver defect is never dressed up as the caller's mistake.
     *
     * @param mixed $data
     */
    public static function pack($data):array
    {
        return self::packed($data,false);
    }

    /**
     * `pack`, with each container's `placements` a one-pass generator of the same arrays
     * (`PackingResult::toStreamedArray`): what `bin/packvium` hands `PrettyJsonStream`, so
     * the answer's placements are never all held at once.
     *
     * @param mixed $data
     */
    public static function packStreamed($data):array
    {
        return self::packed($data,true);
    }

    /** @param mixed $data */
    private static function packed($data,bool $streamPlacements):array
    {
        if(!is_array($data)||($data!==[]&&JsonValue::isList($data)))throw new InvalidRequestException('wrong_type','','must be an object');
        self::rejectUnsupported($data);
        RequestRules::check($data);
        try{[$config,$references,$extensions,$items,$containers,$fixed]=self::model($data);}
        catch(InvalidArgumentException|TypeError|ValueError|ArithmeticError $error){throw self::asRequestError($error);}
        $unit=(string)($data['units']['length']??'mm');
        $out=$data['output']??[];
        $lengthUnit=$out['length_unit']??self::outputLengthCode($unit);
        $weightUnit=$out['weight_unit']??'g';
        $packed=self::solve(new Packer($config,$extensions),$items,$containers,$fixed,$data['currency']??null);
        $result=$streamPlacements?$packed->toStreamedArray($lengthUnit,$weightUnit):$packed->toArray($lengthUnit,$weightUnit);
        $result['catalog_versions_used']=$references;
        return $result;
    }

    /**
     * `Packer::pack` without its object check. `RequestRules::check` has passed this request,
     * and `RequestObjects` refuses only what those rules refuse, so the second walk could never
     * fire here. The solve stays private to `Packer`, keeping its public `pack` the
     * checked entry for object-built requests; the closure borrows its scope.
     *
     * @param list<Item> $items @param list<Container> $containers @param list<FixedPlacement> $fixed
     */
    private static function solve(Packer $packer,array $items,array $containers,array $fixed,?string $currency):PackingResult
    {
        $solve=\Closure::bind(static function (Packer $packer) use ($items, $containers, $fixed, $currency): PackingResult {
            return $packer->solve($items,$containers,$fixed,$currency);
        },null,Packer::class);
        return $solve($packer);
    }

    /**
     * The request's model, in the reference's order: configuration, catalog references,
     * policy, items, containers, fixed placements.
     *
     * @param array<string,mixed> $data
     * @return array{0:PackingConfig,1:list<array{catalog_id:string,version:int,effective_at:int,resolved_at:int}>,2:ExtensionRegistry,3:list<Item>,4:list<Container>,5:list<FixedPlacement>}
     */
    private static function model(array $data):array
    {
        $unit=(string)($data['units']['length']??'mm');
        $cfg=$data['configuration']??[];
        $profile=SolverProfile::from($cfg['solver_profile']??'balanced');
        $quality=$profile===SolverProfile::Quality;
        $config=new PackingConfig($profile, (int)($cfg['time_limit_ms']??1000), (int)($cfg['alternatives']??3), (int)($cfg['seed']??42), isset($cfg['max_containers'])?(int)$cfg['max_containers']:null, Length::parse($cfg['clearance']??0,$unit), (float)($cfg['minimum_support_ratio']??0), (int)($cfg['exact_item_limit']??7), (int)($cfg['multi_start_orders']??8), true, (int)($cfg['max_candidates_per_item']??($quality?16:1)), (int)($cfg['max_candidate_points']??4096), array_map('strval',$cfg['solvers']??[]), (string)($cfg['objective']??'default'), self::effortBudget($cfg['effort_budget']??null), isset($cfg['dimensional_weight_divisor'])?(int)$cfg['dimensional_weight_divisor']:null, (string)($cfg['dimensional_weight_length_unit']??'in'), (string)($cfg['dimensional_weight_weight_unit']??'lb'), (bool)($cfg['require_placement_coordinates']??true), 1, (int)($cfg['container_plan_beam_width']??($quality?16:1)), (int)($cfg['container_plan_node_limit']??($quality?100000:1)));
        $references=self::catalogVersionsUsed($data['catalog_versions_used']??[]);
        // Rules compile into this engine's own constraint pipeline rather than post-filtering
        // a chosen answer: an illegal candidate is rejected during search, so the packing
        // that wins was never allowed to be illegal in the first place.
        // No policy is no policy constraint, without compiling `PolicyRuleSet` to say so.
        $extensions=new ExtensionRegistry(($data['policy']??null)===null?[]:PolicyRuleSet::fromArray($data['policy'])->constraints());
        $items=array_map(function ($r) use ($unit) {
            return self::item($r,$unit);
        },$data['items']);
        $containers=array_map(function ($r) use ($unit) {
            return self::container($r,$unit);
        },$data['containers']);
        $fixed=self::fixedPlacements($data['fixed_placements']??null,$unit,$data['items']);
        return [$config,$references,$extensions,$items,$containers,$fixed];
    }

    /**
     * Whatever the rules did not name still reaches the caller as a request error. One that
     * already carries its own code -- a request, fixed-placement or unsupported-feature
     * refusal, or any exception with an `errorCode()` -- passes through unchanged.
     */
    private static function asRequestError(Throwable $error):Throwable
    {
        // A model's own refusal names a reason for the object API; these rules did not name
        // this value, and every engine reports that as `invalid_value` with no field.
        if($error instanceof ObjectRefusal)return new InvalidRequestException('invalid_value','',$error->detail(),$error);
        if($error instanceof InvalidRequestException||$error instanceof UnsupportedFeatureException||method_exists($error,'errorCode'))return $error;
        return new InvalidRequestException('invalid_value','',$error->getMessage(),$error);
    }

    /** @return list<array{catalog_id:string,version:int,effective_at:int,resolved_at:int}>
     * @param mixed $raw */
    private static function catalogVersionsUsed($raw):array
    {
        if(!is_array($raw)){throw new InvalidArgumentException('catalog_versions_used must be an array');}
        $required=['catalog_id','effective_at','resolved_at','version'];
        $seen=[];
        $references=[];
        foreach(array_values($raw) as $index=>$reference){
            if(!is_array($reference)){
                throw new InvalidArgumentException("catalog_versions_used[{$index}] must be an object");
            }
            $keys=array_keys($reference);
            sort($keys);
            if($keys!==$required){
                throw new InvalidArgumentException("catalog_versions_used[{$index}] must contain exactly the canonical fields");
            }
            $catalogId=$reference['catalog_id'];
            if(!is_string($catalogId)||$catalogId===''){
                throw new InvalidArgumentException("catalog_versions_used[{$index}].catalog_id must be non-empty");
            }
            if(isset($seen[$catalogId])){
                throw new InvalidArgumentException("catalog_versions_used contains ambiguous duplicate '{$catalogId}'");
            }
            $seen[$catalogId]=true;
            foreach(['version'=>1,'effective_at'=>0,'resolved_at'=>0] as $field=>$minimum){
                $value=$reference[$field];
                // A JSON integer past PHP_INT_MAX is decoded as a float, which no engine could echo.
                if(is_float($value)&&is_finite($value)&&$value>=(float)PHP_INT_MAX){
                    throw new InvalidArgumentException("catalog_versions_used[{$index}].{$field} must be <= ".PHP_INT_MAX);
                }
                $value=is_int($value)?$value:JsonValue::integer($value);
                if($value===null||$value<$minimum){
                    throw new InvalidArgumentException("catalog_versions_used[{$index}].{$field} must be >= {$minimum}");
                }
                $reference[$field]=$value;
            }
            $references[]=$reference;
        }
        return $references;
    }
    private static function item(array $r,string $unit):Item{$rot=array_map(function ($v) {
        return Rotation::from($v);
    },$r['allowed_rotations']??array_map(function ($x) {
        return $x;
    },Rotation::all()));return new Item((string)$r['id'],Dimensions::fromArray($r['dimensions'],$unit),Weight::parse($r['weight']??0), (int)($r['quantity']??1),$rot,(bool)($r['keep_upright']??false),(bool)($r['stackable']??true),(bool)($r['must_be_on_floor']??false),isset($r['max_top_load'])?Weight::parse($r['max_top_load']):null,(float)($r['minimum_support_ratio']??0),$r['group']??null,$r['tags']??[],$r['incompatible_tags']??[],(int)($r['priority']??0),$r['metadata']??[],isset($r['max_stacked_items'])?(int)$r['max_stacked_items']:null,$r['eligible_container_tags']??[],$r['ground_contact_rule']??null,isset($r['nesting_height'])?Length::parse($r['nesting_height'],$unit):null,isset($r['stop_index'])?(int)$r['stop_index']:null,isset($r['value'])?(int)$r['value']:null,
        ShapeType::from((string)($r['shape_type']??ShapeType::RIGID_CUBOID)),self::hullVertices($r['hull_vertices']??null,$unit),
        isset($r['compression_ratio'])?Compression::ratioToPpm((float)$r['compression_ratio']):null,
        isset($r['max_compression_pressure_kpa'])?(int)$r['max_compression_pressure_kpa']:null,
        $r['stacking_group']??null,$r['accepts_stacking_groups']??[]);}

    /**
     * Parse `hull_vertices` into the integer tick frame before any geometry runs.
     *
     * Coordinates go through `Length`, which refuses a negative value, so a hull crossing the
     * wire is authored as non-negative offsets from the corner of its own bounding box. A
     * library caller may still centre a hull wherever it likes -- `HullShape::rotate`
     * normalises either way -- but the wire keeps one convention so four engines cannot
     * disagree about where an item's frame starts.
     *
     * @return list<array{int,int,int}>|null
     */
    private static function hullVertices($raw,string $unit):?array
    {
        if($raw===null)return null;
        if(!is_array($raw))throw new InvalidArgumentException('hull_vertices must be a list of vertex objects');
        HullShape::admitVertexCount(count($raw));
        $out=[];
        foreach($raw as $vertex){
            if(!is_array($vertex)||!isset($vertex['x'],$vertex['y'],$vertex['z']))
                throw new InvalidArgumentException('each hull vertex must be an object with x, y and z');
            $out[]=[
                Length::parse($vertex['x'],$unit)->ticks,
                Length::parse($vertex['y'],$unit)->ticks,
                Length::parse($vertex['z'],$unit)->ticks,
            ];
        }
        return $out;
    }
    private static function point(array $r,string $unit):Point{return new Point(Length::parse($r['x']??0,$unit)->ticks,Length::parse($r['y']??0,$unit)->ticks,Length::parse($r['z']??0,$unit)->ticks);}
    /** A fixed placement's position, where a coordinate past an integer reads as `PHP_INT_MAX`. */
    private static function fixedPosition(array $r,string $unit):Point{return new Point(...array_map(static function (string $axis) use ($r, $unit): int {
        return MeasureReading::coordinateTicks($r[$axis]??0,$unit);
    },['x','y','z']));}
    private static function box(array $r,string $unit):AxisAlignedBox{return new AxisAlignedBox(self::point($r['origin']??[],$unit),Dimensions::fromArray($r['dimensions'],$unit));}
    /**
     * Absent or null is none. Answered here, so that a request without fixed placements never
     * compiles their shape checker. O(f) for f entries.
     *
     * @param mixed $raw
     * @param mixed $items the request's raw `items`, read for their hull types only past the guard
     * @return list<FixedPlacement>
     */
    private static function fixedPlacements($raw,string $unit,$items):array
    {
        if($raw===null)return [];
        return array_map(function ($r) use ($unit) {
            return self::fixedPlacement($r,$unit);
        },FixedPlacementShape::requireEntries($raw,$unit,FixedPlacementShape::hullItemTypes($items)));
    }

    /**
     * One entry `FixedPlacementShape` has already admitted, so every read here is exact: the
     * names are strings, the orientation a code, the instance an integer by value.
     *
     * @param array<string,mixed> $r
     */
    private static function fixedPlacement(array $r,string $unit):FixedPlacement{return new FixedPlacement($r['item_type'],$r['container_type'],self::fixedPosition($r['position']??[],$unit),Rotation::from($r['orientation']),isset($r['container_instance'])?(int)JsonValue::integer($r['container_instance']):1,$r['placement_id']??null);}
    private static function container(array $r,string $unit):Container{$obs=[];foreach($r['obstacles']??[] as $o){$additional=array_map(function ($b) use ($unit) {
        return self::box($b,$unit);
    },$o['additional_boxes']??[]);$obs[]=new Obstacle((string)$o['id'],self::box($o,$unit),$additional);}return new Container((string)$r['id'],Dimensions::fromArray($r['inner_dimensions'],$unit),isset($r['outer_dimensions'])?Dimensions::fromArray($r['outer_dimensions'],$unit):null,Weight::parse($r['tare_weight']??0),isset($r['max_payload'])?Weight::parse($r['max_payload']):null,(int)($r['cost_minor']??0),isset($r['quantity'])?(int)$r['quantity']:null,$obs,$r['tags']??[],isset($r['max_items'])?(int)$r['max_items']:null,$r['metadata']??[],(float)($r['void_fill_reserve_ratio']??0),array_map(static function ($v) {
        return (int)$v;
    },(array)($r['tag_limits']??[])),isset($r['max_stack_density'])?Weight::parse($r['max_stack_density']):null,self::axles($r['axles']??null,$unit),self::rateTable($r['rate_table']??null),array_map(static function ($d) {
        return (string)$d;
    },$r['access_directions']??[]),[],isset($r['deformable_boundary'])?(string)$r['deformable_boundary']['kind']:null,self::madeToMeasure($r['made_to_measure']??null,$unit),self::palletOverhangLimit($r['pallet_overhang_limit']??null,$unit),null,self::gussetDepth($r['deformable_boundary']??null,'side_gusset_depth',$unit),self::gussetDepth($r['deformable_boundary']??null,'bottom_gusset_depth',$unit),(string)($r['deformable_boundary']['orientation']??'flat'));}
    /** @param array<string,mixed>|null $r */
    private static function gussetDepth(?array $r,string $name,string $unit):?Length{return ($r[$name]??null)===null?null:new Length(MeasureReading::ticks($r[$name],Length::class,$unit));}
    /** @param array<string,mixed>|null $r */
    private static function palletOverhangLimit(?array $r,string $unit):?OverhangLimit{return $r===null?null:new OverhangLimit(new Length(MeasureReading::ticks($r['length'],Length::class,$unit)),new Length(MeasureReading::ticks($r['width'],Length::class,$unit)));}
    /** @param array<string,mixed>|null $r */
    private static function madeToMeasure(?array $r,string $unit):?MadeToMeasure
    {
        if($r===null)return null;
        $sides=static function($value)use($unit):array{
            if($value===null)return [0,0,0];
            return array_map(static function (string $axis) use ($value, $unit): int {
                return MeasureReading::ticks($value[$axis],Length::class,$unit);
            },['length','width','height']);
        };
        $tare=$r['tare_per_square_metre']??null;
        return new MadeToMeasure($sides($r['minimum']??null),$sides($r['increment']??null),(int)($r['cost_per_square_metre_minor']??0),$tare===null?0:MeasureReading::ticks($tare,Weight::class,'g'),$sides($r['outer_allowance']??null));
    }
    private static function rateTable($r):?RateTable{if($r===null)return null;if(!is_array($r)||!isset($r['weight_brackets_g'],$r['prices_minor'])||!is_array($r['weight_brackets_g'])||!is_array($r['prices_minor']))throw new InvalidArgumentException('rate_table requires non-empty weight_brackets_g and prices_minor');return new RateTable(array_map('intval',$r['weight_brackets_g']),array_map('intval',$r['prices_minor']),(int)($r['minimum_charge_minor']??0),(int)($r['fuel_surcharge_permille']??0),$r['currency']??null);}
}
