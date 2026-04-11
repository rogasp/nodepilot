<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->unsignedInteger('push_agent_interval_seconds')->default(60)->after('push_reporting_last_reported_at');
            $table->unsignedInteger('push_agent_timeout_seconds')->default(5)->after('push_agent_interval_seconds');
            $table->unsignedInteger('push_agent_max_backoff_seconds')->default(900)->after('push_agent_timeout_seconds');
            $table->unsignedInteger('push_agent_paused_poll_seconds')->default(300)->after('push_agent_max_backoff_seconds');
            $table->string('push_agent_version')->nullable()->after('push_agent_paused_poll_seconds');
            $table->string('push_agent_last_reported_settings_revision', 64)->nullable()->after('push_agent_version');
            $table->timestamp('push_agent_last_sync_at')->nullable()->after('push_agent_last_reported_settings_revision');
            $table->unsignedInteger('push_agent_last_collection_duration_ms')->nullable()->after('push_agent_last_sync_at');
            $table->boolean('push_agent_last_collection_complete')->default(true)->after('push_agent_last_collection_duration_ms');
            $table->json('push_agent_last_collection_errors_json')->nullable()->after('push_agent_last_collection_complete');
            $table->string('push_agent_last_reported_state')->nullable()->after('push_agent_last_collection_errors_json');
            $table->boolean('push_agent_last_reported_paused')->default(false)->after('push_agent_last_reported_state');
        });
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->dropColumn([
                'push_agent_interval_seconds',
                'push_agent_timeout_seconds',
                'push_agent_max_backoff_seconds',
                'push_agent_paused_poll_seconds',
                'push_agent_version',
                'push_agent_last_reported_settings_revision',
                'push_agent_last_sync_at',
                'push_agent_last_collection_duration_ms',
                'push_agent_last_collection_complete',
                'push_agent_last_collection_errors_json',
                'push_agent_last_reported_state',
                'push_agent_last_reported_paused',
            ]);
        });
    }
};
