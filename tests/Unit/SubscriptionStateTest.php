<?php

use Illuminate\Support\Facades\Schema;

use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Outbox\OutboxPublisher;
use Elcreator\aFinaBuymeacoffee\Connection\BuymeacoffeeConnector;
use Elcreator\aFinaBuymeacoffee\Subscriptions\SubscriptionHealth;
use Elcreator\aFinaBuymeacoffee\Subscriptions\SubscriptionStateHandler;
use Elcreator\aFina\Webhooks\ConnectorWebhookIntake;
use Elcreator\aFina\Webhooks\SynchronousWebhookHandoff;
use Elcreator\aFina\Webhooks\WebhookReceipts;
use Elcreator\aFina\Webhooks\WebhookRegistry;
use Elcreator\aFina\Webhooks\WebhookRequest;
use Elcreator\aFinaBuymeacoffee\Webhooks\BuymeacoffeeEvent;
use Elcreator\aFinaBuymeacoffee\Webhooks\BuymeacoffeeWebhookProcessor;
use Elcreator\aFinaBuymeacoffee\Webhooks\BuymeacoffeeWebhookVerifier;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

function bmcSubEvent(string $type, int $created, array $data = [], bool $live = true): BuymeacoffeeEvent
{
    $data += ['id' => 501, 'object' => 'membership', 'duration_type' => 'month', 'membership_level_id' => 7,
        'membership_level_name' => 'Gold', 'status' => str_ends_with($type, 'cancelled') ? 'canceled' : (str_ends_with($type, 'paused') ? 'paused' : 'active'),
        'canceled' => 'false', 'paused' => 'false', 'current_period_end' => 1_800_000_000,
        'supporter_name' => 'Alex', 'supporter_email' => 'alex@example.com', 'supporter_id' => 42,
        'support_note' => 'Secret note', 'supporter_feedback' => 'Great', 'note_hidden' => true];

    return BuymeacoffeeEvent::parse(json_encode(['event_id' => $created, 'type' => $type, 'live_mode' => $live, 'created' => $created, 'attempt' => 1, 'data' => $data]));
}

beforeEach(function () {
    $this->app = bmcBoot();
    $this->now = 1_700_000_000;
    $this->handler = new SubscriptionStateHandler(new OutboxPublisher(new SubscriptionRegistry(), 'eu'), fn () => $this->now);
    $this->connection = bmcConnection(bmcRepository());
    $this->feed = fn (BuymeacoffeeEvent $e, string $env = 'live') => $this->handler->handle($this->connection, $e, $env);
    $this->rows = fn (string $env = 'live') => DB::table('afina_bmc_subscriptions')->where('environment', $env)->get();
    $this->published = fn () => DB::table('afina_events')->where('event_type', 'SupportStatusChanged')->orderBy('stream_seq')->get();
});

it('ends at the state of the latest created in any delivery order', function () {
    $started = bmcSubEvent('membership.started', 100);
    $paused = bmcSubEvent('membership.paused', 200);
    $cancelled = bmcSubEvent('membership.cancelled', 300);

    foreach ([[$started, $paused, $cancelled], [$cancelled, $paused, $started], [$paused, $cancelled, $started], [$cancelled, $started, $paused]] as $i => $order) {
        DB::table('afina_bmc_subscriptions')->delete();

        foreach ($order as $event) {
            ($this->feed)($event);
        }

        $row = ($this->rows)()->first();
        expect(($this->rows)())->toHaveCount(1)
            ->and($row->status)->toBe('canceled')
            ->and((int) $row->last_created)->toBe(300)
            ->and($row->level_name)->toBe('Gold')
            ->and((int) $row->current_period_end)->toBe(1_800_000_000);
    }
});

it('lets the further state win when created is equal', function () {
    ($this->feed)(bmcSubEvent('membership.cancelled', 100));
    ($this->feed)(bmcSubEvent('membership.updated', 100));

    expect(($this->rows)()->first()->status)->toBe('canceled');
});

it('keeps test events away from live rows and does not announce them', function () {
    ($this->feed)(bmcSubEvent('membership.started', 100));
    ($this->feed)(bmcSubEvent('membership.cancelled', 900, live: false), 'test');

    expect(($this->rows)()->first()->status)->toBe('active')
        ->and(($this->rows)('test')->first()->status)->toBe('canceled')
        ->and(($this->published)())->toHaveCount(1);
});

