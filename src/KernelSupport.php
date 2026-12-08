<?php

namespace Elcreator\aFinaBuymeacoffee;

use Elcreator\aFina\Events\Payments\PaymentEvents;
use Elcreator\aFina\Events\Payments\PaymentFee;
use Elcreator\aFina\Events\Payments\PaymentReference;
use Elcreator\aFina\Facts\FactQueries;

/**
 * Whether the installed aFina has the API the webhook handlers need: the payment event contract and
 * the fact queries. `elcreator/afina` cannot be pinned to a version yet, so an older kernel is
 * detected here instead of failing when the handlers are built.
 */
final class KernelSupport
{
    public const MINIMUM = 'aFina with the payment event contract (Events\Payments\PaymentEvents) and the fact queries (Facts\FactQueries)';

    public const CLASSES = [PaymentEvents::class, PaymentFee::class, PaymentReference::class, FactQueries::class];

    /** @param \Closure(string): bool|null $exists class check, injectable for tests */
    public function __construct(private ?\Closure $exists = null)
    {
    }

    /** @return list<class-string> the kernel classes that are missing; empty when the kernel is recent enough */
    public function missing(): array
    {
        $exists = $this->exists ?? static fn (string $class): bool => class_exists($class);

        return array_values(array_filter(self::CLASSES, static fn (string $class) => !$exists($class)));
    }
}
