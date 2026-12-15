<?php
declare(strict_types=1);

namespace Trademinator\Client\M3;

/** Checks on one complete Kraken capture. Never derives a cost or links two postings. */
final class KrakenLedgerEvidence
{
    // Parent, UTC cutoff, published precision in ms, UTC credit window [start,end).
    // See the exchange notices in docs/M5.2.md. These windows restrict the search,
    // they do not identify an event by themselves.
    private const FORKS = [
        'BCH'  => ['BTC', '2017-08-01 13:16:14', 1000, '2017-08-01 13:16:15', '2017-08-02'],
        'BSV'  => ['BCH', '2018-11-15 17:52:00', 60000, '2018-11-18 23:30:00', '2018-11-19'],
        'ETHW' => ['ETH', '2022-09-15 06:42:42', 1000, '2022-09-16', '2022-09-18'],
    ];

    private static function delta(array $row): string
    {
        $signed = $row['direction'] === 'in' ? $row['amount'] : '-'.$row['amount'];
        return bcsub($signed, $row['fee'], 24);
    }

    /** Several fills can share the final pre-cutoff millisecond. Each step
     * must have exactly one possible ending balance, regardless of page order.
     */
    private static function verifyLastBalances(array $rows, string $sum): ?bool
    {
        if (!$rows) { return null; }
        $steps = [];
        foreach ($rows as $row) {
            if (!isset($row['balance_after'])) { return null; }
            $key = bcadd($row['balance_after'], '0', 24);
            if (isset($steps[$key])) { return false; }
            $steps[$key] = self::delta($row);
        }
        while ($steps) {
            if (!isset($steps[$sum])) { return false; }
            $previous = bcsub($sum, $steps[$sum], 24);
            unset($steps[$sum]);
            $sum = $previous;
        }
        return true;
    }

    private static function eligible(string $asset, int $timestamp): bool
    {
        if (!in_array($asset, ['BCH','BSV'], true)) { return false; }
        [, , , $start, $end] = self::FORKS[$asset];
        return $timestamp >= strtotime($start.' UTC') * 1000 && $timestamp < strtotime($end.' UTC') * 1000;
    }

    /** Validate the immutable fields again before accepting income in M3. */
    public static function validFork(array $op): bool
    {
        $income = $op['income'];
        $asset = $op['currency'] ?? '';
        if (!is_string($asset) || !is_int($op['timestamp'] ?? null) || !self::eligible($asset,$op['timestamp'])) {
            return false;
        }
        [$parent,$cutoff] = self::FORKS[$asset];
        $proof = $income['fork'] ?? null;
        return $income['asset'] === $asset && $income['ledger_type'] === 'transfer'
            && $income['ledger_subtype'] === '' && ($op['fees'] ?? null) === [] && !isset($op['fee'])
            && is_array($proof) && ($proof['parent'] ?? null) === $parent
            && ($proof['snapshot_ms'] ?? null) === strtotime($cutoff.' UTC') * 1000
            && ($proof['parent_quantity'] ?? null) === ($op['amount'] ?? null)
            && is_string($proof['reference_hash'] ?? null)
            && preg_match('/^[a-f0-9]{64}$/D',$proof['reference_hash']) === 1;
    }

