<?php
declare(strict_types=1);
namespace Trademinator\Client\M5;

use RuntimeException;

/**
 * Explicit operator-reviewed evidence. Not a CLI setting; no production
 * bootstrap in M5.2.15. Read-only discovery is insufficient to enable writes.
 */
final class Qualification
{
    public function __construct(private readonly array $records=[]) {}
    public function requireQualified(array $m): void
    {
        foreach ($this->records as $record) {
            if (($record['account_id']??null)===$m['account_id']
                && ($record['exchange']??null)===$m['exchange'] && ($record['symbol']??null)===$m['symbol']
                && ($record['offline']??null)===true && ($record['read_only']??null)===true
                && ($record['controlled_live']??null)===true) { return; }
        }
        throw new RuntimeException('Exchange market has not completed all three execution qualification stages.');
    }
}
