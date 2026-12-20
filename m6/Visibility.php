<?php
declare(strict_types=1);
namespace Trademinator\Client\M6;

/** Project at the transport boundary. Never change an engine's evidence or replay ledger. */
final class Visibility
{
    public static function publicView(array $data):array
    {
        foreach ($data as $field=>$value) {
            if (is_string($field) && preg_match('/(^|_)(model|models|algorithm|algorithmic|algorithms|parameters|weights|features|strategy|calibration|projection|forecast|regression|slope|atr|indicators|scoring|score|threshold|shadow|tournament|hypothetical|inference|inferences|speed|backup_context|backup_reason|attempts|periods|intelligence_payload|winner|training|candidates|evidence_hash)(_|$)/i',$field)) {
                unset($data[$field]);
            } elseif (is_array($value)) {
                if ($field==='decision' || $field==='signal') {
                    $value=array_intersect_key($value,array_flip(['action','confidence','decision_at_ms','time_ms','expires_at_ms','period','is_fresh','recorded_at_ms','id']));
                }
                $data[$field]=self::publicView($value);
            }
        }
        return $data;
    }

    public static function event(array $event):array
    {
        $event=self::publicView($event);
        if (preg_match('/algorithm|model_id|regression|projection|hypothetical|forecast|threshold|calibration_scope|speed_per_second/i',$event['message']??'')) {
            $event['message']='Trading evaluation updated.';
        }
        return $event;
    }
}
