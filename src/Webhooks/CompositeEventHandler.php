<?php

namespace Elcreator\aFinaBuymeacoffee\Webhooks;

use Elcreator\aFina\Connections\Connection;

/** Runs the handlers in order; each one ignores the event types it does not own. */
final class CompositeEventHandler implements BuymeacoffeeEventHandler
{
    /** @param list<BuymeacoffeeEventHandler> $handlers */
    public function __construct(private array $handlers)
    {
    }

    public function handle(Connection $connection, BuymeacoffeeEvent $event, string $environment): void
    {
        foreach ($this->handlers as $handler) {
            $handler->handle($connection, $event, $environment);
        }
    }
}
