<?php
/**
 * Prove a carton change is better before you publish it.
 *
 * Run it:
 *
 *     php examples/intelligence.php
 *
 * Every other example asks the engine to pack one shipment. This one asks a different
 * question, the one that comes up when you already pack well and want to change something:
 * is the new carton set actually an improvement, and how would I know?
 *
 * Four calls answer it, and none of them returns a single blended number. A score that folds
 * cost and utilisation together can name a "winner" that is worse on the axis you actually
 * care about, so what you get back is a per-order Pareto report: which orders improved, which
 * regressed, and which genuinely traded one axis for another.
 *
 * Nothing here reads the clock or the network. The scenarios are pinned to catalog versions
 * you supply, so the same comparison replays to the same answer next year.
 */
declare(strict_types=1);

require dirname(__DIR__) . '/autoload.php';

use Packvium\Holdout\Holdout;
use Packvium\Holdout\OrderEvaluationArtifact;
use Packvium\Holdout\SupportingEvidenceInHoldoutException;
use Packvium\Holdout\ValidationVerdict;
use Packvium\Outcomes\OutcomeEvent;
use Packvium\Outcomes\OutcomeEventType;
use Packvium\Outcomes\OutcomeLedger;
use Packvium\Recommendations\Recommendations;
use Packvium\Simulation\OrderRunResult;
use Packvium\Simulation\ScenarioVersionPin;
use Packvium\Simulation\Simulation;

const RULE = '==============================================================================';

// Two carton sets over the same five orders. You would measure these by packing each order
// twice; they are written out here so the example has nothing to hide.
//
// `cost_minor` is in cents and lower is better. `utilisation` is filled volume over container
// volume and higher is better. Order 5 is the interesting one: the proposed cartons cannot
// pack it at all.
const MEASURED = [
    'order-1' => ['baseline' => [1240, 0.71], 'treatment' => [1120, 0.76]],
    'order-2' => ['baseline' => [980, 0.68], 'treatment' => [910, 0.72]],
    'order-3' => ['baseline' => [1500, 0.80], 'treatment' => [1600, 0.83]],
    'order-4' => ['baseline' => [2100, 0.64], 'treatment' => [1890, 0.69]],
    'order-5' => ['baseline' => [1350, 0.70], 'treatment' => null],
];

// Both directions are stated explicitly. There is no default, because guessing that runtime
// or cost is "higher is better" would silently invert the whole report.
const HIGHER_IS_BETTER = ['cost_minor' => false, 'utilisation' => true];

function section(string $title): void
{
    echo RULE, "\n", $title, "\n", RULE, "\n\n";
}

/** @param list<string> $lines */
function say(array $lines): void
{
    foreach ($lines as $line) {
        echo $line === '' ? "\n" : "  {$line}\n";
    }
}

/**
 * An evaluator for one arm. In your code this calls the packer; here it replays the
 * measurements above so the example teaches the comparison and not the packing.
 */
function arm(string $name): Closure
{
    return static function (string $orderId, ScenarioVersionPin $versionPin) use ($name): OrderRunResult {
        $measured = MEASURED[$orderId][$name];
        if ($measured === null) {
            return new OrderRunResult($orderId, false, [], 'no carton in the proposed set fits this order');
        }
        return new OrderRunResult($orderId, true, ['cost_minor' => (float) $measured[0], 'utilisation' => $measured[1]]);
    };
}

// A pin is what makes a comparison replayable: it names the catalog version each arm was run
// against rather than whatever is current when you happen to run it.
$baselinePin = new ScenarioVersionPin(1);
$treatmentPin = new ScenarioVersionPin(2);
$orderIds = array_keys(MEASURED);

section('1. Two scenarios, compared order by order');

$baseline = Simulation::runScenario('current-cartons', $baselinePin, $orderIds, arm('baseline'));
$treatment = Simulation::runScenario('proposed-cartons', $treatmentPin, $orderIds, arm('treatment'));

