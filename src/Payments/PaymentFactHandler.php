<?php

namespace Elcreator\aFinaBuymeacoffee\Payments;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Events\CurrencyTable;
use Elcreator\aFina\Events\EventPublisher;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\MoneyException;
use Elcreator\aFina\Events\Payments\PaymentEvents;
use Elcreator\aFina\Events\Payments\PaymentFee;
use Elcreator\aFina\Events\Payments\PaymentReference;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Facts\CanonicalFactRegistry;
use Elcreator\aFina\Facts\CanonicalFactResult;
use Elcreator\aFina\Facts\FactCandidate;
use Elcreator\aFina\Facts\FactQueries;
use Elcreator\aFina\Webhooks\UnprocessableWebhookException;
use Elcreator\aFinaBuymeacoffee\Webhooks\BuymeacoffeeEvent;
use Elcreator\aFinaBuymeacoffee\Webhooks\BuymeacoffeeEventHandler;
use Illuminate\Support\Facades\DB;

/**
 * Turns a payment event into a canonical fact and announces it as a `PaymentCaptured` or
 * `PaymentRefunded` of the kernel's payment event contract. The fact is exactly what the event
 * says: its own `currency`, never converted (with localized pricing the currency of the fee is not
 * stated, so the fee is only summarised where it cannot be mistaken). A refund is a separate fact
 * that points at the captured one. Only amount, currency, time, ids and the opaque supporter id are
 * kept; names, emails, notes, addresses, attachments and answers are dropped here.
 */
final class PaymentFactHandler implements BuymeacoffeeEventHandler
{
    public const PROVIDER = 'buymeacoffee';
    public const PRODUCER = 'afinabuymeacoffee';
    public const FAMILIES = ['donation', 'extra_purchase', 'commission_order', 'wishlist_payment'];
    public const CAPTURED = 'captured';
    public const REFUNDED = 'refunded';

    /** Every payment here is final money; a refund keeps the kind of its capture. */
    public const LEDGER_KIND = 'final';

    /** Fees are only summarised in the payout currency, where amount and fee are surely one currency. */
    private const FEE_CURRENCY = 'USD';

    /** @param \Closure(): int|null $clock unix time, injectable for tests */
    public function __construct(
        private CanonicalFactRegistry $facts,
        private EventPublisher $publisher,
        private FactQueries $queries,
        private ?\Closure $clock = null,
    ) {
    }

    /** @return array{0: string, 1: string}|null family and kind, null for events that carry no money movement */
    public static function classify(string $type): ?array
    {
        foreach (self::FAMILIES as $family) {
            if ($type === $family . '.created') {
                return [$family, self::CAPTURED];
            }

            if ($type === $family . '.refunded') {
                return [$family, self::REFUNDED];
            }
        }

        return null;
    }

    public function handle(Connection $connection, BuymeacoffeeEvent $event, string $environment): void
    {
        $class = self::classify($event->type);

        if ($class === null) {
            return;
        }

        [$family, $kind] = $class;
        $data = $event->data;
        $currency = $data['currency'] ?? null;

        // The currency is taken verbatim; anything that is not a known ISO code is ambiguous.
        if (!is_string($currency) || !preg_match('/^[A-Z]{3}$/D', $currency) || CurrencyTable::exponent($currency) === null) {
            throw new UnprocessableWebhookException('ambiguous_currency');
        }

        $money = $this->money($event->numbers['amount'] ?? null, $currency);
        $fee = $this->fee($event->numbers['application_fee'] ?? null, $currency, $money);
        $occurred = $this->occurredAt($event, $kind);
        $receipt = $family . ':' . $data['id'] . ':' . $kind;
        $capturedReceipt = $family . ':' . $data['id'] . ':' . self::CAPTURED;

        DB::transaction(function () use ($connection, $event, $environment, $family, $kind, $money, $fee, $occurred, $receipt, $capturedReceipt) {
            $account = $connection->accountKey();
            $original = $kind === self::REFUNDED ? $this->originalFact($account, $environment, $capturedReceipt) : null;
            $context = array_filter([
                'family' => $family,
                'supporter_id' => $this->opaque($event->data['supporter_id'] ?? null),
                'fee_amount_minor' => $fee,
                'refund_of_receipt' => $kind === self::REFUNDED ? $capturedReceipt : null,
                'refund_of_fact_id' => $original,
            ], static fn ($v) => $v !== null);
            $extras = $family === 'extra_purchase' ? $this->extras($event->data['extras'] ?? null) : [];

            if ($extras !== []) {
                $context['extras'] = $extras;
            }

            $transaction = $this->opaque($event->data['transaction_id'] ?? null);
            $candidate = new FactCandidate(
                $kind, self::PRODUCER, self::PROVIDER, $account, $environment, $receipt, $money, $occurred,
                aliases: $transaction === null ? [] : ['transaction_id' => $transaction],
                context: $context,
            );

            $result = $this->facts->record($candidate);

            // A test-button event is recorded apart and never announced; a replay or conflict is not announced twice.
            if ($result->status === CanonicalFactResult::CREATED && $environment === 'live') {
                $this->publish($connection, $kind, $environment, $receipt, $result, $money, $occurred, $context);
            }
        });
    }

