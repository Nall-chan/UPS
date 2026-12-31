<?php

declare(strict_types=1);

/**
 * Zustand der Replikation für die Tests; die Test-Stubs kennen diese Funktionen nicht.
 */
class ReplicationState
{
    public static bool $Active = false;
    public static bool $Failover = false;
}

if (!function_exists('IPS_IsReplicationActive')) {
    function IPS_IsReplicationActive(): bool
    {
        return ReplicationState::$Active;
    }
    function IPS_GetReplicationMode(): int
    {
        return 1;
    }
    function IPS_IsReplicationFailoverActive(): bool
    {
        return ReplicationState::$Failover;
    }
}
