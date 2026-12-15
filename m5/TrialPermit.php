<?php
declare(strict_types=1);
namespace Trademinator\Client\M5;

use Closure;
use RuntimeException;

/** Single in-process controlled trial permit. Never used by the daemon. */
final class TrialPermit
{
    private bool $submitted=false;
    private bool $cancelled=false;
    private ?string $accepted=null;
    private array $market;

    public function __construct(array $market,private readonly array $order,
        private readonly Closure $guard,private readonly Closure $beforeAttempt,private readonly ?Closure $ruleGuard=null)
    { $this->market=Journal::market($market); }

    public function rules(array $rules):void { if ($this->ruleGuard!==null) { ($this->ruleGuard)($rules); } }

    public function accepted(string $id):void
    {
        if (!$this->submitted||$this->accepted!==null||$id==='') { throw new RuntimeException('Trial acceptance is not attributable.'); }
        $this->accepted=$id;
    }

    public function check(array $market,string $operation,array|string $intent,bool $consume=false):void
    {
        if (Journal::market($market)!=$this->market) { throw new RuntimeException('Wrong controlled-live scope.'); }
        if ($operation==='submit') {
            if ($this->submitted||$intent!==$this->order) { throw new RuntimeException('Controlled live permits exactly one reviewed order.'); }
        } elseif ($operation==='cancel') {
            if ($this->cancelled||$this->accepted===null||$intent!==$this->accepted) {
                throw new RuntimeException('Controlled live permits only cancellation of its own accepted order.');
            }
        } else { throw new RuntimeException('Unknown controlled-live action.'); }
        ($this->guard)($operation);
        if ($consume) {
            ($this->beforeAttempt)($operation);
            if ($operation==='submit') { $this->submitted=true; } else { $this->cancelled=true; }
        }
    }
}
