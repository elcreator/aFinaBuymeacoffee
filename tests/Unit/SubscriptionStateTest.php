<?php

use Illuminate\Support\Facades\Schema;

use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Outbox\OutboxPublisher;
use Elcreator\aFinaBuymeacoffee\Connection\BuymeacoffeeConnector;
use Elcreator\aFinaBuymeacoffee\Subscriptions\SubscriptionHealth;
use Elcreator\aFinaBuymeacoffee\Subscriptions\SubscriptionStateHandler;
use Elcreator\aFinaBuymeacoffee\Webhooks\BuymeacoffeeEvent;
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
