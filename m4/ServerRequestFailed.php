<?php
declare(strict_types=1);
namespace Trademinator\Client\M4;

use RuntimeException;

final class ServerRequestFailed extends RuntimeException
{
    public readonly ?string $reason;

    /** Retain only known diagnostic codes, never a Server response message or body. */
    public function __construct(public readonly int $status, public readonly int $retryAfterMs=0, ?string $reason=null)
    {
        $this->reason=in_array($reason, ['stale_model','model_record_missing','model_artifact_missing',
            'model_artifact_unreadable','model_checksum_mismatch','unsupported_model_algorithm',
            'qualified_action_fit_invalid','model_unavailable'],true) ? $reason : null;
        parent::__construct('Replay API failed (HTTP '.$status.')'.($this->reason!==null?' · '.$this->reason:'').'; no simulated decision was issued.');
    }

    public static function fromResponse(int $status,int $retryAfterMs,mixed $response): self
    {
        $modelError=$status===409 && is_array($response) && ($response['code']??null)==='model_unavailable';
        $reason=$modelError && is_string($response['reason']??null) ? $response['reason'] : null;
        return new self($status,$retryAfterMs,$modelError ? ($reason??'model_unavailable') : null);
    }

    public function modelUnavailable(): bool
    {
        return $this->status===409 && $this->reason!==null;
    }

    public function isTransient(): bool
    {
        return $this->status===0 || $this->status===429 || ($this->status>=500 && $this->status<=599);
    }

    /** Retry-After is a delay in seconds or an HTTP date; never expose response bodies. */
    public static function retryDelayMs(?string $header,int $nowMs,int $fallbackMs=60000): int
    {
        $header=trim($header??'');
        if(preg_match('/^\d{1,9}$/D',$header)) { return max(1000,(int)$header*1000); }
        if(preg_match('/^[A-Za-z]{3}, \d{2} [A-Za-z]{3} \d{4} \d{2}:\d{2}:\d{2} GMT$/D',$header)) {
            $at=strtotime($header);
            if($at!==false) { return max(1000,$at*1000-$nowMs); }
        }
        return max(1000,$fallbackMs);
    }
}
