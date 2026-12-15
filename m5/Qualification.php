<?php
declare(strict_types=1);
namespace Trademinator\Client\M5;

use RuntimeException;
use Closure;

/**
 * Explicit operator-reviewed evidence. In-memory records are test fixtures only.
 * Production uses the private durable provider; read-only never enables writes.
 */
final class Qualification
{
    public function __construct(private readonly array $records=[], private readonly ?Closure $reviewed=null) {}

    public static function durable(string $directory, Closure $settings,bool $recheckBuild=false): self
    {
        $store=null;
        return new self([],static function(array $m) use($directory,$settings,$recheckBuild,&$store):void {
            $store??=new QualificationStore($directory);
            $store->requireQualified($m,$settings());
            if ($recheckBuild) { $store->assertBuildCurrent(); }
        });
    }
    public function requireQualified(array $m): void
    {
        if ($this->reviewed!==null) { ($this->reviewed)($m); return; }
        foreach ($this->records as $record) {
            if (($record['account_id']??null)===$m['account_id']
                && ($record['exchange']??null)===$m['exchange'] && ($record['symbol']??null)===$m['symbol']
                && ($record['offline']??null)===true && ($record['read_only']??null)===true
                && ($record['controlled_live']??null)===true) { return; }
        }
        throw new RuntimeException('Exchange market has not completed all three execution qualification stages.');
    }
}
