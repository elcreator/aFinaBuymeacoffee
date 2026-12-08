<?php

use Elcreator\aFina\Events\Payments\PaymentContract;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Facts\DatabaseFactRegistry;
use Elcreator\aFina\Facts\FactQueries;
use Elcreator\aFina\Outbox\OutboxPublisher;
use Elcreator\aFina\Webhooks\UnprocessableWebhookException;
use Elcreator\aFinaBuymeacoffee\Payments\PaymentFactHandler;
use Elcreator\aFinaBuymeacoffee\Payments\RawNumbers;
use Elcreator\aFinaBuymeacoffee\Webhooks\BuymeacoffeeEvent;
use Illuminate\Support\Facades\DB;

/** A payment body built as text, so number literals stay exactly as written. */
function bmcPayBody(string $type = 'donation.created', string $amount = '15.0', string $currency = 'USD', array $data = [], int $eventId = 1234, string $fee = '0.75'): string
{
    $object = $data + [
        'id' => 98765, 'object' => 'payment', 'transaction_id' => 'pi_3QxxxxxYyyyyy', 'status' => 'succeeded',
        'currency' => $currency, 'supporter_id' => 42, 'supporter_name' => 'Alex', 'supporter_email' => 'alex@example.com',
        'support_note' => 'Keep up the great work!', 'message' => 'Alex bought 3 coffees', 'created_at' => 1719825600,
        'refunded_at' => null,
    ];
    $json = json_encode($object);
    $numbers = '"amount": ' . $amount . ', "total_amount_charged": ' . $amount . ($fee === '' ? '' : ', "application_fee": ' . $fee);

    return '{"event_id": ' . $eventId . ', "type": "' . $type . '", "live_mode": true, "created": 1719825700, "attempt": 1, "data": {'
        . $numbers . ', ' . substr($json, 1) . '}';
}

function bmcPay(string $type = 'donation.created', string $amount = '15.0', string $currency = 'USD', array $data = [], int $eventId = 1234, string $fee = '0.75'): BuymeacoffeeEvent
{
    return BuymeacoffeeEvent::parse(bmcPayBody($type, $amount, $currency, $data, $eventId, $fee));
}

beforeEach(function () {
    $this->app = bmcBoot();
    $this->connection = bmcConnection(bmcRepository());
    $this->handler = new PaymentFactHandler(new DatabaseFactRegistry(), new OutboxPublisher(new SubscriptionRegistry(), 'eu'), new FactQueries(), fn () => 1_800_000_000);
    $this->feed = fn (BuymeacoffeeEvent $e, string $env = 'live') => $this->handler->handle($this->connection, $e, $env);
    $this->facts = fn (string $kind = 'captured') => DB::table('afina_facts')->where('kind', $kind)->get();
    $this->events = fn () => DB::table('afina_events')->orderBy('stream_seq')->get();
    $this->payload = fn (int $index = 0) => json_decode(($this->events)()->get($index)->payload, true);
});

it('records 15.0 USD as 1500 minor units with the fee and one canonical event', function () {
    ($this->feed)(bmcPay());
    $fact = ($this->facts)()->first();

    expect(json_decode($fact->money, true))->toBe(['amount_minor' => 1500, 'currency' => 'USD'])
        ->and($fact->provider)->toBe('buymeacoffee')
        ->and($fact->account_key)->toBe('demo-creator')
        ->and($fact->environment)->toBe('live')
        ->and($fact->receipt_id)->toBe('donation:98765:captured')
        ->and(json_decode($fact->context, true)['fee_amount_minor'])->toBe(75)
        ->and(($this->events)())->toHaveCount(1)
        ->and(($this->events)()->first()->event_id)->toBe($fact->canonical_event_id)
        ->and(($this->events)()->first()->event_type)->toBe('PaymentCaptured');
});

it('answers existing for a retry with a different event id', function () {
    ($this->feed)(bmcPay(eventId: 1));
    ($this->feed)(bmcPay(eventId: 2));

    expect(($this->facts)())->toHaveCount(1)->and(($this->events)())->toHaveCount(1);
});

