<?php

namespace Elcreator\aFinaBuymeacoffee\Webhooks;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Webhooks\ConnectorWebhookVerifierInterface;
use Elcreator\aFina\Webhooks\VerifiedWebhook;
use Elcreator\aFina\Webhooks\WebhookRejectedException;
use Elcreator\aFina\Webhooks\WebhookRequest;

/**
 * HMAC-SHA256 over the raw body. The signature carries no timestamp, so there is no replay window:
 * a replayed delivery is dropped by the natural-key dedup instead.
 */
final class BuymeacoffeeWebhookVerifier implements ConnectorWebhookVerifierInterface
{
    public const SIGNATURE_HEADER = 'x-signature-sha256';

    public function __construct(private ConnectionRepository $connections)
    {
    }

    public function verify(WebhookRequest $request, Connection $connection): VerifiedWebhook
    {
        $signature = $request->header(self::SIGNATURE_HEADER);
        $secret = (string) ($this->connections->credentials($connection->id())['signing_secret'] ?? '');

        if ($signature === null || $signature === '' || $secret === ''
            || !hash_equals(hash_hmac('sha256', $request->rawBody, $secret), strtolower(trim($signature)))) {
            throw new WebhookRejectedException('Signature does not match.');
        }

        $event = BuymeacoffeeEvent::parse($request->rawBody);

        // live_mode=false is the dashboard's test button: it is bound to the test environment, and the
        // kernel then refuses it on a live connection (and a live event on a test one), so a test
        // event can never create live data. An envelope without the flag stays on the connection's
        // environment and is quarantined by the processor.
        $environment = match ($event->liveMode) {
            true => 'live',
            false => 'test',
            null => $connection->environment(),
        };

        return new VerifiedWebhook($environment, $event->type, $event->dedupKey, null, $event->dedupKey !== null);
    }
}
