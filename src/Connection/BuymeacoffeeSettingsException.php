<?php

namespace Elcreator\aFinaBuymeacoffee\Connection;

/** Carries a translation key and never a submitted value. */
final class BuymeacoffeeSettingsException extends \InvalidArgumentException
{
    public function __construct(public readonly string $messageKey)
    {
        parent::__construct($messageKey);
    }
}