it('stores no supporter data', function () {
    ($this->feed)(bmcSubEvent('membership.started', 100));
    ($this->feed)(bmcSubEvent('recurring_donation.started', 110, ['id' => 502, 'object' => 'recurring_donation']));

    $columns = Schema::getColumnListing('afina_bmc_subscriptions');
    $dump = json_encode([DB::table('afina_bmc_subscriptions')->get(), DB::table('afina_bmc_activity')->get(), ($this->published)()]);

    expect($columns)->not->toContain('supporter_email', 'supporter_name', 'supporter_id', 'support_note', 'supporter_feedback', 'note_hidden')
        ->and($dump)->not->toContain('alex@example.com')->not->toContain('Alex')->not->toContain('Secret note')->not->toContain('Great')
        ->and(($this->rows)()->firstWhere('subscription_id', '502')->level_id)->toBeNull();
});

it('publishes SupportStatusChanged once per real change', function () {
    ($this->feed)(bmcSubEvent('membership.started', 100));
    ($this->feed)(bmcSubEvent('membership.updated', 150)); // nothing changed
    ($this->feed)(bmcSubEvent('membership.started', 100)); // retry
    ($this->feed)(bmcSubEvent('membership.paused', 200));
    ($this->feed)(bmcSubEvent('membership.started', 50)); // stale
    ($this->feed)(bmcSubEvent('membership.updated', 250, ['membership_level_name' => 'Platinum', 'status' => 'paused']));

    $events = ($this->published)();
    $payloads = $events->map(fn ($e) => json_decode($e->payload, true));

    expect($events)->toHaveCount(3)
        ->and($payloads->pluck('status')->all())->toBe(['active', 'paused', 'paused'])
        ->and($payloads[1]['previous_status'])->toBe('active')
        ->and($payloads[2]['level_name'])->toBe('Platinum')
        ->and(($this->rows)()->first()->revision)->toEqual(3);
});

it('parses booleans and missing status tolerantly', function () {
    ($this->feed)(bmcSubEvent('membership.updated', 100, ['status' => 'bogus', 'canceled' => 'true']));
    ($this->feed)(bmcSubEvent('recurring_donation.updated', 100, ['id' => 9, 'status' => null, 'paused' => true, 'duration_type' => 'week', 'current_period_end' => 'oops']));
    ($this->feed)(bmcSubEvent('membership.started', 100, ['id' => 10, 'cancel_at_period_end' => 'true']));

    $rows = ($this->rows)()->keyBy('subscription_id');

    expect($rows['501']->status)->toBe('canceled')
        ->and($rows['9']->status)->toBe('paused')
        ->and($rows['9']->duration_type)->toBeNull()
        ->and($rows['9']->current_period_end)->toBeNull()
        ->and($rows['10']->status)->toBe('active');
});

it('warns when subscriptions are active and the webhook went silent', function () {
    $health = fn (int $clock) => (new BuymeacoffeeConnector(bmcRepository(), fn () => 'https://example.test', new SubscriptionHealth(35, fn () => $clock)));
    $check = fn (int $clock) => collect($health($clock)->health($this->connection)['checks'])->firstWhere('level', 'warning');
    $day = 86400;

    expect($check($this->now))->toBeNull(); // nothing active yet

    ($this->feed)(bmcSubEvent('membership.started', 100));

    expect($check($this->now + 35 * $day))->toBeNull()
        ->and($check($this->now + 36 * $day)['message'])->toBe('aFinaBuymeacoffee::global.health_silent_message')
        ->and($health($this->now + 36 * $day)->health($this->connection)['ok'])->toBeTrue();

    // Any event, even a donation, proves the webhook works.
    $this->now += 30 * $day;
    $this->handler->handle($this->connection, BuymeacoffeeEvent::parse(file_get_contents(bmcPath('tests/Fixtures/donation-created.json'))), 'live');

    expect($check($this->now + 30 * $day))->toBeNull();

    ($this->feed)(bmcSubEvent('membership.cancelled', 200));

    expect($check($this->now + 400 * $day))->toBeNull(); // no active subscription left
});

