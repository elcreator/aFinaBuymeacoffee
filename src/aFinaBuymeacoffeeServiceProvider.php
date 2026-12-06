<?php

namespace Elcreator\aFinaBuymeacoffee;

use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Connectors\ConnectorRegistry;
use Elcreator\aFinaBuymeacoffee\Connection\BuymeacoffeeConnector;
use EvolutionCMS\ServiceProvider;

/**
 * Registers the Buy Me a Coffee connector with the aFina kernel. The package
 * depends on the kernel only.
 */
class aFinaBuymeacoffeeServiceProvider extends ServiceProvider
{
    /** Translation namespace, and the config key under `cms.settings`. */
    public const NAME = 'aFinaBuymeacoffee';
    public const VERSION = '0.1.0';

    public function register(): void
    {
        $this->mergeConfigFrom(dirname(__DIR__) . '/config/aFinaBuymeacoffee.php', 'cms.settings.' . self::NAME);

        $this->app->singleton(BuymeacoffeeConnector::class, fn ($app) => new BuymeacoffeeConnector(
            $app->make(ConnectionRepository::class),
            static fn (): string => (string) evo()->getConfig('site_url', ''),
        ));

        // The manifest is trusted code, registered once whenever the kernel registry appears.
        $register = static function (ConnectorRegistry $registry): void {
            if (!$registry->has(BuymeacoffeeConnector::ID)) {
                $registry->register(BuymeacoffeeConnector::manifest());
            }
        };

        if ($this->app->resolved(ConnectorRegistry::class)) {
            $register($this->app->make(ConnectorRegistry::class));
        } else {
            $this->app->afterResolving(ConnectorRegistry::class, $register);
        }
    }

    public function boot(): void
    {
        $this->loadTranslationsFrom(dirname(__DIR__) . '/lang', self::NAME);
    }
}
