<?php
declare(strict_types=1);
namespace Trademinator\Client\M4;

use RuntimeException;
use Trademinator\Client\M1\Config;
use Trademinator\Client\M1\Paths;
use Trademinator\Client\M2\ServerApi;

/** Builds reproducible paper accounts from authenticated subscriptions and public rules. */
final class AutomaticSetup
{
    public static function discover(Config $config, Server $server, ?callable $feedFactory = null, ?callable $keepRunning = null, ?array $commercial = null): array
    {
        $catalog = ServerApi::validateMarkets($server->request('', 'markets'));
        $groups = []; $warnings = []; $plans = []; $feeds = []; $risk = null; $created = [];
        $information=\Trademinator\Client\M5\ExchangeInformation::fromServer($server);
        $feedFactory ??= static fn(string $exchange): object => new LiveFeed($exchange, $information, $server);
        foreach ($catalog as $row) {
            if (!$row['is_active']) { continue; }
            if ($commercial !== null && !\Trademinator\Client\M2\CommercialState::permits($commercial, $row['exchange'], $row['symbol'], 'paper_trading')) { continue; }
            if ($row['period'] === null || !preg_match('/^[A-Z0-9]{1,16}\/[A-Z0-9]{1,16}$/D', $row['symbol'])) {
                $warnings[] = ['exchange' => $row['exchange'], 'symbol' => $row['symbol'], 'reason' => 'Server has not selected a supported spot candle period.']; continue;
            }
            $groups[$row['exchange']][] = $row;
        }
        ksort($groups);
        $store = new Store($config->dataDir.'/paper');
        // Only the last published active set can be retained; archived ledgers
        // must not restart merely because a later discovery request failed.
        $previousIds = is_file($config->dataDir.'/paper/automatic-runs.json') ? $store->automaticIds() : [];
        try {
            foreach ($groups as $exchange => $subscriptions) {
                if ($keepRunning !== null && !$keepRunning()) { throw new RuntimeException('Automatic paper setup stopped.'); }
                $phase = 'existing_plan';
                try {
                    $token = $commercial === null ? '' : CommercialPaper::token($config, $commercial, $exchange);
                    $identities = array_map(self::identity(...), $subscriptions);
                    $completeRun = self::runId($exchange, $token === '' ? $identities : [...$identities, $token]);
                    if ($store->exists($completeRun)) {
                        $plans[] = ['enabled' => true, 'run_id' => $completeRun, ...$store->activeRun($completeRun)['config']];
                        continue;
                    }

                    $inventory = $token === '' ? null : CommercialPaper::inventory($config, $exchange, array_column($subscriptions, 'symbol'));
                    $risk ??= ServerApi::validateRisk($server->request('', 'risk-factor'));
                    $phase = 'public_metadata';
                    $feeds[$exchange] ??= $feedFactory($exchange);
                    $initialQuotes = []; $markets = []; $balances = []; $quotes = []; $readyIdentities = [];
                    foreach ($subscriptions as $subscription) {
                        if ($keepRunning !== null && !$keepRunning()) { throw new RuntimeException('Automatic paper setup stopped.'); }
                        $symbol = $subscription['symbol']; $period = $subscription['period'];
                        if (isset($markets[$symbol])) { throw new RuntimeException('Duplicate active subscriptions for '.$exchange.' '.$symbol.'. Review subscriptions on the Server.'); }
                        $periodMs = Application::periodMs($period);
                        $response = $server->request($subscription['subscription_id'], 'market'); $detail = $response['market'] ?? [];
                        if (($response['api_version'] ?? null) !== 1 || ($detail['subscription_id'] ?? null) !== $subscription['subscription_id']
                            || ($detail['exchange']['class'] ?? null) !== $exchange || ($detail['symbol'] ?? null) !== $symbol
                            || ($detail['period'] ?? null) !== $period || ($detail['active'] ?? false) !== true) {
                            throw new RuntimeException('Server market changed during setup; restart to refresh subscriptions.');
                        }
                        [$base, $quote] = explode('/', $symbol);
                        $phase = 'public_metadata';
                        $initial = $inventory['balances'][$quote] ?? ($commercial === null ? Decimal::value($detail['settings']['paper_initial_quote'] ?? null, true) : ($initialQuotes[$quote] ??= CommercialPaper::initialQuote($quote, $feeds[$exchange])));
                        try {
                            $rules = $feeds[$exchange]->rules($symbol);
                        } catch (\Trademinator\Client\M5\MarketRulesUnavailable $error) {
                            // Only incomplete public limits are pair-local. Never swallow
                            // permission, transport or metadata refresh failures.
                            if ($inventory !== null) { throw $error; }
                            $warnings[] = ['exchange'=>$exchange, 'symbol'=>$symbol, 'period'=>$period,
                                'phase'=>$phase, 'reason'=>$error->getMessage()];
                            continue;
                        }
                        $market = [...$rules, 'period_ms' => $periodMs,
                            'evaluation_ms' => max(1000, intdiv($periodMs, $config->checksPerCandle)), 'risk_factor' => $risk['risk_factor'],
                            'minimum_profit' => '0', 'volume_participation' => '0.01',
                            'intelligence' => ['subscription' => $subscription['subscription_id'], 'period' => $period,
                                'family' => 'production', 'source' => 'current', 'model_exchange' => $exchange, 'warmup' => 500]];
                        $phase = 'model_discovery';
                        try {
                            $resolved = IntelligenceSetup::resolve([
                                'account' => 'paper-'.$exchange, 'source_exchange' => $exchange, 'execution_exchange' => $exchange,
                                'reporting_currency' => $quote, 'balances' => [$quote => $initial, $base => '0'],
                                'opening_lots' => [], 'policy' => 'two_order', 'markets' => [$symbol => $market],
                            ], $server);
                        } catch (CurrentModelUnavailable $error) {
                            $warnings[] = ['exchange' => $exchange, 'symbol' => $symbol, 'period' => $period, 'reason' => $error->getMessage()];
                            continue;
                        }
                        $phase = 'assemble';
                        $markets[$symbol] = $resolved['markets'][$symbol];
                        // One shared budget per quote currency, never one budget per pair.
                        $balances[$quote] = Decimal::max($balances[$quote] ?? '0', $initial);
                        $balances[$base] ??= '0'; $quotes[$quote] = ($quotes[$quote] ?? 0) + 1;
                        $readyIdentities[] = self::identity($subscription);
                    }
                    if ($markets === []) { continue; }
                    $run = self::runId($exchange, $token === '' ? $readyIdentities : [...$readyIdentities, $token]);
                    if ($store->exists($run)) {
                        $settings = $store->activeRun($run)['config'];
                    } else {
                        ksort($quotes); arsort($quotes, SORT_NUMERIC); ksort($markets); ksort($balances);
                        $settings = Settings::validate([
                            'account' => 'paper-'.$exchange, 'source_exchange' => $exchange, 'execution_exchange' => $exchange,
                            'reporting_currency' => array_key_first($quotes), 'balances' => $inventory['balances'] ?? $balances,
                            'opening_lots' => $inventory['opening_lots'] ?? [], 'policy' => 'two_order', 'markets' => $markets,
                        ]);
                        if ($keepRunning !== null && !$keepRunning()) { throw new RuntimeException('Automatic paper setup stopped.'); }
                        $store->ensure($run, $settings); $created[] = $run;
                    }
                    $plans[] = ['enabled' => true, 'run_id' => $run, ...$settings];
                } catch (\Throwable $error) {
                    $warning = ['exchange' => $exchange, 'reason' => $error->getMessage(),
                        'exception_class' => get_class($error), 'phase' => $phase];
                    $ambiguousMetadata = $phase === 'public_metadata'
                        && $error instanceof \ccxt\ExchangeError
                        && trim($error->getMessage()) === $exchange;
                    if ($error instanceof RequestDeferred || $error instanceof \ccxt\NetworkError
                        || ($error instanceof ServerRequestFailed && $error->isTransient())
                        || $ambiguousMetadata) {
                        $previous = self::previousPlan($store, $previousIds, $exchange, $subscriptions);
                        if ($previous !== null) {
                            $plans[] = $previous;
                            $warning['retained_run_id'] = $previous['run_id'];
                            if ($ambiguousMetadata) { $warning['classification'] = 'ambiguous_public_metadata'; }
                            $warning['reason'] .= ' Existing paper run continues while discovery waits to retry.';
                        }
                    }
                    $warnings[] = $warning;
                }
            }
        } finally { foreach ($feeds as $feed) { $feed->close(); } }
        if ($keepRunning !== null && !$keepRunning()) { throw new RuntimeException('Automatic paper setup stopped.'); }
        if ($groups === [] && $warnings === []) { $warnings[] = ['reason' => 'No active Server subscriptions. Activate your markets on the Server; UUIDs are discovered automatically.']; }
        Paths::atomicJson($config->dataDir.'/paper/automatic-runs.json', ['runs' => array_column($plans, 'run_id')]);
        return ['plans' => $plans, 'warnings' => $warnings, 'created' => $created];
    }

