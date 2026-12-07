<?php

use Elcreator\aFinaBuymeacoffee\Subscriptions\SubscriptionStateHandler;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

function bmcMigration(string $name): object
{
    return require bmcPath('database/migrations/' . $name . '.php');
}

function bmcSeedState(string $subscriptions, string $activity): void
{
    DB::table($subscriptions)->insert([
        'connection_id' => 'c-1', 'environment' => 'live', 'subscription_id' => 'sub_1', 'kind' => 'membership',
        'status' => 'active', 'last_created' => 1719825600, 'revision' => 3,
    ]);
    DB::table($activity)->insert(['connection_id' => 'c-1', 'environment' => 'live', 'last_event_at' => 1719825700]);
}

beforeEach(function () {
    bmcBoot();
    $this->create = fn () => bmcMigration('2026_12_07_000001_create_afina_buymeacoffee_tables');
    $this->rename = fn () => bmcMigration('2026_12_08_000001_rename_buymeacoffee_tables');
    $this->tables = fn () => array_values(array_filter(
        ['afina_bmc_activity', 'afina_bmc_subscriptions', 'bmc_activity', 'bmc_subscriptions'],
        static fn (string $t) => Schema::hasTable($t),
    ));
});

it('creates the tables without the kernel prefix on a fresh install', function () {
    expect(($this->tables)())->toBe(['bmc_activity', 'bmc_subscriptions'])
        ->and(SubscriptionStateHandler::TABLE)->toBe('bmc_subscriptions')
        ->and(SubscriptionStateHandler::ACTIVITY_TABLE)->toBe('bmc_activity')
        ->and(Schema::hasIndex('bmc_subscriptions', 'bmc_subscriptions_key'))->toBeTrue();
});

it('renames old tables with their rows up and back down, and is safe to run again', function () {
    ($this->rename)()->down();
    expect(($this->tables)())->toBe(['afina_bmc_activity', 'afina_bmc_subscriptions'])
        ->and(Schema::hasIndex('afina_bmc_subscriptions', 'afina_bmc_subscriptions_key'))->toBeTrue();

    bmcSeedState('afina_bmc_subscriptions', 'afina_bmc_activity');
    ($this->rename)()->up();
    ($this->rename)()->up();

    expect(($this->tables)())->toBe(['bmc_activity', 'bmc_subscriptions'])
        ->and(Schema::hasIndex('bmc_subscriptions', 'bmc_subscriptions_key'))->toBeTrue()
        ->and(Schema::hasIndex('bmc_subscriptions', 'afina_bmc_subscriptions_key'))->toBeFalse()
        ->and(DB::table('bmc_subscriptions')->value('revision'))->toBe(3)
        ->and(DB::table('bmc_activity')->value('last_event_at'))->toBe(1719825700);

    ($this->rename)()->down();
    ($this->rename)()->down();

    expect(($this->tables)())->toBe(['afina_bmc_activity', 'afina_bmc_subscriptions'])
        ->and(Schema::hasIndex('afina_bmc_subscriptions', 'afina_bmc_subscriptions_key'))->toBeTrue()
        ->and(DB::table('afina_bmc_subscriptions')->value('subscription_id'))->toBe('sub_1')
        ->and(DB::table('afina_bmc_activity')->count())->toBe(1);

    ($this->rename)()->up();

    expect(DB::table('bmc_subscriptions')->count())->toBe(1)->and(DB::table('bmc_activity')->count())->toBe(1);
});

it('keeps the unique key working after the rename', function () {
    ($this->rename)()->down();
    ($this->rename)()->up();
    bmcSeedState('bmc_subscriptions', 'bmc_activity');

    expect(fn () => bmcSeedState('bmc_subscriptions', 'bmc_activity'))->toThrow(\Illuminate\Database\QueryException::class);
});

it('never brings the old tables back when the create migration runs again', function () {
    ($this->create)()->up();
    expect(($this->tables)())->toBe(['bmc_activity', 'bmc_subscriptions']);

    ($this->rename)()->down();
    ($this->create)()->up();
    expect(($this->tables)())->toBe(['afina_bmc_activity', 'afina_bmc_subscriptions']);
});

it('drops and merges nothing when both names exist', function () {
    ($this->rename)()->down();
    bmcSeedState('afina_bmc_subscriptions', 'afina_bmc_activity');
    Schema::create('bmc_activity', function ($table) {
        $table->char('connection_id', 36);
        $table->string('environment', 32);
        $table->unsignedBigInteger('last_event_at');
    });

    ($this->rename)()->up();

    expect(($this->tables)())->toBe(['afina_bmc_activity', 'bmc_activity', 'bmc_subscriptions'])
        ->and(DB::table('afina_bmc_activity')->count())->toBe(1)
        ->and(DB::table('bmc_activity')->count())->toBe(0)
        ->and(DB::table('bmc_subscriptions')->count())->toBe(1);
});
