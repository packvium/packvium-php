<?php
declare(strict_types=1);
namespace Packvium\Simulation;

/**
 * Baseline and treatment did not run the identical order corpus, in the same order. Comparing
 * them would not isolate the effect of the version pin, so it is refused rather than compared.
 */
final class MismatchedOrderCorpusException extends ScenarioException {}
