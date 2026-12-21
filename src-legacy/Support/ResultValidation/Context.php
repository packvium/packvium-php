<?php
declare(strict_types=1);
namespace Packvium\Support\ResultValidation;

/** The parts of the request every per-item check reads. */
final class Context
{
    /** @var Ordered<ItemSpec> */
    public $items;
    /** @var Ordered<ContainerSpec> */
    public $containers;
    /** @var int|string */
    public $clearance;
    /** @var list<array<string,mixed>> every participating policy rule, in citation order */
    public $policyRules;
    /** @var list<array<string,mixed>> the participating `require_container_tag` rules */
    public $rules;

    /** @param Ordered<ItemSpec> $items @param Ordered<ContainerSpec> $containers @param int|string $clearance @param list<array<string,mixed>> $policyRules */
    public function __construct(Ordered $items, Ordered $containers, $clearance, array $policyRules)
    {
        $this->items = $items;
        $this->containers = $containers;
        $this->clearance = $clearance;
        $this->policyRules = $policyRules;
        $this->rules = PolicyRules::containerTagSubset($policyRules);
    }
}
