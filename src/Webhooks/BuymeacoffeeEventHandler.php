<?php

namespace Elcreator\aFinaBuymeacoffee\Webhooks;

use Elcreator\aFina\Connections\Connection;

/** Seam between validated intake and fact building (the next card). Must be idempotent. */
interface BuymeacoffeeEventHandler
{
    public function handle(Connection $connection, BuymeacoffeeEvent $event, string $environment): void;
}