    private static function previousPlan(Store $store, array $previousIds, string $exchange, array $subscriptions): ?array
    {
        $authorized = array_fill_keys(array_map(self::identity(...), $subscriptions), true);
        $matches = [];
        foreach (array_unique($previousIds) as $run) {
            if (!$store->exists($run)) { continue; }
            $settings = $store->activeRun($run)['config'];
            if ($settings['source_exchange'] !== $exchange || $settings['execution_exchange'] !== $exchange) { continue; }
            foreach ($settings['markets'] as $symbol => $market) {
                $spec = $market['intelligence'] ?? [];
                if (!isset($spec['subscription'], $spec['period'])
                    || !isset($authorized[$spec['subscription'].'|'.$symbol.'|'.$spec['period']])) {
                    continue 2;
                }
            }
            $matches[] = ['enabled' => true, 'run_id' => $run, ...$settings];
        }
        // An ambiguous manifest is not permission to choose a different ledger.
        return count($matches) === 1 ? $matches[0] : null;
    }

    private static function identity(array $subscription): string
    {
        return $subscription['subscription_id'].'|'.$subscription['symbol'].'|'.$subscription['period'];
    }

    private static function runId(string $exchange, array $identities): string
    {
        sort($identities, SORT_STRING);
        return 'auto-'.$exchange.'-'.substr(hash('sha256', implode("\n", $identities)), 0, 16);
    }
}
