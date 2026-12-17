<?php
declare(strict_types=1);
namespace Trademinator\Client\M3;

use DateTimeImmutable;
use Trademinator\Client\M1\Paths;

/** One persisted deadline per live account. Only a verified success advances it. */
final class WeeklyReview
{
    private const WEEK=604800000;
    private array $state;
    public function __construct(private readonly string $path,int $now)
    {
        $saved=is_file($path)?json_decode((string)file_get_contents($path),true):null;
        if (is_int($saved['due']??null)) { $this->state=$saved;return; }
        $this->state=['due'=>is_file($path)?$now:self::saturday($now),'last_success'=>null];
        Paths::atomicJson($path,$this->state);
    }
    public static function saturday(int $now):int
    {
        $time=(new DateTimeImmutable())->setTimestamp(intdiv($now,1000));
        $date=$time->setTime(23,0)->modify('+'.((6-(int)$time->format('w')+7)%7).' days');
        if ($date->getTimestamp()*1000<$now) { $date=$date->modify('+7 days'); }
        return $date->getTimestamp()*1000;
    }
    public function deadline():int { return $this->state['due']; }
    public function success(int $now,int $duration):void
    {
        $last=$this->state['duration']??$duration;
        $estimate=(int)ceil(0.75*$last+0.25*$duration);
        $next=['due'=>min(self::saturday($now+1),$now+self::WEEK),'last_success'=>$now,
            'duration'=>$estimate,'window_ms'=>(int)ceil(1.2*$estimate)];
        Paths::atomicJson($this->path,$next);
        $this->state=$next;
    }
}
