<?php

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Webhooks\ConnectorWebhookIntake;
use Elcreator\aFina\Webhooks\SynchronousWebhookHandoff;
use Elcreator\aFina\Webhooks\VerifiedWebhook;
use Elcreator\aFina\Webhooks\WebhookReceipts;
use Elcreator\aFina\Webhooks\WebhookRegistry;
use Elcreator\aFina\Webhooks\WebhookRejectedException;
use Elcreator\aFina\Webhooks\WebhookRequest;
use Elcreator\aFinaBuymeacoffee\aFinaBuymeacoffeeServiceProvider;
use Elcreator\aFinaBuymeacoffee\Webhooks\BuymeacoffeeEvent;
use Elcreator\aFinaBuymeacoffee\Webhooks\BuymeacoffeeEventHandler;
use Elcreator\aFinaBuymeacoffee\Webhooks\BuymeacoffeeWebhookProcessor;
use Elcreator\aFinaBuymeacoffee\Webhooks\BuymeacoffeeWebhookVerifier;
use Illuminate\Support\Facades\DB;

/** Decoded OpenAPI example of donation.created. */
function bmcFixture(array $override = []): array
{
    $event = json_decode((string) file_get_contents(bmcPath('tests/Fixtures/donation-created.json')), true);

    return array_replace_recursive($event, $override);
}

function bmcRequest(array|string $event, ?string $secret = BMC_TEST_SECRET, bool $header = true): WebhookRequest
{
    $body = is_string($event) ? $event : json_encode($event);
    $headers = $header ? ['x-signature-sha256' => hash_hmac('sha256', $body, $secret ?? 'unused')] : [];

    return new WebhookRequest($body, $headers);
}

beforeEach(function () {
    $this->app = bmcBoot();
    $this->repo = bmcRepository();
    $this->handled = [];
    $handled = &$this->handled;
    $handler = new class ($handled) implements BuymeacoffeeEventHandler {
        public function __construct(private array &$handled)
        {
        }

        public function handle(Connection $connection, BuymeacoffeeEvent $event, string $environment): void
        {
            $this->handled[] = [$event->type, $event->dedupKey, $environment];
        }
    };
    $this->registry = new WebhookRegistry();
    $this->registry->register('buymeacoffee', new BuymeacoffeeWebhookVerifier($this->repo), new BuymeacoffeeWebhookProcessor($handler));
    $receipts = new WebhookReceipts();
    $this->intakeFor = fn () => new ConnectorWebhookIntake($this->repo, $this->registry, $receipts, new SynchronousWebhookHandoff($this->registry, $receipts));
    $this->intake = ($this->intakeFor)();
    $this->connection = bmcConnection($this->repo);
    $this->send = fn (WebhookRequest $r, ?Connection $c = null) => $this->intake->handle(($c ?? $this->connection)->publicId(), $r);
    $this->receipts = fn () => DB::table('afina_webhook_receipts')->orderBy('received_at')->get();
});

it('accepts a valid signed delivery and hands it off after a durable receipt', function () {
    $response = ($this->send)(bmcRequest(bmcFixture()));
    $receipt = ($this->receipts)()->first();

    expect($response->status)->toBe(200)
        ->and($receipt->state)->toBe('processed')
        ->and($receipt->environment)->toBe('live')
        ->and($receipt->event_type)->toBe('donation.created')
        ->and($this->handled)->toBe([['donation.created', 'donation.created|98765|succeeded', 'live']]);
});

it('rejects a wrong signature, a missing header, an empty header and a missing secret with no receipt', function () {
    $good = bmcFixture();

    foreach ([
        bmcRequest($good, 'another-secret'),
        bmcRequest($good, null, false),
        new WebhookRequest(json_encode($good), ['x-signature-sha256' => '']),
    ] as $request) {
        expect(($this->send)($request)->status)->toBe(401);
    }

    $bare = bmcConnection($this->repo, 'live', false, 'active', 'bare-page');

    expect(($this->send)(bmcRequest($good, ''), $bare)->status)->toBe(401)
        ->and(($this->receipts)()->count())->toBe(0)
        ->and($this->handled)->toBe([]);
});

