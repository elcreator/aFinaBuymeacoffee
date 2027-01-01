<?php

use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connectors\ConnectorRegistry;
use Elcreator\aFina\Security\SecretMask;
use Elcreator\aFinaBuymeacoffee\aFinaBuymeacoffeeServiceProvider;
use Elcreator\aFinaBuymeacoffee\Connection\BuymeacoffeeConnector;
use Elcreator\aFinaBuymeacoffee\Connection\BuymeacoffeeSettingsException;
use Elcreator\aFinaBuymeacoffee\Connection\ConnectionSettings;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Translation\FileLoader;
use Illuminate\Translation\Translator;

beforeEach(function () {
    $this->app = bmcBoot();
});

function bmcSources(): string
{
    $text = '';

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(bmcPath('src'), FilesystemIterator::SKIP_DOTS)) as $file) {
        $text .= file_get_contents($file->getPathname());
    }

    return $text;
}

it('boots on the kernel alone, without sCommerce, Finance, aDolibarr or aSync', function () {
    // aFina ships an optional Finance layer; this package must never load it.
    $optional = static fn () => array_values(array_filter(get_declared_classes(), static fn (string $c) =>
        str_starts_with($c, 'Elcreator\\aFina\\Finance\\') || str_starts_with($c, 'Seiger\\sCommerce\\')));
    $before = $optional();

    $provider = new aFinaBuymeacoffeeServiceProvider($this->app);
    $provider->register();
    $translator = new Translator(new FileLoader(new Filesystem(), bmcPath('lang')), 'en');
    $this->app->instance('translator', $translator);
    $provider->boot();
    $this->app->singleton(ConnectorRegistry::class);

    expect($this->app->make(ConnectorRegistry::class)->has('buymeacoffee'))->toBeTrue()
        ->and(array_values(array_diff($optional(), $before)))->toBe([]);

    $composer = json_decode((string) file_get_contents(bmcPath('composer.json')), true);
    $deps = [...array_keys($composer['require']), ...array_keys($composer['require-dev']), ...array_keys($composer['suggest'] ?? [])];

    expect($deps)->not->toContain('seiger/scommerce', 'elcreator/adolibarr', 'elcreator/async')
        ->and($composer['license'])->toBe('GPL-3.0-or-later')
        ->and($composer['require']['elcreator/afina'])->toBe('^0.1.68 || dev-main')
        ->and(file_get_contents(bmcPath('README.md')))->toContain('aFina 0.1.68 or newer');

    $sources = bmcSources();

    foreach (['sCommerce', 'aFina\\Finance', 'aDolibarr', 'aSync', 'Elcreator\\aZoho'] as $forbidden) {
        expect($sources)->not->toContain($forbidden);
    }
});

it('registers when the registry was resolved before the provider', function () {
    $registry = new ConnectorRegistry();
    $this->app->instance(ConnectorRegistry::class, $registry);

    (new aFinaBuymeacoffeeServiceProvider($this->app))->register();
    $this->app->make(ConnectorRegistry::class);

    expect($registry->has('buymeacoffee'))->toBeTrue();
});

it('declares notifications only and no money operations', function () {
    $manifest = BuymeacoffeeConnector::manifest();

    expect($manifest->operations)->toBe([])
        ->and($manifest->type)->toBe('notifications')
        ->and($manifest->package)->toBe('elcreator/afinabuymeacoffee')
        ->and($manifest->secretKeys())->toBe(['signing_secret'])
        ->and($manifest->environments)->toBe(['live', 'test'])
        ->and($manifest->connectorClass)->toBe(BuymeacoffeeConnector::class);

    foreach (['capture', 'refund', 'cancel', 'charge', 'payout'] as $name) {
        expect($manifest->operations)->not->toHaveKey($name);
    }

    $connector = new BuymeacoffeeConnector(bmcRepository(), fn () => 'https://site.example.test');

    expect($connector->capabilities(bmcConnection(bmcRepository())))->toBe(['notifications']);
});

it('merges its config under cms.settings.aFinaBuymeacoffee', function () {
    (new aFinaBuymeacoffeeServiceProvider($this->app))->register();

    expect($this->app['config']->get('cms.settings.aFinaBuymeacoffee.enabled'))->toBeTrue();
});

