<?php
declare(strict_types=1);
namespace Packvium\Holdout;

use Packvium\Simulation\OrderRunResult;

/**
 * One arm's run of one decision, plus the request/result pair an independent check reads.
 * A run summary alone cannot be validated, so the pair is required: the validator is given
 * the packing, not a summary of it.
 */
final class OrderEvaluationArtifact
{
    /**
     * @readonly
     * @var \Packvium\Simulation\OrderRunResult
     */
    public $run;
    /**
     * @readonly
     * @var mixed
     */
    public $request;
    /**
     * @readonly
     * @var mixed
     */
    public $result;
    /**
     * @param mixed $request
     * @param mixed $result
     */
    public function __construct(
        OrderRunResult $run,
        $request,
        $result
    ) {
        $this->run = $run;
        $this->request = $request;
        $this->result = $result;
        if ($request === null || $result === null) {
            throw new \InvalidArgumentException(
                'a holdout artifact must carry the request/result pair the validator reads; '
                . 'a run summary alone cannot be independently validated',
            );
        }
    }
}