it('verifies the exact raw bytes, not a re-encoding', function () {
    $body = json_encode(bmcFixture());
    $request = bmcRequest($body);
    $spaced = new WebhookRequest(str_replace('{', '{ ', $body), $request->headers);

    expect(($this->send)($spaced)->status)->toBe(401)
        ->and(($this->send)($request)->status)->toBe(200);
});

it('accepts an upper-case hex signature', function () {
    $body = json_encode(bmcFixture());
    $request = new WebhookRequest($body, ['x-signature-sha256' => strtoupper(hash_hmac('sha256', $body, BMC_TEST_SECRET))]);

    expect(($this->send)($request)->status)->toBe(200);
});

it('never turns a test event into live data: refused on a live connection, test environment on a test one', function () {
    $test = bmcFixture(['live_mode' => false, 'event_id' => 1]);

    expect(($this->send)(bmcRequest($test))->status)->toBe(401)
        ->and(($this->receipts)()->count())->toBe(0);

    $sandbox = bmcConnection($this->repo, 'test');

    expect(($this->send)(bmcRequest($test), $sandbox)->status)->toBe(200)
        ->and(($this->send)(bmcRequest(bmcFixture()), $sandbox)->status)->toBe(401)
        ->and(($this->receipts)()->first()->environment)->toBe('test')
        ->and($this->handled[0][2])->toBe('test');
});

it('keys the dedup on the natural key, so a retry with a new event_id and attempt is a duplicate', function () {
    $first = ($this->send)(bmcRequest(bmcFixture()));
    $retry = ($this->send)(bmcRequest(bmcFixture(['event_id' => 5678, 'attempt' => 2])));
    $same = ($this->send)(bmcRequest(bmcFixture()));

    expect($first->body)->toBe(['status' => 'accepted'])
        ->and($retry->status)->toBe(200)
        ->and($retry->body)->toBe(['status' => 'duplicate'])
        ->and($same->body)->toBe(['status' => 'duplicate'])
        ->and(($this->receipts)()->count())->toBe(1)
        ->and($this->handled)->toHaveCount(1);
});

it('keeps a refund of the same payment as a separate delivery', function () {
    ($this->send)(bmcRequest(bmcFixture()));
    $refund = ($this->send)(bmcRequest(bmcFixture(['type' => 'donation.refunded', 'data' => ['status' => 'refunded', 'refunded' => 'true']])));

    expect($refund->body)->toBe(['status' => 'accepted'])
        ->and(array_column($this->handled, 1))->toBe(['donation.created|98765|succeeded', 'donation.refunded|98765|refunded']);
});

it('derives the same key from a subscription state event regardless of delivery counters', function () {
    $event = ['event_id' => 7, 'type' => 'membership.started', 'live_mode' => true, 'created' => 1719825600, 'attempt' => 1,
        'data' => ['id' => 'sub-31', 'status' => 'active', 'membership_level_name' => 'Gold']];
    $retry = array_replace($event, ['event_id' => 8, 'attempt' => 3]);

    $key = BuymeacoffeeEvent::parse(json_encode($event))->dedupKey;

    expect($key)->toMatch('/^membership\.started\|sub-31\|active\|1719825600\|[0-9a-f]{12}$/')
        ->and(BuymeacoffeeEvent::parse(json_encode($retry))->dedupKey)->toBe($key)
        ->and(BuymeacoffeeEvent::parse(json_encode(bmcFixture(['type' => 'extra_purchase.updated', 'created' => 55])))->dedupKey)
        ->toBe('extra_purchase.updated|98765|succeeded|55')
        ->and(BuymeacoffeeEvent::parse(json_encode(bmcFixture(['created' => 55])))->dedupKey)->toBe('donation.created|98765|succeeded');
});

