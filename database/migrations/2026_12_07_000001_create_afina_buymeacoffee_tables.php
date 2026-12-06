<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Subscription state and webhook activity. Idempotent, no foreign keys and a no-op down(), like the
 * kernel migrations. No supporter name, email or notes are ever stored here.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('afina_bmc_subscriptions')) {
            Schema::create('afina_bmc_subscriptions', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->char('connection_id', 36);
                $table->string('environment', 32);
                $table->string('subscription_id', 64);
                $table->string('kind', 24); // membership|recurring_donation
                $table->string('status', 16); // active|canceled|paused
                $table->string('level_id', 64)->nullable();
                $table->string('level_name', 191)->nullable();
                $table->string('duration_type', 16)->nullable();
                $table->unsignedBigInteger('current_period_end')->nullable(); // unix seconds
                $table->unsignedBigInteger('last_created'); // envelope `created` of the newest applied event
                $table->unsignedInteger('revision');
                $table->timestamps(3);

                $table->unique(['connection_id', 'environment', 'subscription_id'], 'afina_bmc_subscriptions_key');
            });
        }

        // Last time any Buy Me a Coffee event reached the connection, for the silent-webhook warning.
        if (!Schema::hasTable('afina_bmc_activity')) {
            Schema::create('afina_bmc_activity', function (Blueprint $table) {
                $table->char('connection_id', 36);
                $table->string('environment', 32);
                $table->unsignedBigInteger('last_event_at'); // unix seconds

                $table->primary(['connection_id', 'environment']);
            });
        }
    }

    public function down(): void
    {
        // Intentionally empty: state tables are never dropped by a rollback.
    }
};
