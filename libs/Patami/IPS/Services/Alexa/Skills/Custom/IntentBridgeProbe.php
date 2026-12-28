<?php
/** SPDX-License-Identifier: GPL-2.0-or-later
 * Passive test for a scalar call spanning two Symcon module instances.
 * No request objects, scripts, credentials or hardware control are involved.
 */
namespace Patami\IPS\Services\Alexa\Skills\Custom;

final class IntentBridgeProbe
{
    private static $pending = array();

    public static function Begin(int $intentId): string
    {
        $ticket=bin2hex(random_bytes(24));
        self::$pending[$ticket]=array('id'=>$intentId,'expires'=>microtime(true)+5);
        return $ticket;
    }

    public static function Consume(string $ticket,int $intentId): bool
    {
        if (!preg_match('/^[a-f0-9]{48}$/D',$ticket)) return false;
        $entry=self::$pending[$ticket]??null;
        if (!is_array($entry)||$entry['id']!==$intentId||$entry['expires']<microtime(true)) return false;
        unset(self::$pending[$ticket]);
        return true;
    }

    public static function Close(string $ticket): void
    {
        unset(self::$pending[$ticket]);
    }
}
