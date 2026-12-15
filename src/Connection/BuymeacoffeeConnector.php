<?php

namespace Elcreator\aFinaBuymeacoffee\Connection;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionInterface;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Connectors\ConnectorInterface;
use Elcreator\aFina\Connectors\ConnectorManifest;
use Elcreator\aFinaBuymeacoffee\aFinaBuymeacoffeeServiceProvider;
use Elcreator\aFinaBuymeacoffee\KernelSupport;
use Elcreator\aFinaBuymeacoffee\Subscriptions\SubscriptionHealth;

/**
 * Buy Me a Coffee: notifications only. The payment happens on their side; the site
 * receives webhooks, so the manifest declares no operations.
 */
final class BuymeacoffeeConnector implements ConnectorInterface
{
    public const ID = 'buymeacoffee';
    /** The owner's short name for the connection. */
    public const ACCOUNT_PATTERN = '[A-Za-z0-9][A-Za-z0-9_.\-]{0,63}';

    /** @param \Closure(): string $siteUrl public base URL of the site */
    public function __construct(private ConnectionRepository $connections, private \Closure $siteUrl, private ?SubscriptionHealth $subscriptions = null, private ?KernelSupport $kernel = null)
    {
    }

    public static function manifest(): ConnectorManifest
    {
        $field = static fn (string $key, string $type, bool $required = false, array $more = []): array => $more + [
            'key' => $key, 'type' => $type, 'label' => 'aFinaBuymeacoffee::global.field_' . $key, 'required' => $required,
        ];

        return new ConnectorManifest(
            // aFina before 0.1.72 takes no account form.
            ...(property_exists(ConnectorManifest::class, 'accountPattern')
                ? ['accountPattern' => self::ACCOUNT_PATTERN, 'accountHelp' => 'aFinaBuymeacoffee::global.field_account_help'] : []),
            id: self::ID,
            labelKey: 'aFinaBuymeacoffee::global.connector_buymeacoffee',
            package: 'elcreator/afinabuymeacoffee',
            version: aFinaBuymeacoffeeServiceProvider::VERSION,
            type: 'notifications',
            domains: ['support', 'membership'],
            publicSettings: [$field('label', 'string')],
            secretSettings: [$field('signing_secret', 'string', true, ['pattern' => '\S{1,256}', 'help' => 'aFinaBuymeacoffee::global.field_signing_secret_help', 'after_create' => true])],
            operations: [],
            environments: ConnectionSettings::ENVIRONMENTS,
            connectorClass: self::class,
        );
    }

    /** The address to paste into the Buy Me a Coffee dashboard (Integrations, Webhooks). */
    public function webhookUrl(ConnectionInterface $connection): string
    {
        if (!$connection instanceof Connection) {
            $connection = $this->connections->get($connection->id());
        }

        return rtrim(($this->siteUrl)(), '/') . '/afina/webhooks/' . $connection->publicId();
    }

    public function capabilities(ConnectionInterface $connection): array
    {
        return ['notifications'];
    }

    /**
     * Local checks only: nothing can be probed on the Buy Me a Coffee side.
     *
     * @return array<string, mixed>
     */
    public function health(ConnectionInterface $connection): array
    {
        $connection = $this->connections->get($connection->id());
        $checks = [
            ['name' => 'aFinaBuymeacoffee::global.health_secret', 'ok' => $connection->hasCredentials(),
                'message' => $connection->hasCredentials() ? null : 'aFinaBuymeacoffee::global.health_secret_missing'],
            ['name' => 'aFinaBuymeacoffee::global.health_status', 'ok' => $connection->status() === 'active', 'message' => null],
        ];

        if ($this->kernel !== null && $this->kernel->missing() !== []) {
            $checks[] = ['name' => 'aFinaBuymeacoffee::global.health_kernel', 'ok' => false, 'message' => 'aFinaBuymeacoffee::global.health_kernel_too_old'];
        }

        if ($connection->environment() === 'test') {
            $checks[] = ['name' => 'aFinaBuymeacoffee::global.health_test_mode', 'ok' => true, 'message' => null];
        }

        // A warning is advice, not a failure: it does not turn the connection unhealthy.
        $ok = !in_array(false, array_column($checks, 'ok'), true);

        if ($this->subscriptions?->silent($connection)) {
            $checks[] = ['name' => 'aFinaBuymeacoffee::global.health_silent', 'ok' => false, 'level' => 'warning',
                'message' => 'aFinaBuymeacoffee::global.health_silent_message'];
        }

        return [
            'ok' => $ok,
            'message' => 'aFinaBuymeacoffee::global.health_ok',
            'webhook_url' => $this->webhookUrl($connection),
            'checks' => $checks,
        ];
    }
}