    private function money(?string $literal, string $currency): Money
    {
        $decimal = $literal === null ? null : RawNumbers::toDecimal($literal);

        try {
            $money = $decimal === null ? null : Money::fromDecimalString($decimal, $currency);
        } catch (MoneyException) {
            $money = null;
        }

        if ($money === null || $money->amount_minor <= 0) {
            throw new UnprocessableWebhookException('invalid_amount');
        }

        return $money;
    }

    private function fee(?string $literal, string $currency, Money $amount): ?int
    {
        if ($literal === null || $currency !== self::FEE_CURRENCY) {
            return null;
        }

        try {
            $decimal = RawNumbers::toDecimal($literal);
            $fee = $decimal === null ? null : Money::fromDecimalString($decimal, $currency);
        } catch (MoneyException) {
            return null;
        }

        return $fee !== null && $fee->amount_minor >= 0 && $fee->amount_minor <= $amount->amount_minor ? $fee->amount_minor : null;
    }

    private function occurredAt(BuymeacoffeeEvent $event, string $kind): string
    {
        $data = $event->data;
        $candidates = $kind === self::REFUNDED
            ? [$data['refunded_at'] ?? null, $data['created_at'] ?? null, $event->created]
            : [$data['created_at'] ?? null, $event->created];

        foreach ($candidates as $value) {
            if (is_int($value) || (is_string($value) && ctype_digit($value))) {
                $time = (int) $value > 0 ? (int) $value : null;
            } else {
                $parsed = is_string($value) && $value !== '' ? strtotime($value) : false;
                $time = $parsed === false || $parsed <= 0 ? null : $parsed;
            }

            if ($time !== null) {
                return Timestamp::format((new \DateTimeImmutable())->setTimestamp($time));
            }
        }

        return Timestamp::format((new \DateTimeImmutable())->setTimestamp($this->now()));
    }

    private function now(): int
    {
        return $this->clock === null ? time() : ($this->clock)();
    }

    private function originalFact(string $account, string $environment, string $receipt): ?string
    {
        return $this->queries->find(self::PROVIDER, $account, $environment, self::CAPTURED, $receipt)?->factId;
    }

    private function opaque(mixed $value): ?string
    {
        return (is_int($value) || is_string($value)) && (string) $value !== '' && strlen((string) $value) <= 191 ? (string) $value : null;
    }

    /** @return list<array{id: string, quantity: string}> only the ids and quantities of the snapshot */
    private function extras(mixed $extras): array
    {
        $out = [];

        foreach (is_array($extras) ? $extras : [] as $extra) {
            $id = is_array($extra) ? $this->opaque($extra['id'] ?? null) : null;

            if ($id !== null) {
                $out[] = ['id' => $id, 'quantity' => (string) $this->opaque($extra['quantity'] ?? null)];
            }
        }

        return $out;
    }

    /** @param array<string, mixed> $context */
    private function publish(Connection $connection, string $kind, string $environment, string $receipt, CanonicalFactResult $result, Money $money, string $occurred, array $context): void
    {
        $common = [
            'source' => self::PROVIDER,
            'entityId' => $receipt,
            'occurredAt' => $occurred,
            'money' => $money,
            'ledgerKind' => self::LEDGER_KIND,
            'provider' => self::PROVIDER,
            'providerRef' => $receipt,
            'environment' => $environment,
            'allocations' => [], // a payment on Buy Me a Coffee pays no shop order
            // A refund's `fees` are fees of the refund itself; its `application_fee` is the capture's, already reported there.
            'fees' => $kind === self::CAPTURED && isset($context['fee_amount_minor'])
                ? [new PaymentFee(new Money($context['fee_amount_minor'], $money->currency), PaymentFee::PLATFORM)] : [],
            'factId' => $result->factId,
            'extras' => array_filter([
                'family' => $context['family'],
                'supporter_id' => $context['supporter_id'] ?? null,
                'items' => $context['extras'] ?? null,
            ], static fn ($v) => $v !== null),
            'connectionId' => $connection->id(),
            'eventId' => $result->eventId,
            'recordedAt' => max($occurred, Timestamp::format((new \DateTimeImmutable())->setTimestamp($this->now()))),
        ];

        $this->publisher->publish($kind === self::REFUNDED
            ? PaymentEvents::refunded(...$common, refundOf: new PaymentReference($context['refund_of_fact_id'] ?? null, $context['refund_of_receipt']))
            : PaymentEvents::captured(...$common));
    }
}