foreach (Simulation::compareScenarios($baseline, $treatment, HIGHER_IS_BETTER) as $report) {
    say([$report->winner !== null
        ? "{$report->profile}: {$report->winner}"
        : "{$report->profile}: no winner — " . implode(' and ', $report->paretoOptimal) . ' are both Pareto-optimal']);
}
say([
    '',
    'order-3 has no winner because the trade-off is real: the proposed cartons cost',
    'more and pack denser. A blended score would have picked one and hidden that.',
    '',
    'order-5 names `baseline` as winner for a duller reason — the proposed cartons',
    'produced no answer there, so there was only one candidate to be optimal. That',
    'is not a baseline win, and the next step is careful not to count it as one.',
    '',
]);

section('2. A proposal, or an explicit refusal to make one');

// The paired cohort is four orders out of five, so confidence is 0.8. Ask for more than the
// evidence supports and you get null rather than a proposal with a caveat attached.
$constraints = ['no placement the validator would reject'];
$strict = Recommendations::proposeRecommendation('rec-cartons-2024', 'adopt the proposed carton set',
    $baseline, $treatment, $constraints, 'republish catalog version 1', 4, 0.9);
say([
    'minimum_confidence=0.9 -> ' . var_export($strict, true),
    'Four of five orders are comparable, so confidence is 0.80 and the bar is not',
    'met. `null` is the whole answer: there is no low-confidence proposal to weigh.',
    '',
]);

$recommendation = Recommendations::proposeRecommendation('rec-cartons-2024', 'adopt the proposed carton set',
    $baseline, $treatment, $constraints, 'republish catalog version 1', 4, 0.75);
if ($recommendation === null) {
    throw new LogicException('the paired cohort meets both floors, so a proposal is expected');
}
say([
    "minimum_confidence=0.75 -> {$recommendation->recommendationId}",
    'supported by: ' . implode(', ', $recommendation->supportingOrderIds),
    sprintf('confidence:   %.2f', $recommendation->confidence),
]);
foreach ($recommendation->expectedDeltas as $delta) {
    say([sprintf('  %-12s %8.3f -> %8.3f', $delta->metric, $delta->baselineMean, $delta->treatmentMean)]);
}
say([
    '',
    'order-5 is absent from the supporting orders. A delta is a paired comparison,',
    'so an order only one arm could pack contributes to neither mean.',
    '',
]);

section('3. Replay against history the proposal has never seen');

// The ledger is append-only and records what actually happened to a shipment. Its timestamps
// are what a holdout split is made of.
//
// Each event type accepts a closed set of fields and nothing else -- `damage` takes a reason
// and a severity, not a carton id. A ledger that accepted arbitrary payloads would be a log;
// the point of this one is that a replay can rely on what it finds there.
$shipped = OutcomeEventType::ACTUAL_CARTON;
$history = [
    ['order-1', $shipped, 100, ['carton_id' => 'box-a', 'catalog_version' => 1]],
    ['order-2', $shipped, 120, ['carton_id' => 'box-a', 'catalog_version' => 1]],
    ['shipment-101', $shipped, 900, ['carton_id' => 'box-b', 'catalog_version' => 1]],
    ['shipment-102', $shipped, 910, ['carton_id' => 'box-a', 'catalog_version' => 1]],
    ['shipment-103', $shipped, 920, ['carton_id' => 'box-c', 'catalog_version' => 1]],
    ['shipment-104', $shipped, 930, ['carton_id' => 'box-b', 'catalog_version' => 1]],
    // A real bad outcome under the carton that actually shipped. It is reported against the
    // baseline and never credited to the treatment, because it happened.
    ['shipment-104', OutcomeEventType::DAMAGE, 940, ['reason_code' => 'crushed_corner', 'severity' => 'minor']],
];
$ledger = new OutcomeLedger();
foreach ($history as $index => [$decisionId, $eventType, $recordedAt, $payload]) {
    $ledger->record(new OutcomeEvent('e' . ($index + 1), $decisionId, $eventType, $payload, $recordedAt));
}

