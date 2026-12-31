<?php

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionManager;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Connections\ConnectionSources;
use Elcreator\aFina\Connections\ConnectorConnectionSource;
use Elcreator\aFina\Connectors\ConnectorRegistry;
use Elcreator\aFina\Webhooks\ConnectorWebhookIntake;
use Elcreator\aFina\Webhooks\SynchronousWebhookHandoff;
use Elcreator\aFina\Webhooks\WebhookReceipts;
use Elcreator\aFina\Webhooks\WebhookRegistry;
use Elcreator\aFina\Webhooks\WebhookRequest;
use Elcreator\aFinaBuymeacoffee\Connection\BuymeacoffeeConnector;
use Elcreator\aFinaBuymeacoffee\Webhooks\BuymeacoffeeEvent;
use Elcreator\aFinaBuymeacoffee\Webhooks\BuymeacoffeeEventHandler;
use Elcreator\aFinaBuymeacoffee\Webhooks\BuymeacoffeeWebhookProcessor;
use Elcreator\aFinaBuymeacoffee\Webhooks\BuymeacoffeeWebhookVerifier;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Translation\FileLoader;
use Illuminate\Translation\Translator;

/** The connection check through the real kernel. The other suites store connections as active and never pass here. */
beforeEach(function () {
    $app = bmcBoot();
    $app->instance('translator', $translator = new Translator(new FileLoader(new Filesystem(), bmcPath('lang')), 'en'));
    $translator->addNamespace('aFinaBuymeacoffee', bmcPath('lang'));
    $this->repo = bmcRepository();
    $app->instance(ConnectionRepository::class, $this->repo);
    $app->instance(BuymeacoffeeConnector::class, new BuymeacoffeeConnector($this->repo, static fn () => 'https://site.example.test'));
    $registry = new ConnectorRegistry();
    $registry->register(BuymeacoffeeConnector::manifest());
    $app->instance(ConnectorRegistry::class, $registry);
    $app->singleton(ConnectionSources::class, static function () use ($registry) {
        $sources = new ConnectionSources();
        $sources->add(new ConnectorConnectionSource($registry));

        return $sources;
    });
    $this->manager = $app->make(ConnectionManager::class);
    $this->create = fn () => $this->manager->create('buymeacoffee', '', 'live', 'main', [], []);
    $this->deliver = function (Connection $connection): int {
        $handler = new class () implements BuymeacoffeeEventHandler {
            public function handle(Connection $connection, BuymeacoffeeEvent $event, string $environment): void
            {
            }
        };
        $webhooks = new WebhookRegistry();
        $webhooks->register('buymeacoffee', new BuymeacoffeeWebhookVerifier($this->repo), new BuymeacoffeeWebhookProcessor($handler));
        $receipts = new WebhookReceipts();
        $body = (string) file_get_contents(bmcPath('tests/Fixtures/donation-created.json'));

        return (new ConnectorWebhookIntake($this->repo, $webhooks, $receipts, new SynchronousWebhookHandoff($webhooks, $receipts)))
            ->handle($connection->publicId(), new WebhookRequest($body, ['x-signature-sha256' => hash_hmac('sha256', $body, BMC_TEST_SECRET)]))->status;
    };
});

it('activates a connection made as in the quick start, which then takes webhooks', function () {
    $created = ($this->create)();

    expect($created->connection->status())->toBe('pending_auth')
        ->and($created->check->message)->toContain('The signing secret is not set.')
        ->and(($this->deliver)($created->connection))->toBe(404);

    $saved = $this->manager->setCredentials($created->connection->id(), ['signing_secret' => BMC_TEST_SECRET]);

    expect($saved->connection->status())->toBe('active')
        ->and($saved->check->message)->toBe('The connection is ready to receive notifications.')
        ->and(($this->deliver)($saved->connection))->toBe(200)
        ->and($this->manager->test($saved->connection->id())->connection->status())->toBe('active');
});

it('cures a connection an earlier version left in error', function () {
    $stuck = bmcConnection($this->repo, 'live', true, 'error');

    expect($this->manager->test($stuck->id())->connection->status())->toBe('active');
});

it('leaves a disabled or paused connection as it is', function (string $status) {
    $connection = bmcConnection($this->repo, 'live', true, $status);

    expect($this->manager->test($connection->id())->connection->status())->toBe($status);
})->with(['disabled', 'paused']);

it('says what is wrong and not that all is well when a check fails', function () {
    $old = new BuymeacoffeeConnector($this->repo, static fn () => 'https://site.example.test', null, new \Elcreator\aFinaBuymeacoffee\KernelSupport(static fn (string $class) => false));

    expect($old->health(bmcConnection($this->repo))['message'])->toStartWith('aFina is too old for this package')
        ->and($old->health(bmcConnection($this->repo, 'test', false))['message'])->toStartWith('The signing secret is not set.');
});
