<?php
/** SPDX-License-Identifier: GPL-2.0-or-later
 * Request-local, single-use scalar handoff for Symcon's public module functions.
 * No request serialization, persistent state, generated session or alternate route.
 */
namespace Patami\IPS\Services\Alexa\Skills\Custom;

use Patami\IPS\System\IPS;

final class IntentExecutionBridge
{
    /** Entries belong to the current synchronous PHP request only. */
    private static $pending = array();

    public static function Invoke(int $intentId,int $webhookId,WebHookRequest $request)
    {
        // Preserve the actual SDK request and its original I/O object. Re-check the local route.
        if ($intentId<=0||$webhookId<=0||(int)$request->GetIO()->GetId()!==$webhookId)
            throw new \UnexpectedValueException('intent_bridge_target_invalid');
        $instance=IPS::GetInstance($intentId);
        if (($instance['ModuleInfo']['ModuleID']??'')!==InstanceIntent::INTENT_MODULE_ID
            || (int)ACSIntent_GetParentId($intentId)!==$webhookId)
            throw new \UnexpectedValueException('intent_bridge_target_invalid');

        $ticket=bin2hex(random_bytes(24));
        self::$pending[$ticket]=array('request'=>$request,'intent'=>$intentId,'webhook'=>$webhookId,
            'expires'=>microtime(true)+15,'claimed'=>false);
        try {
            // The public IPS function now receives only a supported string argument.
            $response=ACSIntent_Execute($intentId,$ticket);
            // A null response is legitimate for device callbacks, but an unclaimed ticket is not.
            if ((self::$pending[$ticket]['claimed']??false)!==true)
                throw new \UnexpectedValueException('intent_bridge_unclaimed');
            return $response;
        } finally {
            // Called exactly once; exceptions and unclaimed calls never trigger a retry.
            unset(self::$pending[$ticket]);
        }
    }

    /** Called only by the selected intent instance using its actual local IDs. */
    public static function Consume(string $ticket,int $intentId,int $webhookId): WebHookRequest
    {
        if (!preg_match('/^[a-f0-9]{48}$/D',$ticket))
            throw new \UnexpectedValueException('intent_bridge_invalid');
        $entry=self::$pending[$ticket]??null;
        $request=$entry['request']??null;
        if (!is_array($entry)||($entry['claimed']??true)!==false
            || !($request instanceof WebHookRequest)||$entry['intent']!==$intentId
            ||$entry['webhook']!==$webhookId||$entry['expires']<microtime(true)
            ||(int)$request->GetIO()->GetId()!==$webhookId)
            throw new \UnexpectedValueException('intent_bridge_invalid');

        // Remove the object reference before any potentially re-entrant action is executed.
        // Leave only a receipt so the caller can distinguish a claimed null response.
        self::$pending[$ticket]=array('claimed'=>true);
        return $request;
    }
}
