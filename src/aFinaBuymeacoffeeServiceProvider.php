<?php

namespace Elcreator\aFinaBuymeacoffee;

use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Connectors\ConnectorRegistry;
use Elcreator\aFina\Events\EventPublisher;
use Elcreator\aFina\Facts\CanonicalFactRegistry;
use Elcreator\aFina\Facts\FactQueries;
use Elcreator\aFina\Webhooks\WebhookRegistry;
use Elcreator\aFinaBuymeacoffee\Connection\BuymeacoffeeConnector;
use Elcreator\aFinaBuymeacoffee\Payments\PaymentFactHandler;
use Elcreator\aFinaBuymeacoffee\Subscriptions\SubscriptionHealth;
use Elcreator\aFinaBuymeacoffee\Subscriptions\SubscriptionStateHandler;
use Elcreator\aFinaBuymeacoffee\Webhooks\BuymeacoffeeWebhookProcessor;
use Elcreator\aFinaBuymeacoffee\Webhooks\CompositeEventHandler;
use Elcreator\aFinaBuymeacoffee\Webhooks\BuymeacoffeeWebhookVerifier;
use Elcreator\aFinaBuymeacoffee\Widget\ButtonRenderer;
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
            new SubscriptionHealth((int) config('cms.settings.' . self::NAME . '.silent_days', SubscriptionHealth::DEFAULT_SILENT_DAYS)),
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

        $webhooks = fn (WebhookRegistry $registry) => $registry->register(
            BuymeacoffeeConnector::ID,
            new BuymeacoffeeWebhookVerifier($this->app->make(ConnectionRepository::class)),
            new BuymeacoffeeWebhookProcessor(new CompositeEventHandler([
                new SubscriptionStateHandler($this->app->make(EventPublisher::class)),
                new PaymentFactHandler(
                    $this->app->make(CanonicalFactRegistry::class),
                    $this->app->make(EventPublisher::class),
                    $this->app->make(FactQueries::class),
                ),
            ])),
        );

        if ($this->app->resolved(WebhookRegistry::class)) {
            $webhooks($this->app->make(WebhookRegistry::class));
        } else {
            $this->app->afterResolving(WebhookRegistry::class, $webhooks);
        }
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(dirname(__DIR__) . '/database/migrations');
        $this->loadTranslationsFrom(dirname(__DIR__) . '/lang', self::NAME);
        $this->registerSnippets();
    }

    /**
     * `[[bmcButton]]` or `[[bmcButton? &slug=`name` &text=`Support me` &color=`#FFDD00`]]`.
     * Needs no aFina connection: it is a link until the visitor clicks it.
     */
    protected function registerSnippets(): void
    {
        evo()->addSnippet('bmcButton', static function ($params = []): string {
            $params = is_array($params) ? $params : [];
            $defaults = (array) config('cms.settings.' . self::NAME . '.button', []);

            foreach (['slug', 'text', 'color'] as $key) {
                if (!isset($params[$key]) || $params[$key] === '') {
                    $params[$key] = $defaults[$key] ?? '';
                }
            }

            return ButtonRenderer::render($params, (string) __(self::NAME . '::global.button_text'));
        }, '');
    }
}