it('reads decimals exactly from the raw text', function (string $literal, string $currency, int $minor) {
    ($this->feed)(bmcPay(amount: $literal, currency: $currency, fee: ''));

    expect(json_decode(($this->facts)()->first()->money, true))->toBe(['amount_minor' => $minor, 'currency' => $currency]);
})->with([
    '0.1' => ['0.1', 'USD', 10],
    '19.99' => ['19.99', 'USD', 1999],
    '0.30000000000000004' => ['0.30', 'USD', 30],
    '1e2' => ['1e2', 'USD', 10000],
    '1.5E+1' => ['1.5E+1', 'EUR', 1500],
    '2e-1' => ['2e-1', 'USD', 20],
    'JPY 500' => ['500', 'JPY', 500],
    'JPY 500.0' => ['500.0', 'JPY', 500],
    'KWD' => ['1.234', 'KWD', 1234],
    'big' => ['90071992547409.91', 'USD', 9007199254740991],
]);

it('quarantines an amount it cannot read exactly', function (string $literal, string $currency) {
    expect(fn () => ($this->feed)(bmcPay(amount: $literal, currency: $currency)))->toThrow(UnprocessableWebhookException::class)
        ->and(DB::table('afina_facts')->count())->toBe(0);
})->with([
    'sub-minor fraction' => ['19.999', 'USD'],
    'JPY fraction' => ['500.5', 'JPY'],
    'zero' => ['0', 'USD'],
    'negative' => ['-5.00', 'USD'],
    'huge exponent' => ['1e400', 'USD'],
]);

it('quarantines a fact whose currency is ambiguous and never guesses one', function (mixed $currency) {
    $body = bmcPayBody();
    $body = str_replace('"currency":"USD"', '"currency":' . json_encode($currency), $body);

    expect(fn () => ($this->feed)(BuymeacoffeeEvent::parse($body)))->toThrow(UnprocessableWebhookException::class, 'ambiguous_currency')
        ->and(DB::table('afina_facts')->count())->toBe(0);
})->with([null, '', 'usd', 'US', 'XXX', 12, [['USD']]]);

it('keeps a EUR event as a EUR fact with no conversion or fee', function () {
    ($this->feed)(bmcPay(amount: '12.50', currency: 'EUR'));
    $fact = ($this->facts)()->first();

    expect(json_decode($fact->money, true))->toBe(['amount_minor' => 1250, 'currency' => 'EUR'])
        ->and(json_decode($fact->context, true))->not->toHaveKey('fee_amount_minor')
        ->and(($this->payload)()['fees'])->toBe([]);
});

it('omits a fee that is larger than the amount or unreadable', function (string $fee) {
    ($this->feed)(bmcPay(fee: $fee));

    expect(json_decode(($this->facts)()->first()->context, true))->not->toHaveKey('fee_amount_minor');
})->with(['bigger' => '99.0', 'sub-minor' => '0.755', 'negative' => '-1']);

it('records a refund as a separate fact that references the original', function () {
    ($this->feed)(bmcPay());
    $original = ($this->facts)()->first();
    ($this->feed)(bmcPay('donation.refunded', data: ['status' => 'refunded', 'refunded' => 'true', 'refunded_at' => 1719829200]));
    $refund = ($this->facts)('refunded')->first();
    $context = json_decode($refund->context, true);

    expect(($this->facts)())->toHaveCount(1)
        ->and(json_decode($refund->money, true))->toBe(['amount_minor' => 1500, 'currency' => 'USD'])
        ->and($refund->fact_id)->not->toBe($original->fact_id)
        ->and($context['refund_of_fact_id'])->toBe($original->fact_id)
        ->and($context['refund_of_receipt'])->toBe('donation:98765:captured')
        ->and($refund->occurred_at)->toStartWith('2024-07-01 10:20:00')
        ->and(($this->events)())->toHaveCount(2)
        ->and(($this->events)()->last()->event_type)->toBe('PaymentRefunded');
});

it('handles every payment family and ignores non-money events', function () {
    foreach (['extra_purchase', 'commission_order', 'wishlist_payment'] as $i => $family) {
        ($this->feed)(bmcPay($family . '.created', data: ['id' => 100 + $i, 'transaction_id' => 'pi_' . $i]));
    }

    ($this->feed)(bmcPay('extra_purchase.updated', data: ['id' => 100]));
    ($this->feed)(BuymeacoffeeEvent::parse('{"type":"membership.started","live_mode":true,"data":{"id":5,"amount":9.0,"currency":"USD"}}'));

    expect(($this->facts)()->pluck('receipt_id')->sort()->values()->all())
        ->toBe(['commission_order:101:captured', 'extra_purchase:100:captured', 'wishlist_payment:102:captured']);
});

