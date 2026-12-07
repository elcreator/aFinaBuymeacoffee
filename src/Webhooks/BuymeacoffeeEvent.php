<?php

namespace Elcreator\aFinaBuymeacoffee\Webhooks;

use Elcreator\aFinaBuymeacoffee\Payments\RawNumbers;
use Elcreator\aFinaBuymeacoffee\Subscriptions\SubscriptionStateHandler;

/**
 * A tolerantly parsed webhook envelope. Parsing never throws: a signed body that does not fit is
 * still an authentic delivery, and is quarantined later instead of being answered with an error.
 */
final readonly class BuymeacoffeeEvent
{
    /** Longest object id the subscription state table and the receipt key can hold. */
    public const MAX_OBJECT_ID = 64;

    public const TYPES = [
        'donation.created', 'donation.refunded',
        'extra_purchase.created', 'extra_purchase.updated', 'extra_purchase.refunded',
        'commission_order.created', 'commission_order.refunded',
        'wishlist_payment.created', 'wishlist_payment.refunded',
        'membership.started', 'membership.updated', 'membership.cancelled', 'membership.paused',
        'recurring_donation.started', 'recurring_donation.updated', 'recurring_donation.cancelled',
    ];

    /**
     * @param array<string, mixed> $data
     * @param string|null $dedupKey natural key; null when the payload has no usable object id
     * @param string|null $problem why the envelope cannot be processed, null when it can
     * @param array<string, string> $numbers number literals of selected `data` members, exactly as written in the body
     */
    private function __construct(
        public string $type,
        public ?bool $liveMode,
        public ?int $deliveryId,
        public ?int $attempt,
        public ?int $created,
        public array $data,
        public ?string $dedupKey,
        public ?string $problem,
        public array $numbers = [],
    ) {
    }

    private static function isStateChange(string $type): bool
    {
        return str_ends_with($type, '.updated') || str_starts_with($type, 'membership.') || str_starts_with($type, 'recurring_donation.');
    }

    public static function parse(string $rawBody): self
    {
        $json = json_decode($rawBody, true);

        if (!is_array($json) || array_is_list($json)) {
            return new self('', null, null, null, null, [], null, 'malformed_body');
        }

        $type = is_string($json['type'] ?? null) ? $json['type'] : '';
        $data = is_array($json['data'] ?? null) ? $json['data'] : [];
        $live = is_bool($json['live_mode'] ?? null) ? $json['live_mode'] : null;
        $int = static fn (mixed $v): ?int => is_int($v) ? $v : (is_string($v) && ctype_digit($v) ? (int) $v : null);
        $id = $data['id'] ?? null;
        $id = is_int($id) || (is_string($id) && $id !== '') ? (string) $id : null;
        $status = is_string($data['status'] ?? null) ? $data['status'] : '';

        $problem = match (true) {
            !in_array($type, self::TYPES, true) => 'unknown_type',
            $live === null => 'missing_live_mode',
            $id === null => 'missing_object_id',
            strlen($id) > self::MAX_OBJECT_ID => 'object_id_too_long',
            default => null,
        };

        $created = $int($json['created'] ?? null);
        $key = null;

        // event_id and attempt are per delivery attempt, so only the object itself identifies a retry.
        // State changes repeat on one object, so they also carry `created`, which a retry keeps, and a
        // subscription change a hash of its parsed state, so two changes within one second stay apart.
        // An over-long id gets no natural key: the receipt falls back to the body hash.
        if ($id !== null && $type !== '' && strlen($id) <= self::MAX_OBJECT_ID) {
            $key = $type . '|' . $id . '|' . $status . (self::isStateChange($type) ? '|' . $created : '');

            if (SubscriptionStateHandler::isSubscriptionType($type)) {
                $key .= '|' . substr(hash('sha256', (string) json_encode(SubscriptionStateHandler::state($type, $data), JSON_INVALID_UTF8_SUBSTITUTE)), 0, 12);
            }
        }

        return new self($type, $live, $int($json['event_id'] ?? null), $int($json['attempt'] ?? null), $created, $data, $key, $problem,
            RawNumbers::dataLiterals($rawBody, ['amount', 'application_fee']));
    }
}