it('applies on top of the row that won a concurrent insert, retrying only once', function () {
    $raced = false;
    // The competing delivery commits its row right before our insert runs.
    DB::connection()->beforeExecuting(function (string $sql) use (&$raced) {
        if (!$raced && str_starts_with(strtolower($sql), 'insert into "afina_bmc_subscriptions"')) {
            $raced = true;
            DB::connection()->getPdo()->exec("insert into afina_bmc_subscriptions (connection_id, environment, subscription_id, kind, status, last_created, revision)
                values ('{$this->connection->id()}', 'live', '501', 'membership', 'active', 100, 1)");
        }
    });

    ($this->feed)(bmcSubEvent('membership.cancelled', 200));

    $row = ($this->rows)()->first();

    expect($raced)->toBeTrue()
        ->and(($this->rows)())->toHaveCount(1)
        ->and($row->status)->toBe('canceled')
        ->and((int) $row->revision)->toBe(2);
});

it('rethrows a second unique violation and never retries other database errors', function (string $message, int $attempts) {
    $inserts = 0;
    DB::connection()->beforeExecuting(function (string $sql) use (&$inserts) {
        $inserts += str_starts_with(strtolower($sql), 'insert into "afina_bmc_subscriptions"') ? 1 : 0;
    });
    DB::statement("create trigger bmc_fail before insert on afina_bmc_subscriptions begin select raise(abort, '{$message}'); end");
    $thrown = null;

    try {
        ($this->feed)(bmcSubEvent('membership.started', 100));
    } catch (QueryException $e) {
        $thrown = $e;
    }

    expect($thrown)->toBeInstanceOf(QueryException::class)
        ->and($thrown instanceof UniqueConstraintViolationException)->toBe($attempts === 2)
        ->and($inserts)->toBe($attempts)
        ->and(($this->rows)())->toHaveCount(0);
})->with([
    'unique, retried once' => ['UNIQUE constraint failed: afina_bmc_subscriptions.subscription_id', 2],
    'other error, not retried' => ['value too long for column', 1],
]);

it('keeps the first stored state for a same-second change it cannot order, through the real intake', function () {
    $repo = bmcRepository();
    $connection = bmcConnection($repo, account: 'state-page');
    $registry = new WebhookRegistry();
    $registry->register('buymeacoffee', new BuymeacoffeeWebhookVerifier($repo), new BuymeacoffeeWebhookProcessor($this->handler));
    $receipts = new WebhookReceipts();
    $intake = new ConnectorWebhookIntake($repo, $registry, $receipts, new SynchronousWebhookHandoff($registry, $receipts));
    $send = function (int $level, int $eventId) use ($intake, $connection) {
        $body = json_encode(['event_id' => $eventId, 'type' => 'membership.updated', 'live_mode' => true, 'created' => 1719825600, 'attempt' => 1,
            'data' => ['id' => 'sub-31', 'status' => 'active', 'membership_level_id' => $level, 'membership_level_name' => 'Level ' . $level]]);

        return $intake->handle($connection->publicId(), new WebhookRequest($body, ['x-signature-sha256' => hash_hmac('sha256', $body, BMC_TEST_SECRET)]));
    };

    $seven = $send(7, 1);
    $eight = $send(8, 2);
    $retry = $send(7, 3);
    $row = DB::table('afina_bmc_subscriptions')->where('connection_id', $connection->id())->first();

    expect($seven->body)->toBe(['status' => 'accepted'])
        ->and($eight->body)->toBe(['status' => 'accepted'])
        ->and($retry->body)->toBe(['status' => 'duplicate'])
        ->and(DB::table('afina_webhook_receipts')->where('connection_id', $connection->id())->pluck('state')->all())->toBe(['processed', 'processed'])
        ->and($row->level_id)->toBe('7')
        ->and((int) $row->revision)->toBe(1)
        ->and(($this->published)()->map(fn ($e) => json_decode($e->payload, true)['level_id'])->all())->toBe(['7']);
});

it('ignores a delayed same-second change at the same status and announces nothing for it', function () {
    ($this->feed)(bmcSubEvent('membership.updated', 100, ['membership_level_id' => 8]));
    ($this->feed)(bmcSubEvent('membership.updated', 100, ['membership_level_id' => 7]));

    $row = ($this->rows)()->first();

    expect($row->level_id)->toBe('8')
        ->and((int) $row->revision)->toBe(1)
        ->and(($this->published)()->map(fn ($e) => json_decode($e->payload, true)['level_id'])->all())->toBe(['8']);
});

it('takes a later period end at the same created and status as newer, and never an earlier one', function () {
    ($this->feed)(bmcSubEvent('membership.updated', 100));
    ($this->feed)(bmcSubEvent('membership.updated', 100, ['current_period_end' => 1_802_592_000, 'membership_level_id' => 8]));
    ($this->feed)(bmcSubEvent('membership.updated', 100, ['current_period_end' => 1_800_000_000, 'membership_level_id' => 9]));

    $row = ($this->rows)()->first();

    expect($row->level_id)->toBe('8')
        ->and((int) $row->current_period_end)->toBe(1_802_592_000)
        ->and((int) $row->revision)->toBe(2)
        ->and(($this->published)()->map(fn ($e) => json_decode($e->payload, true)['level_id'])->all())->toBe(['7', '8']);
});

it('keeps a lower status losing at the same created even when other fields changed', function () {
    ($this->feed)(bmcSubEvent('membership.paused', 100));
    ($this->feed)(bmcSubEvent('membership.updated', 100, ['membership_level_id' => 8]));

    $row = ($this->rows)()->first();

    expect($row->status)->toBe('paused')
        ->and($row->level_id)->toBe('7');
});