it('keeps only extras ids and quantities for an extra purchase', function () {
    ($this->feed)(bmcPay('extra_purchase.created', data: ['extras' => [
        ['id' => 7, 'title' => 'Secret title', 'description' => 'Secret text', 'amount' => 5.0, 'quantity' => 2,
            'question_answers' => [['question' => 'Name?', 'answer' => 'Jana Novakova']]],
    ]]));
    $context = json_decode(($this->facts)()->first()->context, true);

    expect($context['extras'])->toBe([['id' => '7', 'quantity' => '2']])
        ->and(json_encode($context))->not->toContain('Secret')->and(json_encode($context))->not->toContain('Jana');
});

it('stores transaction_id as an alias scoped to buymeacoffee only', function () {
    ($this->feed)(bmcPay());
    $alias = DB::table('afina_event_aliases')->where('alias_type', 'transaction_id')->first();

    expect($alias->provider)->toBe('buymeacoffee')->and($alias->alias_value)->toBe('pi_3QxxxxxYyyyyy')
        ->and(DB::table('afina_event_aliases')->where('provider', '!=', 'buymeacoffee')->count())->toBe(0);
});

it('stores no email, name, note or message in facts, aliases or events', function () {
    ($this->feed)(bmcPay());
    ($this->feed)(bmcPay('donation.refunded', data: ['refunded_at' => 1719829200]));

    $dump = json_encode([DB::table('afina_facts')->get(), DB::table('afina_event_aliases')->get(), ($this->events)(), DB::table('afina_webhook_receipts')->get()]);

    foreach (['alex@example.com', 'Alex', 'great work', 'bought 3 coffees', 'supporter_name', 'supporter_email'] as $needle) {
        expect($dump)->not->toContain($needle);
    }

    expect(json_decode(($this->facts)()->first()->context, true)['supporter_id'])->toBe('42');
});

it('never creates live facts from a test environment event', function () {
    ($this->feed)(bmcPay(), 'test');

    expect(DB::table('afina_facts')->where('environment', 'live')->count())->toBe(0)
        ->and(DB::table('afina_facts')->where('environment', 'test')->count())->toBe(1)
        ->and(($this->events)())->toHaveCount(0);
});

it('extracts raw number literals from the data object only', function () {
    $raw = '{"amount": 1, "data": {"extras": [{"amount": 3}], "amount": 15.0, "application_fee": 1e1, "note": "\"amount\": 9", "currency": "USD"}}';

    expect(RawNumbers::dataLiterals($raw, ['amount', 'application_fee']))->toBe(['amount' => '15.0', 'application_fee' => '1e1'])
        ->and(RawNumbers::dataLiterals('{"data": {"amount": "15.0"}}', ['amount']))->toBe([])
        ->and(RawNumbers::toDecimal('1.5E+1'))->toBe('15')
        ->and(RawNumbers::toDecimal('2e-1'))->toBe('0.2');
});

it('publishes a capture in the payment event contract v1', function () {
    ($this->feed)(bmcPay());
    $fact = ($this->facts)()->first();
    $event = ($this->events)()->first();
    $payload = ($this->payload)();

    expect(PaymentContract::errors('PaymentCaptured', $payload))->toBe([])
        ->and($event->schema_version)->toBe(PaymentContract::VERSION)
        ->and($event->source)->toBe('buymeacoffee')
        ->and($event->source_entity_type)->toBe('payment')
        ->and($event->source_entity_id)->toBe('donation:98765:captured')
        ->and($event->connection_id)->toBe($this->connection->id())
        ->and($payload['amount_minor'])->toBe(1500)
        ->and($payload['currency'])->toBe('USD')
        ->and($payload['ledger_kind'])->toBe('final')
        ->and($payload['provider'])->toBe('buymeacoffee')
        ->and($payload['provider_ref'])->toBe('donation:98765:captured')
        ->and($payload['environment'])->toBe('live')
        ->and($payload['allocations'])->toBe([])
        ->and($payload['fees'])->toBe([['amount_minor' => 75, 'currency' => 'USD', 'kind' => 'platform']])
        ->and($payload['fact_id'])->toBe($fact->fact_id)
        ->and($payload['extras'])->toBe(['family' => 'donation', 'supporter_id' => '42']);

    foreach (['family', 'supporter_id', 'fee_amount_minor', 'refund_of_fact_id', 'refund_of_receipt'] as $legacy) {
        expect($payload)->not->toHaveKey($legacy);
    }
});