it('builds the webhook URL from the public id and not the internal id', function () {
    $repo = bmcRepository();
    $connection = bmcConnection($repo);
    $connector = new BuymeacoffeeConnector($repo, fn () => 'https://site.example.test/');

    $url = $connector->webhookUrl($connection);

    expect($url)->toBe('https://site.example.test/afina/webhooks/' . $connection->publicId())
        ->and($url)->not->toContain($connection->id())
        ->and($url)->toMatch('~^https://site\.example\.test/afina/webhooks/[0-9a-f-]{36}$~');
});

it('keeps live and test connections apart with separate webhook URLs', function () {
    $repo = bmcRepository();
    $connector = new BuymeacoffeeConnector($repo, fn () => 'https://site.example.test');

    expect($connector->webhookUrl(bmcConnection($repo, 'live')))->not->toBe($connector->webhookUrl(bmcConnection($repo, 'test')));
});

it('reports local health without exposing the secret', function () {
    $repo = bmcRepository();
    $connector = new BuymeacoffeeConnector($repo, fn () => 'https://site.example.test');

    $ready = $connector->health(bmcConnection($repo, 'test'));
    $missing = $connector->health(bmcConnection($repo, 'live', false));

    expect($ready['ok'])->toBeTrue()
        ->and($ready['webhook_url'])->toContain('/afina/webhooks/')
        ->and(json_encode($ready))->not->toContain(BMC_TEST_SECRET)
        ->and($missing['ok'])->toBeFalse()
        ->and(json_encode($missing))->not->toContain(BMC_TEST_SECRET);
});

it('does not show the signing secret in toArray, masked output, logs or exceptions', function () {
    $repo = bmcRepository();
    $connection = bmcConnection($repo);
    $connector = new BuymeacoffeeConnector($repo, fn () => 'https://site.example.test');

    $outputs = [
        json_encode($connection->toArray()),
        json_encode($repo->get($connection->id())->toArray()),
        json_encode(SecretMask::fields(['label' => 'x', 'signing_secret' => BMC_TEST_SECRET], ['signing_secret'])),
        json_encode(SecretMask::tree(['signing_secret' => BMC_TEST_SECRET, 'headers' => ['x-signing-secret' => BMC_TEST_SECRET]])),
        SecretMask::scrub('rejected with ' . BMC_TEST_SECRET, [BMC_TEST_SECRET]),
        json_encode($connector->health($connection)),
        serialize($connection),
    ];

    foreach ($outputs as $output) {
        expect($output)->not->toContain(BMC_TEST_SECRET);
    }

    $row = $this->app['db']->table('afina_connections')->first();
    expect(json_encode($row))->not->toContain(BMC_TEST_SECRET)
        ->and($repo->credentials($connection->id()))->toBe(['signing_secret' => BMC_TEST_SECRET]);

    try {
        $repo->replaceCredentials($connection->id(), 99, ['signing_secret' => BMC_TEST_SECRET . 'x']);
    } catch (ConnectionException $e) {
        expect($e->getMessage())->not->toContain(BMC_TEST_SECRET);
    }

    try {
        ConnectionSettings::assertSigningSecret(BMC_TEST_SECRET . ' with space');
    } catch (BuymeacoffeeSettingsException $e) {
        expect($e->getMessage())->not->toContain(BMC_TEST_SECRET)
            ->and($e->getTraceAsString())->not->toContain(BMC_TEST_SECRET);
    }
});

it('validates settings without echoing submitted values', function () {
    expect(ConnectionSettings::fromArray(['label' => '  My page '])->label)->toBe('My page')
        ->and(ConnectionSettings::assertSigningSecret(BMC_TEST_SECRET))->toBe(BMC_TEST_SECRET);

    ConnectionSettings::assertEnvironment('live');
    ConnectionSettings::assertEnvironment('test');

    expect(fn () => ConnectionSettings::assertEnvironment('sandbox'))->toThrow(BuymeacoffeeSettingsException::class)
        ->and(fn () => ConnectionSettings::fromArray(['label' => str_repeat('a', 101)]))->toThrow(BuymeacoffeeSettingsException::class)
        ->and(fn () => ConnectionSettings::assertSigningSecret(''))->toThrow(BuymeacoffeeSettingsException::class)
        ->and(fn () => ConnectionSettings::assertSigningSecret(str_repeat('a', 257)))->toThrow(BuymeacoffeeSettingsException::class)
        ->and(fn () => ConnectionSettings::assertSigningSecret("ab\ncd"))->toThrow(BuymeacoffeeSettingsException::class);
});

