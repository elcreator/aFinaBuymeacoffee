<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Moves the package's own tables out of the kernel's `afina_` prefix, rows included. Safe to run again:
 * a table is renamed only when it exists under the old name and not under the new one, so nothing is
 * ever dropped or merged. down() renames them back the same way.
 */
return new class extends Migration {
    /** old table => [new table, old index => new index] */
    private const TABLES = [
        'afina_bmc_subscriptions' => ['bmc_subscriptions', ['afina_bmc_subscriptions_key' => 'bmc_subscriptions_key']],
        'afina_bmc_activity' => ['bmc_activity', []],
    ];

    public function up(): void
    {
        foreach (self::TABLES as $old => [$new, $indexes]) {
            $this->move($old, $new, $indexes);
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $old => [$new, $indexes]) {
            $this->move($new, $old, array_flip($indexes));
        }
    }

    /** @param array<string, string> $indexes index before => index after */
    private function move(string $from, string $to, array $indexes): void
    {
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
