<?php
declare(strict_types=1);
namespace Trademinator\Client\M3;

use Composer\InstalledVersions;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use Trademinator\Profit\{Algorithm,Calculator,PackageRevision};

/** Client evidence adapter. Financial policy and exchange authorization stay in M3/M5. */
final class Profit
{
    private static ?Calculator $calculator=null;
    private static ?array $identity=null;
    public static function calculator(): Calculator
    {
        if(self::$calculator!==null){return self::$calculator;}
        // Standalone M1 tools also use the shared ledger. Never substitute legacy math.
        if (!class_exists(Calculator::class)) {
            $autoload=dirname(__DIR__).'/vendor/autoload.php';
            if (!is_file($autoload)) { throw new RuntimeException('Install locked Composer dependencies before using profit accounting.'); }
            require_once $autoload;
        }
        return self::$calculator=new Calculator(new PackageRevision(InstalledVersions::getPrettyVersion('trademinator/profit'),
            InstalledVersions::getReference('trademinator/profit')));
    }

    public static function identity(): array
    {
        self::calculator();
        return self::$identity??=['algorithm'=>Algorithm::ID,'package'=>(new PackageRevision(
            InstalledVersions::getPrettyVersion('trademinator/profit'),InstalledVersions::getReference('trademinator/profit')))->toArray()];
    }

    public static function assertIdentity(mixed $identity): void
    {
        if (!is_array($identity) || $identity!=self::identity()) {
            throw new RuntimeException('Profit algorithm or package revision differs from this Client; retain the original capture.');
        }
    }

    public static function lot(array $lot, string $account, string $base, string $quote): array
    {
        $at=(new DateTimeImmutable($lot['acquired_at']))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
        return ['lot_id'=>$lot['source_key'],'scope_id'=>$account,'base_currency'=>$base,'quote_currency'=>$quote,
            'acquired_at'=>$at,'lifo_key'=>$lot['lifo_key']??$lot['source_key'],'basis_id'=>$lot['basis_id']??$lot['source_key'],
            'acquisition_quantity'=>$lot['acquisition_quantity'],'acquisition_cost'=>$lot['acquisition_cost'],
            'remaining_quantity'=>$lot['quantity'],'remaining_cost'=>$lot['cost_amount']];
    }

    public static function inventory(array $lots, string $account, string $base, string $quote): array
    {
        return ['scope_id'=>$account,'base_currency'=>$base,'quote_currency'=>$quote,
            'lots'=>array_map(static fn(array $lot):array=>self::lot($lot,$account,$base,$lot['quote_currency']??$quote),array_values($lots))];
    }

    /** Use the package's whole-inventory ordering; retain Client metadata and array keys. */
    public static function ordered(array $lots, string $account, string $base, string $quote): array
    {
        $keys=[];
        foreach ($lots as $key=>$lot) { $keys['lot:'.$lot['source_key']]=$key; }
        $ordered=[];
        foreach (self::calculator()->orderedLots(self::inventory($lots,$account,$base,$quote)) as $lot) {
            $key=$keys['lot:'.$lot['lot_id']];
            $ordered[$key]=$lots[$key];
        }
        return $ordered;
    }
}