    /** Separate private matching evidence from the bounded redacted report. */
    public static function inspect(array $entries, array $wallet, int $since, bool $fundingVerified, array $groups): array
    {
        $skip = $since === 0 ? null : 'nonzero_history_boundary';
        $totals = [];
        foreach ($entries as $row) {
            // A wallet alias can collapse to its base currency in CCXT.
            if (str_contains($row['asset'], '.')) { $skip ??= 'scoped_wallet_asset'; }
            $c = $row['currency'];
            $totals[$c] = bcadd($totals[$c] ?? '0', self::delta($row), 24);
        }
        if ($skip !== null) {
            return ['forks'=>[], 'report'=>['kraken_posting_check'=>$skip, 'kraken_posting_discrepancy_count'=>null,
                'kraken_fork_checks'=>[]]];
        }
        $different = 0;
        foreach (array_keys($wallet + $totals) as $c) {
            if (bccomp($totals[$c] ?? '0', $wallet[$c]['total'] ?? '0', 24) !== 0) { ++$different; }
        }
        $checks = $forks = [];
        // Resolve BCH before evaluating its contribution to the BSV snapshot.
        foreach (self::FORKS as $child => [$parent,$date,$precision,$start,$end]) {
            $snapshot = strtotime($date.' UTC') * 1000;
            $from = strtotime($start.' UTC') * 1000;
            $until = strtotime($end.' UTC') * 1000;
            $credits = [];
            $childRows = 0;
            $parentSupported = true;
            $sum = '0';
            $cutoffActivity = false;
            $lastAt = -1;
            $lastRows = [];
            foreach ($entries as $row) {
                $at = $row['timestamp'];
                if ($row['currency'] === $child && $at < $until) {
                    ++$childRows;
                    if ($row['type'] === 'transfer' && $row['direction'] === 'in' && $at >= $from) {
                        $credits[] = $row;
                    }
                }
                if ($row['currency'] !== $parent) { continue; }
                if ($at < $snapshot) {
                    if (!in_array($row['type'], ['trade','deposit','withdrawal'], true) && !isset($forks[$row['id']])) {
                        $parentSupported = false;
                    }
                    $sum = bcadd($sum, self::delta($row), 24);
                    // History may be newest first, with several fills at the same time.
                    if ($at > $lastAt) {
                        $lastAt = $at;
                        $lastRows = [];
                    }
                    if ($at === $lastAt) { $lastRows[] = $row; }
                } elseif ($at < $snapshot + $precision) { $cutoffActivity = true; }
            }
            if (!$credits) { continue; }
            $check = ['credit_count'=>count($credits), 'parent'=>$parent, 'cutoff_activity'=>$cutoffActivity,
                'recognized'=>false, 'parent_sources_verified'=>$parentSupported && $fundingVerified,
                'parent_balance_verified'=>self::verifyLastBalances($lastRows,$sum)];
            if (count($credits) === 1) {
                $credit = $credits[0];
                $comparable = !$cutoffActivity && bccomp($sum, '0', 24) > 0;
                $check['quantity_comparison'] = !$comparable ? 'unavailable' : match (bccomp($credit['amount'],$sum,24)) {
                    0 => 'exact', 1 => 'credit_larger', -1 => 'credit_smaller',
                };
                $check['isolated_reference'] = $credit['referenceId'] !== null && count($groups[$credit['referenceId']]) === 1;
                $check['fee_present'] = bccomp($credit['fee'],'0',24) > 0;
                $check['from_futures'] = $credit['subtype'] === 'spotfromfutures';
                $check['unique_first_posting'] = $childRows === 1;
                $check['receipt_balance_verified'] = isset($credit['balance_after'])
                    && bccomp($credit['balance_after'],$credit['amount'],24) === 0;
                if (self::eligible($child,$credit['timestamp']) && $different === 0
                    && $credit['asset'] === $child && $credit['subtype'] === ''
                    && $check['parent_sources_verified'] && $check['parent_balance_verified'] === true
                    && $check['quantity_comparison'] === 'exact' && $check['unique_first_posting']
                    && $check['isolated_reference'] && !$check['fee_present'] && $check['receipt_balance_verified']) {
                    $forks[$credit['id']] = [
                        'row'=>$credit,
                        'proof'=>['parent'=>$parent, 'snapshot_ms'=>$snapshot,
                            'parent_quantity'=>Numbers::decimal($sum),
                            'reference_hash'=>hash('sha256',$credit['referenceId'])],
                    ];
                    $check['recognized'] = true;
                }
                // Report only a consistency test. Decimal display precision is
                // not a published distribution rule and never grants a match.
                if ($child === 'ETHW' && $comparable && $check['quantity_comparison'] !== 'exact') {
                    $scale = $credit['amount_scale'] ?? null;
                    $check['matches_truncation_at_posted_scale'] = $scale === null ? null
                        : bccomp(bcadd($sum,'0',$scale), $credit['amount'], 24) === 0;
                }
            }
            $checks[$child] = $check;
        }
        return ['forks'=>$forks,'report'=>[
            'kraken_posting_check'=>$different === 0 ? 'matched_from_zero' : 'mismatch_from_zero',
            'kraken_posting_discrepancy_count'=>$different, 'kraken_fork_checks'=>$checks,
        ]];
    }
}
