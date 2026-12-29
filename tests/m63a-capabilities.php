<?php
declare(strict_types=1);
require dirname(__DIR__).'/m1/bootstrap.php';

use Trademinator\Client\M6\{Capabilities, Registry};

function capabilityCheck(bool $ok, string $label): void
{
    if (!$ok) { throw new RuntimeException('FAIL '.$label); }
    echo 'PASS '.$label.PHP_EOL;
}
function inventory(array $actual, array $expected, string $label): void
{
    $actual = array_values(array_unique($actual)); sort($actual);
    $expected = array_values(array_unique($expected)); sort($expected);
    capabilityCheck($actual === $expected, $label.'; added='.implode(',',array_diff($actual,$expected)).'; removed='.implode(',',array_diff($expected,$actual)));
}
function source(string $path): string { return file_get_contents(dirname(__DIR__).'/'.$path); }
function literals(string $source): array
{
    preg_match_all("/'([^']+)'/", $source, $matches);
    return $matches[1];
}
$catalogue = Registry::capabilities();
$errors = Capabilities::violations($catalogue);
capabilityCheck($errors === [], 'Catalogue schema, registry contracts and hierarchy: '.implode('; ', $errors));
$rows = array_column($catalogue['capabilities'], null, 'id');
capabilityCheck(count($rows) === count($catalogue['capabilities']), 'Unique capability identities');
foreach ($rows as $row) {
    foreach ($row['evidence'] as $evidence) {
        capabilityCheck(is_file(dirname(__DIR__).'/'.$evidence['path'])
            && str_contains(source($evidence['path']), $evidence['needle']), $row['id'].' evidence '.$evidence['path']);
    }
    capabilityCheck($row['interfaces']['telegram']['status'] !== 'implemented'
        && $row['interfaces']['text']['status'] !== 'implemented', $row['id'].' does not claim unreleased interfaces');
}
// Every Foundation dispatch branch and delegated read operation must be in the registry.
$foundation = source('m6/Foundation.php');
preg_match_all("/case '([^']+)'/", $foundation, $cases);
$read = substr($foundation, strpos($foundation, 'public function read('), strpos($foundation, 'public function request(')-strpos($foundation, 'public function read('));
preg_match_all("/^            ((?:'[^']+'(?:,\s*)?)+)\s*=>/m", $read, $arms);
$handlers = $cases[1];
foreach ($arms[1] as $arm) { $handlers = [...$handlers, ...literals($arm)]; }
inventory($handlers, array_keys(Registry::describe()), 'Foundation handlers map exactly to registered commands');
// Inventory accepted top-level CLI commands, not every nested service name in Application.
$main = source('m1/Application.php');
$first = strpos($main, "if (\$command === 'run') {");
$second = strpos($main, "if (\$command === 'run') {", $first+1);
$head = substr($main, 0, $second);
preg_match_all("/".preg_quote('$command','/')."\s*===\s*'([^']+)'/", $head, $singles);
$local = $singles[1];
preg_match_all("/in_array\(".preg_quote('$command','/').",\s*\[([^]]+)\]/", $head, $groups);
foreach ($groups[1] as $group) { $local = [...$local, ...literals($group)]; }
preg_match("/if \(!in_array\(".preg_quote('$command','/').",\[([^]]+)\]/", $main, $maintenance);
$local = [...$local, ...literals($maintenance[1])];
$paper = source('m4/Application.php');
preg_match_all("/case '(paper-[^']+)'/", $paper, $paperCases);
$local = [...$local, ...$paperCases[1], 'paper-help','paper-models','paper-history'];
inventory($local, array_column(array_filter($rows, static fn($row)=>isset($row['local_command'])), 'local_command'), 'Current CLI inventory; future Text UI stays separate');
// All literal browser RPCs and queued actions must name a registered service.
foreach (glob(dirname(__DIR__).'/m6/web/*.js') as $file) {
    if (str_ends_with($file, 'lightweight-charts.js')) { continue; }
    $js = file_get_contents($file);
    preg_match_all("/(?:rpc\(\s*|command\s*:\s*)'([a-z][a-z._]+)'/", $js, $calls);
    foreach (array_unique($calls[1]) as $command) {
        capabilityCheck(isset($rows['rpc.'.$command]), basename($file).' maps browser command '.$command);
    }
}
$fixture = json_decode(source('tests/fixtures/m63a-telegram-only.json'), true, 64, JSON_THROW_ON_ERROR);
$changed = $catalogue;
foreach ($changed['capabilities'] as &$row) {
    if ($row['id'] !== $fixture['id']) { continue; }
    $row['interfaces']['telegram'] = $row['interfaces']['web'];
    $row['interfaces']['telegram']['status'] = 'implemented';
    $row['remote_evidence'] = ['isolated-negative-fixture'];
    $row['interfaces']['web']['status'] = $fixture['web_status'];
}
unset($row);
capabilityCheck(in_array($fixture['expected_error'], Capabilities::violations($changed), true), 'Telegram-only failing fixture is rejected');
// A future implementation needs both parity and explicit release evidence.
foreach (['actions','scopes','batches','fields','formats','guards','format_fields','remote_evidence','remote_allowed'] as $dimension) {
    $changed = $catalogue;
    foreach ($changed['capabilities'] as &$row) {
        if ($row['id'] !== 'rpc.status') { continue; }
        $row['interfaces']['telegram'] = $row['interfaces']['web'];
        $row['interfaces']['telegram']['status'] = 'implemented';
        $row['remote_evidence'] = ['isolated-positive-fixture'];
        capabilityCheck(Capabilities::violations($changed) === [], 'Equivalent future Telegram fixture passes before '.$dimension.' mutation');
        if ($dimension === 'guards') { $row['interfaces']['telegram']['guards'] = []; }
        elseif ($dimension === 'format_fields') { $row['interfaces']['telegram']['format_fields']['screen'][] = 'secret'; }
        elseif ($dimension === 'remote_evidence') { unset($row['remote_evidence']); }
        elseif ($dimension === 'remote_allowed') { $row['remote_allowed'] = false; }
        else { $row['interfaces']['telegram'][$dimension][] = 'telegram-only'; }
    }
    unset($row);
    capabilityCheck(Capabilities::violations($changed) !== [], 'Reject Telegram widening or missing proof: '.$dimension);
}
foreach (['missing_command','extra_command','proof','parameters','text_mapping','format_disclosure','duplicate'] as $mutation) {
    $changed = $catalogue;
    foreach ($changed['capabilities'] as $index => &$row) {
        if ($row['id'] !== 'rpc.status') { continue; }
        if ($mutation === 'missing_command') { unset($changed['capabilities'][$index]); }
        elseif ($mutation === 'extra_command') { $row['command'] = 'unregistered'; }
        elseif ($mutation === 'proof') { $row['proof'] = 'none'; }
        elseif ($mutation === 'parameters') { $row['parameters'][] = 'unchecked'; }
        elseif ($mutation === 'text_mapping') { $row['interfaces']['text']['status'] = 'unavailable'; }
        elseif ($mutation === 'format_disclosure') { unset($row['interfaces']['web']['format_fields']['screen']); }
        elseif ($mutation === 'duplicate') { $changed['capabilities'][] = $row; }
        break;
    }
    unset($row);
    capabilityCheck(Capabilities::violations($changed) !== [], 'Reject catalogue drift: '.$mutation);
}
// Inventory metadata cannot make either future interface executable.
foreach (array_keys(Registry::describe()) as $command) {
    foreach (['telegram','text'] as $interface) {
        $denied = false;
        try { Registry::validate($command, [], $interface); }
        catch (RuntimeException $error) { $denied = $error->getMessage() === 'unknown_command'; }
        capabilityCheck($denied, 'Catalogue grants no '.$interface.' access to '.$command);
    }
}
$gaps = Capabilities::gaps($catalogue);
capabilityCheck(count($gaps) === 7, 'Seven remaining planned gaps stay visible and disabled');
echo 'PASS '.count($rows).' capabilities; '.count(Registry::describe()).' protocol commands; '.count($gaps).' planned parity gaps'.PHP_EOL;
