<?php
declare(strict_types=1);

namespace Trademinator\Client\M3;

final class NdaxWideLimit extends \RuntimeException {}

/** Count CCXT transport attempts, including retries. Only export aggregate counters. */
class NdaxReadClient extends \ccxt\async\ndax
{
    private array $categories=[];
    private int $attempts=0, $tradePages=0, $openLists=0, $transportNs=0;

    // Bound aggregate memory before CCXT constructs the unified list.
    // Larger accounts use the original instrument scope with native paging.
    private ?int $widePages=null;
    public function startWideRead():void { $this->widePages=0; }
    public function endWideRead():void { $this->widePages=null; }

    protected function do_fetch($url, $method='GET', $headers=null, $body=null)
    {
        $path=strtolower(basename((string)parse_url($url, PHP_URL_PATH)));
        if ($path==='gettradeshistory' && $this->widePages!==null && ++$this->widePages>50) {
            throw new NdaxWideLimit('NDAX account-wide page budget exceeded.');
        }
        $category=match($path) {
            'gettradeshistory'=>'trade_history','getopenorders'=>'open_orders',
            'getorderstatus'=>'order_details','getorderhistorybyorderid'=>'order_fills',
            'getaccountpositions'=>'balances','getlevel1'=>'tickers','gettickerhistory'=>'historical_prices',
            'getdeposits','getaccountdeposittransactions','getwithdrawtickets','getaccounttransactions'=>'funding',
            default=>'other',
        };
        $this->categories[$category]=($this->categories[$category]??0)+1;
        ++$this->attempts;
        if ($path==='gettradeshistory') { ++$this->tradePages; }
        if ($path==='getopenorders') { ++$this->openLists; }
        $start=hrtime(true);
        try { return parent::do_fetch($url,$method,$headers,$body); }
        finally { $this->transportNs+=hrtime(true)-$start; }
    }

    public function httpCounters(): array
    {
        return ['http'=>$this->attempts,'trade_pages'=>$this->tradePages,'open_lists'=>$this->openLists,
            'transport_ms'=>intdiv($this->transportNs,1000000),'elapsed_ms'=>intdiv(hrtime(true),1000000),'by_type'=>$this->categories];
    }

    public function sinceCounters(array $before): array
    {
        $delta=$this->httpCounters();
        $counts=$delta['by_type'];
        unset($delta['by_type']);
        foreach ($delta as $key=>$value) { $delta[$key]-=$before[$key]; }
        foreach ($counts as $key=>$value) { $counts[$key]=$value-($before['by_type'][$key]??0); }
        return $delta+['by_type'=>array_filter($counts)];
    }
}
