<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Moves the package's own tables out of the kernel's `afina_` prefix, rows included. Safe to run again.
 * When a table exists under both names, the empty one is dropped; when both hold rows, nothing changes
 * and the migration stops, because the handlers read only the new name and merging could lose state.
 * down() renames them back the same way.
 */
return new class extends Migration {
    /** old table => [new table, old index => new index] */
    private const TABLES = [
        'afina_bmc_subscriptions' => ['bmc_subscriptions', ['afina_bmc_subscriptions_key' => 'bmc_subscriptions_key']],
        'afina_bmc_activity' => ['bmc_activity', []],
    ];

    public function up(): void
    {
        $moves = [];

        foreach (self::TABLES as $old => [$new, $indexes]) {
            $moves[] = [$old, $new, $indexes];
        }

        $this->run($moves);
    }

    public function down(): void
    {
        $moves = [];

        foreach (self::TABLES as $old => [$new, $indexes]) {
            $moves[] = [$new, $old, array_flip($indexes)];
        }

        $this->run($moves);
    }

    /** @param list<array{string, string, array<string, string>}> $moves from, to, index before => index after */
    private function run(array $moves): void
    {
        // Every conflict is found before any table changes, so a stopped run leaves the schema as it was.
        foreach ($moves as [$from, $to]) {
            if (Schema::hasTable($from) && Schema::hasTable($to) && DB::table($from)->exists() && DB::table($to)->exists()) {
                throw new RuntimeException("aFinaBuymeacoffee: both $from and $to hold rows, so neither can be renamed over the other. "
                    . "Move the rows you need into $to, drop $from, then run the migrations again.");
            }
        }

        foreach ($moves as [$from, $to, $indexes]) {
            $this->move($from, $to, $indexes);
        }
    }

    /** @param array<string, string> $indexes index before => index after */
    private function move(string $from, string $to, array $indexes): void
    {
        if (Schema::hasTable($from) && Schema::hasTable($to)) {
            Schema::drop(DB::table($to)->exists() ? $from : $to);
        }

        if (Schema::hasTable($from) && !Schema::hasTable($to)) {
            Schema::rename($from, $to);
        }

        foreach ($indexes as $before => $after) {
            if (Schema::hasTable($to) && Schema::hasIndex($to, $before) && !Schema::hasIndex($to, $after)) {
                Schema::table($to, static fn (Blueprint $table) => $table->renameIndex($before, $after));
            }
        }
    }
};
