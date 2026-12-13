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
use Psr\Log\LoggerInterface;

/**
 * Registers the Buy Me a Coffee connector with the aFina kernel. The package
 * depends on the kernel only.
 */
class aFinaBuymeacoffeeServiceProvider extends ServiceProvider
{
    /**
     * Manager icon: a Tabler name for 3.6 (check the installed blade-tabler-icons has it: `svg()` throws on one it
     * lacks) and Font Awesome 5 for 3.5. No menu entry uses it yet.
     */
    public const MODULE_ICON = 'tabler-cup';
    public const MODULE_ICON_FALLBACK = 'fa fa-mug-hot';

    /** Translation namespace, and the config key under `cms.settings`. */
    public const NAME = 'aFinaBuymeacoffee';
    public const VERSION = '0.1.0';

    public function register(): void
    {
        $this->mergeConfigFrom(dirname(__DIR__) . '/config/aFinaBuymeacoffee.php', 'cms.settings.' . self::NAME);

        // The package holds no data-subject listeners, so a disabled package registers nothing else.
        if (!self::enabled()) {
            return;
        }

        $this->app->singletonIf(KernelSupport::class, static fn () => new KernelSupport());

        $this->app->singleton(BuymeacoffeeConnector::class, fn ($app) => new BuymeacoffeeConnector(
            $app->make(ConnectionRepository::class),
            static fn (): string => (string) evo()->getConfig('site_url', ''),
            new SubscriptionHealth((int) config('cms.settings.' . self::NAME . '.silent_days', SubscriptionHealth::DEFAULT_SILENT_DAYS)),
            $app->make(KernelSupport::class),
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

        $webhooks = function (WebhookRegistry $registry): void {
            $missing = $this->app->make(KernelSupport::class)->missing();

            // Without a registered verifier the kernel answers 404, which Buy Me a Coffee retries.
            if ($missing !== []) {
                try {
                    $logger = $this->app->bound(LoggerInterface::class) ? $this->app->make(LoggerInterface::class) : null;
                    $logger?->error('aFinaBuymeacoffee: Buy Me a Coffee webhooks are refused because the installed aFina is too old (missing '
                        . implode(', ', $missing) . '). Update to ' . KernelSupport::MINIMUM . '.');
                } catch (\Throwable) {
                    // A broken logger must not break the kernel's webhook registry for other providers.
                }

                return;
            }

            $registry->register(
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
        };

        if ($this->app->resolved(WebhookRegistry::class)) {
            $webhooks($this->app->make(WebhookRegistry::class));
        } else {
            $this->app->afterResolving(WebhookRegistry::class, $webhooks);
        }
    }

    public static function enabled(): bool
    {
        return (bool) config('cms.settings.' . self::NAME . '.enabled', true);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(dirname(__DIR__) . '/database/migrations');
        $this->loadTranslationsFrom(dirname(__DIR__) . '/lang', self::NAME);

        if (!self::enabled()) {
            return;
        }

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