it('exposes English messages, every used key exists and no commerce wording appears', function () {
    $translator = new Translator(new FileLoader(new Filesystem(), bmcPath('lang')), 'en');
    $this->app->instance('translator', $translator);
    (new aFinaBuymeacoffeeServiceProvider($this->app))->boot();

    expect($translator->get('aFinaBuymeacoffee::global.module_name'))->toBe('aFinaBuymeacoffee');

    $messages = require bmcPath('lang/en/global.php');
    preg_match_all('/aFinaBuymeacoffee::global\.([a-z0-9_]+)/', bmcSources(), $m);
    $manifest = BuymeacoffeeConnector::manifest();
    $used = array_filter($m[1], static fn ($key) => !str_ends_with($key, '_'));
    $dynamic = array_map(static fn ($f) => 'field_' . $f['key'], [...$manifest->publicSettings, ...$manifest->secretSettings]);

    expect(array_diff(array_unique([...$used, ...$dynamic]), array_keys($messages)))->toBe([]);

    foreach ($messages as $key => $text) {
        expect($text . ' ' . $key)->not->toMatch('/\b(sale|sales|sell|selling|order|orders|invoice|invoices)\b/i');
    }
});

it('reports an aFina too old for the package as an unhealthy connection', function () {
    $repo = bmcRepository();
    $old = new \Elcreator\aFinaBuymeacoffee\KernelSupport(static fn (string $class) => false);
    $connector = new BuymeacoffeeConnector($repo, fn () => 'https://site.example.test', null, $old);
    $connection = bmcConnection($repo);
    $health = $connector->health($connection);
    $check = array_values(array_filter($health['checks'], static fn (array $c) => $c['name'] === 'aFinaBuymeacoffee::global.health_kernel'));

    expect($health['ok'])->toBeFalse()
        ->and($check)->toHaveCount(1)
        ->and($check[0]['ok'])->toBeFalse()
        ->and($check[0]['message'])->toBe('aFinaBuymeacoffee::global.health_kernel_too_old')
        ->and((new BuymeacoffeeConnector($repo, fn () => 'https://site.example.test'))->health($connection)['ok'])->toBeTrue()
        ->and((new \Elcreator\aFinaBuymeacoffee\KernelSupport())->missing())->toBe([]);
});

it('registers nothing in the kernel or the CMS when disabled', function () {
    $registry = new ConnectorRegistry();
    $webhooks = new \Elcreator\aFina\Webhooks\WebhookRegistry();
    $this->app->instance(ConnectorRegistry::class, $registry);
    $this->app->instance(\Elcreator\aFina\Webhooks\WebhookRegistry::class, $webhooks);
    $this->app['config']->set('cms.settings.aFinaBuymeacoffee.enabled', false);
    BmcTestCore::$snippets = [];

    $provider = new aFinaBuymeacoffeeServiceProvider($this->app);
    $provider->register();
    $this->app->instance('translator', new Translator(new FileLoader(new Filesystem(), bmcPath('lang')), 'en'));
    $provider->boot();
    $this->app->make(ConnectorRegistry::class);

    expect($registry->has('buymeacoffee'))->toBeFalse()
        ->and($webhooks->verifier('buymeacoffee'))->toBeNull()
        ->and(BmcTestCore::$snippets)->toBe([]);
});

it('registers connector and snippet when enabled', function () {
    $registry = new ConnectorRegistry();
    $this->app->instance(ConnectorRegistry::class, $registry);
    BmcTestCore::$snippets = [];

    $provider = new aFinaBuymeacoffeeServiceProvider($this->app);
    $provider->register();
    $this->app->instance('translator', new Translator(new FileLoader(new Filesystem(), bmcPath('lang')), 'en'));
    $provider->boot();

    expect($registry->has('buymeacoffee'))->toBeTrue()
        ->and(BmcTestCore::$snippets)->toHaveKey('bmcButton');
});
