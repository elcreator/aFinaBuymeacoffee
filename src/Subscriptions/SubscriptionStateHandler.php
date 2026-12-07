<?php

namespace Elcreator\aFinaBuymeacoffee\Subscriptions;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Events\EventPublisher;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFinaBuymeacoffee\Webhooks\BuymeacoffeeEvent;
use Elcreator\aFinaBuymeacoffee\Webhooks\BuymeacoffeeEventHandler;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Keeps membership and recurring donation state as an entitlement, never as money: Buy Me a Coffee
 * sends no payment event for a renewal. Events are applied by envelope `created`, so a late older
 * event never overwrites a newer state; a same-second conflict that cannot be ordered keeps the state
 * stored first. Only ids, level, status and dates are stored, no supporter data.
 */
final class SubscriptionStateHandler implements BuymeacoffeeEventHandler
{
    public const TABLE = 'afina_bmc_subscriptions';
    public const ACTIVITY_TABLE = 'afina_bmc_activity';
    public const EVENT_TYPE = 'SupportStatusChanged';

    private const RANK = ['active' => 0, 'paused' => 1, 'canceled' => 2];

    /** @param \Closure(): int|null $clock unix time, injectable for tests */
    public function __construct(private EventPublisher $publisher, private ?\Closure $clock = null)
    {
    }

    public static function isSubscriptionType(string $type): bool
    {
        return str_starts_with($type, 'membership.') || str_starts_with($type, 'recurring_donation.');
    }

    public function handle(Connection $connection, BuymeacoffeeEvent $event, string $environment): void
    {
        DB::transaction(function () use ($connection, $event, $environment) {
            $this->touchActivity($connection->id(), $environment);

            if (self::isSubscriptionType($event->type)) {
                $this->apply($connection, $event, $environment);
            }
        });
    }

    private function now(): int
    {
        return $this->clock === null ? time() : ($this->clock)();
    }

    private function touchActivity(string $connectionId, string $environment): void
    {
        $key = ['connection_id' => $connectionId, 'environment' => $environment];
        $now = $this->now();

        if (DB::table(self::ACTIVITY_TABLE)->where($key)->exists()) {
            DB::table(self::ACTIVITY_TABLE)->where($key)->where('last_event_at', '<', $now)->update(['last_event_at' => $now]);

            return;
        }

        try {
            DB::table(self::ACTIVITY_TABLE)->insert($key + ['last_event_at' => $now]);
        } catch (QueryException) {
            // A concurrent delivery created the row first.
        }
    }

    private function apply(Connection $connection, BuymeacoffeeEvent $event, string $environment, bool $retried = false): void
    {
        $created = $event->created ?? 0;
        $next = self::parseState($event);
        $key = ['connection_id' => $connection->id(), 'environment' => $environment, 'subscription_id' => (string) $event->data['id']];
        $row = DB::table(self::TABLE)->where($key)->lockForUpdate()->first();

        if ($row === null) {
            $revision = 1;
            $previous = null;

            try {
                DB::table(self::TABLE)->insert($key + $next + [
                    'last_created' => $created, 'revision' => $revision, 'created_at' => now(), 'updated_at' => now(),
                ]);
            } catch (UniqueConstraintViolationException $e) {
                if ($retried) {
                    throw $e;
                }

                // Lost an insert race: the winner's row is there now, so apply on top of it.
                $this->apply($connection, $event, $environment, true);

                return;
            }
        } else {
            $stored = (int) $row->last_created;
            $changed = false;

            foreach ($next as $column => $value) {
                $old = $column === 'current_period_end' && $row->{$column} !== null ? (int) $row->{$column} : $row->{$column};
                $changed = $changed || $old !== $value;
            }

            // Same-second events: the further lifecycle state wins, a lower status never does. At the same
            // status Buy Me a Coffee gives no order (event_id is per delivery attempt), so only a later
            // period end counts as newer (periods only move forward, an inference, not documented);
            // any other conflict keeps the stored state and publishes nothing.
            $rank = self::RANK[$next['status']] <=> self::RANK[$row->status];
            $storedEnd = $row->current_period_end === null ? null : (int) $row->current_period_end;
            $laterPeriod = $next['current_period_end'] !== null && $storedEnd !== null && $next['current_period_end'] > $storedEnd;
            $newer = $created > $stored || ($created === $stored && ($rank > 0 || ($rank === 0 && $changed && $laterPeriod)));

            if (!$newer) {
                return;
            }

            $previous = $row->status;
            $revision = (int) $row->revision + ($changed ? 1 : 0);
            DB::table(self::TABLE)->where($key)->update($next + ['last_created' => $created, 'revision' => $revision, 'updated_at' => now()]);

            if (!$changed) {
                return;
            }
        }

        // A test-button event is stored apart from live state and never announced.
        if ($environment === 'live') {
            $this->publish($connection, $key['subscription_id'], $next, $previous, $revision, $created);
        }
    }

