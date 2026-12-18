<?php
declare(strict_types=1);

namespace Trademinator\Client\M3;

/** A concurrent change before financial preparation. Never expose generation tokens. */
final class SnapshotSuperseded extends \RuntimeException
{
    public readonly array $changes;

    public function __construct(array $before, array $after)
    {
        parent::__construct('Financial state changed during preparation.');
        $changes=[];
        foreach (array_keys($before+$after) as $id) {
            if (!isset($before[$id],$after[$id])) { $changes[$id]='account_set'; }
            elseif ($before[$id]['revision']!==$after[$id]['revision']) { $changes[$id]='revision'; }
            elseif ($before[$id]['generation']!==$after[$id]['generation']) { $changes[$id]='invalidation'; }
        }
        $this->changes=$changes;
    }
}
