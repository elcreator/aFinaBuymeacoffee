<?php

use Elcreator\aFina\Connections\ConnectionChange;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Security\Crypt;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\Facade;

/** Shared setup for the suite. Helpers are prefixed `bmc`. */

const BMC_TEST_SECRET = 'whsec-demo-signing-secret-0123456789';

function bmcPath(string $relative = ''): string
{
    return dirname(__DIR__) . ($relative === '' ? '' : '/' . ltrim($relative, '/'));
}

/** A fresh container with in-memory SQLite built by aFina's migrations. */
function bmcBoot(): Container
{
    $container = new Container();
    Container::setInstance($container);
    Facade::clearResolvedInstances();
    Facade::setFacadeApplication($container);

    $capsule = new Capsule();
    $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
    $capsule->setEventDispatcher(new Dispatcher(new Container()));
    $capsule->setAsGlobal();
    $capsule->bootEloquent();
    Model::setConnectionResolver($capsule->getDatabaseManager());

    $container->instance('db', $capsule->getDatabaseManager());
    $container->instance('db.schema', $capsule->schema());
    $container->instance('config', new Repository(['app' => ['fallback_locale' => 'en']]));

    BmcTestCore::$config = [];

    $files = glob(AFINABMC_AFINA_PATH . '/database/migrations/*.php') ?: [];
    sort($files);

    foreach ($files as $file) {
        (require $file)->up();
    }

    foreach (bmcMigrations() as $file) {
        (require $file)->up();
    }

    return $container;
}

/** @return list<string> the package's own migrations, in run order */
function bmcMigrations(): array
{
    $files = glob(bmcPath('database/migrations/*.php')) ?: [];
    sort($files);

    return $files;
}

function bmcRepository(): ConnectionRepository
{
    return new ConnectionRepository(new Crypt(Crypt::generateKey()));
}

/** A stored connection with the signing secret set. */
function bmcConnection(ConnectionRepository $repo, string $environment = 'live', bool $withSecret = true, string $status = 'active', string $account = 'demo-creator'): \Elcreator\aFina\Connections\Connection
{
    $connection = $repo->upsert(new ConnectionChange('buymeacoffee', 'notifications', $environment, $account, $status, ['label' => 'Demo page']));

    return $withSecret ? $repo->replaceCredentials($connection->id(), 0, ['signing_secret' => BMC_TEST_SECRET]) : $connection;
}

function bmcRemoveTree(string $path): void
{
    if (!is_dir($path)) {
        return;
    }

    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );

    foreach ($items as $item) {
        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }

    @rmdir($path);
}