it('keeps distinct state changes apart and dedups a retry of one', function () {
    $update = fn (int $created, int $eventId = 1, int $attempt = 1) => bmcRequest(['event_id' => $eventId, 'type' => 'membership.updated',
        'live_mode' => true, 'created' => $created, 'attempt' => $attempt,
        'data' => ['id' => 'sub-31', 'status' => 'active', 'amount' => 5 + $created % 7]]);

    $a = ($this->send)($update(1719825600));
    $b = ($this->send)($update(1719829200, 2));
    $retry = ($this->send)($update(1719825600, 9, 3));

    expect($a->body)->toBe(['status' => 'accepted'])
        ->and($b->body)->toBe(['status' => 'accepted'])
        ->and($retry->status)->toBe(200)
        ->and($retry->body)->toBe(['status' => 'duplicate'])
        ->and(($this->receipts)()->count())->toBe(2)
        ->and($this->handled)->toHaveCount(2);
});

it('answers 2xx and quarantines a signed but unknown or unparseable event', function () {
    $cases = [
        'unknown_type' => bmcFixture(['type' => 'gift.created']),
        'missing_object_id' => bmcFixture(['data' => ['id' => null]]),
        'object_id_too_long' => bmcFixture(['data' => ['id' => str_repeat('a', 65)]]),
        'malformed_body' => '{not json',
        'missing_live_mode' => array_diff_key(bmcFixture(), ['live_mode' => 1]),
    ];

    foreach ($cases as $request) {
        expect(($this->send)(bmcRequest($request))->status)->toBe(200);
    }

    $rows = ($this->receipts)();

    expect($rows->pluck('state')->unique()->all())->toBe(['quarantined'])
        ->and($rows->pluck('reason')->all())->toBe(array_keys($cases))
        ->and($this->handled)->toBe([]);
});

it('quarantines an object id longer than 64 characters without a natural key, and accepts 64', function () {
    $long = BuymeacoffeeEvent::parse(json_encode(bmcFixture(['type' => 'membership.started', 'data' => ['id' => str_repeat('a', 65)]])));
    $fits = bmcFixture(['data' => ['id' => str_repeat('b', 64)]]);

    expect($long->problem)->toBe('object_id_too_long')
        ->and($long->dedupKey)->toBeNull()
        ->and(($this->send)(bmcRequest($fits))->body)->toBe(['status' => 'accepted'])
        ->and($this->handled)->toBe([['donation.created', 'donation.created|' . str_repeat('b', 64) . '|succeeded', 'live']]);
});

it('keeps two state changes of one second apart when the parsed state differs, and ignores raw noise', function () {
    $update = fn (array $data) => BuymeacoffeeEvent::parse(json_encode(['event_id' => 1, 'type' => 'membership.updated', 'live_mode' => true,
        'created' => 1719825600, 'data' => $data + ['id' => 'sub-31', 'status' => 'active', 'membership_level_id' => 7, 'current_period_end' => 1_800_000_000]]))->dedupKey;
    $base = $update([]);

    expect($update(['membership_level_id' => 8]))->not->toBe($base)
        ->and($update(['current_period_end' => 1_800_086_400]))->not->toBe($base)
        ->and($update(['duration_type' => 'year']))->not->toBe($base)
        ->and($update(['membership_level_id' => '7']))->toBe($base)
        ->and($update(['supporter_email' => 'alex@example.com', 'amount' => 9]))->toBe($base)
        // A long name truncated mid-character still hashes by its content.
        ->and($update(['membership_level_name' => str_repeat('é', 120) . 'A']))->not->toBe($update(['membership_level_name' => str_repeat('ü', 120) . 'A']));
});

it('tolerates extra and missing envelope fields', function () {
    $event = BuymeacoffeeEvent::parse(json_encode(['type' => 'donation.created', 'live_mode' => true, 'data' => ['id' => 9], 'surprise' => 1]));

    expect($event->problem)->toBeNull()
        ->and($event->deliveryId)->toBeNull()
        ->and($event->attempt)->toBeNull()
        ->and($event->dedupKey)->toBe('donation.created|9|');
});

