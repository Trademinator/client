<?php
declare(strict_types=1);
namespace Trademinator\Client\M4;

/** Metadata policy for credential-free spot feeds, never private account reconciliation. */
final class SpotMarketCatalog
{
    public static function configure(object $client): void
    {
        // These installed CCXT implementations explicitly support this option shape.
        // Replace after construction: constructor list merging would retain derivatives.
        if (in_array($client->id, ['binance','binanceus','bybit','okx','kucoin','gate','bitget'], true)) {
            $client->options['fetchMarkets']['types'] = ['spot'];
        }
    }

    public static function load(object $client, bool $reload = false): void
    {
        $client->load_markets($reload);
        // Some venues return one mixed catalogue. Discard only non-spot market
        // entries; keep every spot pair (including inactive pairs and FX routes).
        // Do not call set_markets again: re-normalization can alter null evidence
        // and temporarily duplicate the full catalogue.
        $spot = static fn(array $market): bool => ($market['spot'] ?? false) === true;
        $client->markets = array_filter($client->markets, $spot);
        foreach ($client->markets_by_id as $id => $markets) {
            $markets = array_values(array_filter($markets, $spot));
            if ($markets) { $client->markets_by_id[$id] = $markets; }
            else { unset($client->markets_by_id[$id]); }
        }
        $client->symbols = array_values(array_filter($client->symbols,
            static fn($symbol): bool => isset($client->markets[$symbol])));
        $client->ids = array_values(array_filter($client->ids,
            static fn($id): bool => isset($client->markets_by_id[$id])));
        // Currency metadata, fee tables and exchange helper maps remain intact.
    }
}