    /**
     * @param array<string, mixed> $state
     */
    private function publish(Connection $connection, string $subscriptionId, array $state, ?string $previous, int $revision, int $created): void
    {
        $occurred = Timestamp::format((new \DateTimeImmutable())->setTimestamp($created > 0 ? $created : $this->now()));
        $payload = array_filter([
            'subscription_id' => $subscriptionId,
            'kind' => $state['kind'],
            'status' => $state['status'],
            'previous_status' => $previous,
            'level_id' => $state['level_id'],
            'level_name' => $state['level_name'],
            'duration_type' => $state['duration_type'],
            'current_period_end' => $state['current_period_end'] === null ? null
                : Timestamp::format((new \DateTimeImmutable())->setTimestamp($state['current_period_end'])),
            'revision' => $revision,
        ], static fn ($v) => $v !== null);

        $this->publisher->publish(new IntegrationEvent(
            IntegrationEvent::newId(),
            self::EVENT_TYPE,
            1,
            'buymeacoffee',
            'subscription',
            $connection->id() . ':' . $subscriptionId,
            $connection->id(),
            $occurred,
            max($occurred, Timestamp::format((new \DateTimeImmutable())->setTimestamp($this->now()))),
            IntegrationEvent::newId(),
            null,
            $payload,
        ));
    }

    /** @return array{kind: string, status: string, level_id: ?string, level_name: ?string, duration_type: ?string, current_period_end: ?int} */
    public static function parseState(BuymeacoffeeEvent $event): array
    {
        return self::state($event->type, $event->data);
    }

    /**
     * @param array<string, mixed> $data
     * @return array{kind: string, status: string, level_id: ?string, level_name: ?string, duration_type: ?string, current_period_end: ?int}
     */
    public static function state(string $type, array $data): array
    {
        $membership = str_starts_with($type, 'membership.');
        $status = is_string($data['status'] ?? null) ? strtolower($data['status']) : '';
        $status = $status === 'cancelled' ? 'canceled' : $status;

        if (!isset(self::RANK[$status])) {
            $status = match (true) {
                self::flag($data['canceled'] ?? null) || str_ends_with($type, '.cancelled') => 'canceled',
                self::flag($data['paused'] ?? null) || str_ends_with($type, '.paused') => 'paused',
                default => 'active',
            };
        }

        $text = static fn (mixed $v, int $max): ?string => (is_string($v) || is_int($v)) && (string) $v !== '' ? substr((string) $v, 0, $max) : null;
        $duration = is_string($data['duration_type'] ?? null) ? strtolower($data['duration_type']) : null;

        return [
            'kind' => $membership ? 'membership' : 'recurring_donation',
            'status' => $status,
            'level_id' => $membership ? $text($data['membership_level_id'] ?? null, 64) : null,
            'level_name' => $membership ? $text($data['membership_level_name'] ?? null, 191) : null,
            'duration_type' => in_array($duration, ['month', 'year'], true) ? $duration : null,
            'current_period_end' => self::timestamp($data['current_period_end'] ?? null),
        ];
    }

    /** Booleans arrive as real booleans or as "true"/"false" strings. */
    private static function flag(mixed $value): bool
    {
        return $value === true || (is_string($value) && strtolower(trim($value)) === 'true') || $value === 1;
    }

    private static function timestamp(mixed $value): ?int
    {
        if (is_int($value) || (is_string($value) && ctype_digit($value))) {
            return (int) $value > 0 ? (int) $value : null;
        }

        $time = is_string($value) && $value !== '' ? strtotime($value) : false;

        return $time === false || $time <= 0 ? null : $time;
    }
}
