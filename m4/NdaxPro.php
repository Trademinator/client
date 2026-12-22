<?php
declare(strict_types=1);
namespace Trademinator\Client\M4;

/** NDAX Pro inherits the affected async snapshot parser. */
final class NdaxPro extends \ccxt\pro\ndax
{
    public function __construct($options=[]){parent::__construct(array_replace($options,['number'=>'strval']));}

    use NdaxBookSnapshot;
    public function order_book($snapshot=array(),$depth=PHP_INT_MAX){return new BinanceOrderBook($snapshot,$depth);}
    public function handle_message(\ccxt\pro\Client $client,array $message):void
    {
        if(is_string($message['o']??null)){
            // Decode the nested NDAX JSON with the fork's decimal-preserving parser
            // before the inherited dispatcher performs its plain json_decode.
            $message['o']=json_encode($this->parse_json($message['o']),JSON_THROW_ON_ERROR);
        }
        parent::handle_message($client,$message);
    }
    public function handle_book_deltas(mixed $orderbook,array $payload):void
    {
        $timestamp=null;$nonce=null;
        foreach($payload as $row){
            $at=$this->safe_integer($row,2);$sequence=$this->safe_integer($row,0);
            if($at!==null){$timestamp=$timestamp===null?$at:max($timestamp,$at);}
            if($sequence!==null){$nonce=$nonce===null?$sequence:max($nonce,$sequence);}
            $type=$this->safe_integer($row,3);if(!in_array($type,[0,1,2],true)){continue;}
            $side=$this->safe_integer($row,9);if(!in_array($side,[0,1],true)){throw new \RuntimeException('Unknown NDAX book side.');}
            $price=\Trademinator\Client\M3\Numbers::decimal($row[6]??null);
            $size=$type===2?'0':\Trademinator\Client\M3\Numbers::decimal($row[8]??null);
            $orderbook[$side===0?'bids':'asks']->store($price,$size);
        }
        $orderbook['nonce']=$nonce;$orderbook['timestamp']=$timestamp;$orderbook['datetime']=$this->iso8601($timestamp);
    }
}