it('verifier throws only for authentication failures', function () {
    $verifier = new BuymeacoffeeWebhookVerifier($this->repo);

    expect($verifier->verify(bmcRequest('{garbage'), $this->connection))->toBeInstanceOf(VerifiedWebhook::class)
        ->and(fn () => $verifier->verify(bmcRequest(bmcFixture(), 'x'), $this->connection))->toThrow(WebhookRejectedException::class);
});

it('registers the verifier and processor with the kernel registry from the provider', function () {
    $this->app->instance(\Elcreator\aFina\Connections\ConnectionRepository::class, $this->repo);
    $this->app->instance(\Elcreator\aFina\Events\EventPublisher::class, new \Elcreator\aFina\Outbox\OutboxPublisher(new \Elcreator\aFina\Events\SubscriptionRegistry(), 'eu'));
    $this->app->instance(\Elcreator\aFina\Facts\CanonicalFactRegistry::class, new \Elcreator\aFina\Facts\DatabaseFactRegistry());
    $provider = new aFinaBuymeacoffeeServiceProvider($this->app);
    $provider->register();
    $this->app->singleton(WebhookRegistry::class);
    $registry = $this->app->make(WebhookRegistry::class);

    expect($registry->verifier('buymeacoffee'))->toBeInstanceOf(BuymeacoffeeWebhookVerifier::class)
        ->and($registry->processor('buymeacoffee'))->toBeInstanceOf(BuymeacoffeeWebhookProcessor::class);
});

it('keeps the synchronous intake path fast on SQLite', function () {
    $intake = $this->intake;
    $times = [];

    for ($i = 1; $i <= 30; $i++) {
        $request = bmcRequest(bmcFixture(['data' => ['id' => 1000 + $i]]));
        $start = hrtime(true);
        $status = $intake->handle($this->connection->publicId(), $request)->status;
        $times[] = (hrtime(true) - $start) / 1e6;
        expect($status)->toBe(200);
    }

    sort($times);

    // The contract is 1 s p95; the bound is generous to stay stable on slow machines.
    expect($times[(int) floor(0.95 * (count($times) - 1))])->toBeLessThan(1000.0);
});

it('registers no webhook handler on an aFina too old for the package, logs why once, and lets the kernel refuse', function () {
    $logger = new class extends \Psr\Log\AbstractLogger {
        public array $records = [];

        public function log($level, string|\Stringable $message, array $context = []): void
        {
            $this->records[] = [$level, (string) $message];
        }
    };
    $this->app->instance(\Psr\Log\LoggerInterface::class, $logger);
    $this->app->instance(\Elcreator\aFina\Connections\ConnectionRepository::class, $this->repo);
    $this->app->instance(\Elcreator\aFinaBuymeacoffee\KernelSupport::class, new \Elcreator\aFinaBuymeacoffee\KernelSupport(
        static fn (string $class) => $class !== \Elcreator\aFina\Facts\FactQueries::class,
    ));
    (new aFinaBuymeacoffeeServiceProvider($this->app))->register();
    $this->app->singleton(WebhookRegistry::class);
    $registry = $this->app->make(WebhookRegistry::class);
    $receipts = new WebhookReceipts();
    $intake = new ConnectorWebhookIntake($this->repo, $registry, $receipts, new SynchronousWebhookHandoff($registry, $receipts));

    expect($registry->verifier('buymeacoffee'))->toBeNull()
        ->and($registry->processor('buymeacoffee'))->toBeNull()
        ->and($intake->handle($this->connection->publicId(), bmcRequest(bmcFixture()))->status)->toBe(404)
        ->and(($this->receipts)())->toHaveCount(0)
        ->and($logger->records)->toHaveCount(1)
        ->and($logger->records[0][0])->toBe('error')
        ->and($logger->records[0][1])->toContain('Elcreator\\aFina\\Facts\\FactQueries')
        ->and($logger->records[0][1])->toContain('too old');
});
