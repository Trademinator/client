<?php
declare(strict_types=1);
namespace Trademinator\Client\M3;
use PDO;
/** Fetch one corrected record from newer baselines; immutable source archives remain untouched. */
final class HistoricalCorrections
{
    public static function row(array $newer,string $table,array $row):array
    {
        if(!in_array($table,['orders','operations'],true)){throw new \InvalidArgumentException('Invalid correction scope.');}
        $found=[];
        $fields=['metadata_json'=>'$.'.$table.'."'.$row['id'].'"'];
        if($table==='operations'){$fields['price_basis']='$.price_bases."'.$row['id'].'"';}
        foreach($newer as $db){
            foreach($fields as $field=>$path){
                if(isset($found[$field])){continue;}
                $q=$db->prepare("SELECT json_extract(c.value, ?) AS value
                    FROM exchange_accounts a,json_each(a.hard_t0_json,'$.cost_corrections') c
                    WHERE a.id=? AND json_type(c.value, ?) IS NOT NULL
                    ORDER BY CAST(c.key AS INTEGER) DESC LIMIT 1");
                $q->execute([$path,$row['account_id'],$path]);$correction=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
                if($correction!==false){$row[$field]=$correction['value'];$found[$field]=true;}
            }
            if(count($found)===count($fields)){break;}
        }return $row;
    }
}
