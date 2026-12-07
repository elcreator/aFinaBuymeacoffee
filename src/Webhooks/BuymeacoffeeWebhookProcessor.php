<?php

namespace Elcreator\aFinaBuymeacoffee\Webhooks;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Webhooks\ConnectorWebhookProcessorInterface;
use Elcreator\aFina\Webhooks\UnprocessableWebhookException;
use Elcreator\aFina\Webhooks\VerifiedWebhook;

/**
 * Validates an authentic delivery and hands it to the event handler. An envelope that cannot be
 * used is quarantined (answered 2xx), because ten failed deliveries in a row disable the webhook.
 */
final class BuymeacoffeeWebhookProcessor implements ConnectorWebhookProcessorInterface
{
    public function __construct(private ?BuymeacoffeeEventHandler $handler = null)
    {
    }

    public function process(Connection $connection, VerifiedWebhook $webhook, string $rawBody): void
    {
        $event = BuymeacoffeeEvent::parse($rawBody);

        if ($event->problem !== null) {
            throw new UnprocessableWebhookException($event->problem);
        }

        $this->handler?->handle($connection, $event, $webhook->environment);
    }
}
