<?php

namespace Elcreator\aFinaBuymeacoffee\Subscriptions;

use Elcreator\aFina\Connections\Connection;
use Illuminate\Support\Facades\DB;

/**
 * Buy Me a Coffee disables a webhook after 10 consecutive failed deliveries and tells nobody. Active
 * subscriptions with no event at all for a while are the visible symptom.
 */
final class SubscriptionHealth
{
    public const DEFAULT_SILENT_DAYS = 35;

    /** @param \Closure(): int|null $clock unix time, injectable for tests */
    public function __construct(private int $silentDays = self::DEFAULT_SILENT_DAYS, private ?\Closure $clock = null)
    {
    }

    public function silent(Connection $connection): bool
    {
        $key = ['connection_id' => $connection->id(), 'environment' => $connection->environment()];

        if ($this->silentDays < 1 || !DB::table(SubscriptionStateHandler::TABLE)->where($key)->where('status', 'active')->exists()) {
            return false;
        }

        $last = DB::table(SubscriptionStateHandler::ACTIVITY_TABLE)->where($key)->max('last_event_at');
        $now = $this->clock === null ? time() : ($this->clock)();

        return $last === null || $now - (int) $last > $this->silentDays * 86400;
    }
}