it('publishes a refund with the kind of its capture and a reference to it by fact and receipt', function () {
    ($this->feed)(bmcPay());
    $original = ($this->facts)()->first();
    ($this->feed)(bmcPay('donation.refunded', data: ['refunded_at' => 1719829200]));
    $payload = ($this->payload)(1);

    expect(($this->events)()->last()->event_type)->toBe('PaymentRefunded')
        ->and(PaymentContract::errors('PaymentRefunded', $payload))->toBe([])
        ->and($payload['ledger_kind'])->toBe('final')
        ->and($payload['fees'])->toBe([])
        ->and(json_decode(($this->facts)('refunded')->first()->context, true)['fee_amount_minor'])->toBe(75)
        ->and($payload['provider_ref'])->toBe('donation:98765:refunded')
        ->and($payload['fact_id'])->toBe(($this->facts)('refunded')->first()->fact_id)
        ->and($payload['refund_of'])->toBe(['fact_id' => $original->fact_id, 'provider_ref' => 'donation:98765:captured'])
        ->and($payload['extras'])->toBe(['family' => 'donation', 'supporter_id' => '42'])
        ->and($payload)->not->toHaveKey('refund_of_fact_id');
});

it('references the capture by receipt only when no accepted fact of it is found', function (?string $captureEnvironment) {
    if ($captureEnvironment !== null) {
        ($this->feed)(bmcPay(), $captureEnvironment);
    }

    ($this->feed)(bmcPay('donation.refunded', data: ['refunded_at' => 1719829200]));
    $payload = ($this->payload)();

    expect(PaymentContract::errors('PaymentRefunded', $payload))->toBe([])
        ->and($payload['refund_of'])->toBe(['provider_ref' => 'donation:98765:captured'])
        ->and(json_decode(($this->facts)('refunded')->first()->context, true))->not->toHaveKey('refund_of_fact_id');
})->with([
    'no capture' => [null],
    'capture in the test environment' => ['test'],
]);

it('finds the captured fact through the kernel fact queries', function () {
    ($this->feed)(bmcPay());
    $stored = (new FactQueries())->find('buymeacoffee', 'demo-creator', 'live', 'captured', 'donation:98765:captured');

    expect($stored?->factId)->toBe(($this->facts)()->first()->fact_id)
        ->and((new FactQueries())->find('buymeacoffee', 'other-creator', 'live', 'captured', 'donation:98765:captured'))->toBeNull();
});

it('nests the extras of an extra purchase under items and allocates nothing', function () {
    ($this->feed)(bmcPay('extra_purchase.created', data: ['extras' => [
        ['id' => 7, 'title' => 'Secret title', 'quantity' => 2],
        ['id' => 8, 'quantity' => 1],
    ]]));
    $payload = ($this->payload)();

    expect(PaymentContract::errors('PaymentCaptured', $payload))->toBe([])
        ->and($payload['allocations'])->toBe([])
        ->and($payload['extras'])->toBe([
            'family' => 'extra_purchase',
            'items' => [['id' => '7', 'quantity' => '2'], ['id' => '8', 'quantity' => '1']],
            'supporter_id' => '42',
        ])
        ->and(json_encode($payload))->not->toContain('Secret');
});

it('reports a zero fee and no fee at all as the contract wants them', function (string $fee, array $fees) {
    ($this->feed)(bmcPay(fee: $fee));

    expect(($this->payload)()['fees'])->toBe($fees);
})->with([
    'zero' => ['0', [['amount_minor' => 0, 'currency' => 'USD', 'kind' => 'platform']]],
    'absent' => ['', []],
]);
