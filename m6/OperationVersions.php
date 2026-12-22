<?php
declare(strict_types=1);
namespace Trademinator\Client\M6;
use PDO;
/** Request-local newer sources. Probe only candidate identities, regardless of their date. */
final class OperationVersions
{
    private array $sources=[];
    public function unseen(array $rows):array
    {
        $ids=array_values(array_unique(array_column($rows,'exchange_operation_id')));$seen=[];
        foreach(array_chunk($ids,128) as $batch){
            foreach($this->sources as [$source,$account]){
                $q=$source->prepare('SELECT exchange_operation_id FROM operations WHERE account_id=? AND exchange_operation_id IN ('.implode(',',array_fill(0,count($batch),'?')).')');
                $q->execute([$account,...$batch]);
                while(($id=$q->fetchColumn())!==false){$seen[$id]=true;}
                $q->closeCursor();
            }
        }
        return array_filter($rows,static fn($row)=>!isset($seen[$row['exchange_operation_id']]));
    }
    public function remember(PDO $source,string $account):void
    {
        $this->sources[]=[$source,$account];
    }
}