$replayed = [
    'shipment-101' => ['baseline' => [1400, 0.66], 'treatment' => [1210, 0.73]],
    'shipment-102' => ['baseline' => [1150, 0.74], 'treatment' => [1180, 0.77]],
    // Cheaper under the proposed cartons -- and unstackable, which the validator catches.
    'shipment-103' => ['baseline' => [1600, 0.62], 'treatment' => [1050, 0.81]],
    'shipment-104' => ['baseline' => [990, 0.69], 'treatment' => [940, 0.71]],
];
$invalid = ['shipment-103/treatment' => ['unsupported_item']];

// Re-pack one historical decision under whichever carton set the pin names. The request/result
// pair is what the validator is handed. It deliberately carries no score, so nothing it decides
// can be influenced by how good the packing looked.
$replay = static function (string $decisionId, ScenarioVersionPin $versionPin) use ($baselinePin, $replayed): OrderEvaluationArtifact {
    $name = $versionPin === $baselinePin ? 'baseline' : 'treatment';
    [$cost, $utilisation] = $replayed[$decisionId][$name];
    $run = new OrderRunResult($decisionId, true, ['cost_minor' => (float) $cost, 'utilisation' => $utilisation]);
    return new OrderEvaluationArtifact($run, ['decision_id' => $decisionId], ['arm' => $name]);
};

// Your own independent check, run over the packing rather than over its score.
$validator = static function (array $request, array $result) use ($invalid): ValidationVerdict {
    $codes = $invalid["{$request['decision_id']}/{$result['arm']}"] ?? [];
    return new ValidationVerdict($codes === [], $codes);
};

$evaluation = Holdout::evaluateOnHistory($recommendation, $ledger,
    ['order-1', 'order-2', 'shipment-101', 'shipment-102', 'shipment-103', 'shipment-104'],
    $baselinePin, $treatmentPin, $replay, $validator, HIGHER_IS_BETTER, 500);

say([
    'split_at=500 — required, with no default, because how much history is enough',
    'is a claim about your business that this library cannot make for you.',
    '',
    'training: ' . implode(', ', $evaluation->trainingDecisionIds),
    'held out: ' . implode(', ', $evaluation->holdoutDecisionIds),
    '',
]);
foreach ($evaluation->decisions as $decision) {
    $note = '';
    if ($decision->treatmentCodes !== []) {
        $note = '  (treatment rejected: ' . implode(', ', $decision->treatmentCodes) . ')';
    } elseif ($decision->baselineRealisedRisk !== []) {
        $note = '  (baseline actually suffered: ' . implode(', ', $decision->baselineRealisedRisk) . ')';
    }
    say([sprintf('  %-14s %s%s', $decision->decisionId, $decision->verdict, $note)]);
}
say([
    '',
    "improved {$evaluation->improved()}, regressed {$evaluation->regressed()}, "
        . "traded off {$evaluation->tradedOff()}, unpackable {$evaluation->unpackable()}",
    '',
    "shipment-104's note is negative evidence about the baseline, not a reason the",
    'treatment won. Damage, returns, repacks and operator overrides happened under',
    'the carton that actually shipped, so they are reported against that arm and',
    'never credited to the one that was never tried.',
    '',
    'shipment-103 is the one to read twice. The proposed cartons packed it for 1050',
    'against 1600 and denser besides — and the independent validator rejected the',
    'placement, so it counts as a regression. There is no cost at which a packing',
    'your validator refuses becomes an improvement; the metrics are discarded, not',
    'discounted.',
    '',
]);

section('4. A proposal cannot be scored on its own evidence');

// Move the split earlier and order-1 -- which the recommendation cites -- lands in the held-out
// set. That is marking your own homework, so it is refused rather than reported.
try {
    Holdout::evaluateOnHistory($recommendation, $ledger, ['order-1', 'shipment-101'],
        $baselinePin, $treatmentPin, $replay, $validator, HIGHER_IS_BETTER, 50);
} catch (SupportingEvidenceInHoldoutException $refusal) {
    say(["refused: {$refusal->getMessage()}"]);
}
say([
    '',
    'The refusal is the feature. A holdout score is worth exactly as much as the',
    'separation between the evidence that produced the proposal and the evidence',
    'that tests it, and nothing else in the call can enforce that separation.',
]);
