<?php

use Elcreator\aFina\Connections\ConnectorConnectionSource;
use Elcreator\aFina\Connectors\ConnectorManifest;
use Elcreator\aFinaBuymeacoffee\Connection\BuymeacoffeeConnector;

/** The connection form of Buy Me a Coffee: what it takes, and what it refuses before anything is stored. */
beforeEach(function () {
    $this->schema = ConnectorConnectionSource::schemaOf(BuymeacoffeeConnector::manifest());
    $this->accepts = fn (string $key, array $values) => array_map($this->schema->field($key)->accepts(...), $values);
});

it('asks for a short account name', function () {
    expect(array_map($this->schema->acceptsAccount(...), ['main', 'Shop_1.eu-2', '', 'my shop', '-x', str_repeat('a', 65)]))
        ->toBe([true, true, false, false, false, false])
        ->and($this->schema->accountHelp)->toBe('aFinaBuymeacoffee::global.field_account_help');
})->skip(!property_exists(ConnectorManifest::class, 'accountPattern'), 'Needs aFina 0.1.72.');

it('takes the signing secret once the connection exists, without spaces', function () {
    expect($this->schema->field('signing_secret')->entersAfterCreate())->toBeTrue()
        ->and(($this->accepts)('signing_secret', ['0a1b2c', 'two words', '', str_repeat('a', 257)]))->toBe([true, false, false, false]);
})->skip(!property_exists(ConnectorManifest::class, 'accountPattern'), 'Needs aFina 0.1.72.');

it('has an English text for every field and its help', function () {
    $lang = require dirname(__DIR__, 2) . '/lang/en/global.php';

    foreach ([$this->schema->accountHelp, ...array_column(array_map(static fn ($f) => $f->toArray(), $this->schema->fields), 'help')] as $key) {
        if ($key !== '') {
            expect($lang)->toHaveKey(str_replace('aFinaBuymeacoffee::global.', '', $key));
        }
    }
});
