<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->string('push_reporting_state')->default('active')->after('runtime_refresh_last_error');
            $table->unsignedInteger('push_reporting_failures')->default(0)->after('push_reporting_state');
            $table->timestamp('push_reporting_paused_until')->nullable()->after('push_reporting_failures');
            $table->timestamp('push_reporting_last_failure_at')->nullable()->after('push_reporting_paused_until');
            $table->text('push_reporting_last_error')->nullable()->after('push_reporting_last_failure_at');
            $table->timestamp('push_reporting_last_reported_at')->nullable()->after('push_reporting_last_error');

            $table->index(['push_reporting_state', 'runtime_telemetry_transport'], 'servers_push_reporting_state_transport_index');
        });
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->dropIndex('servers_push_reporting_state_transport_index');
            $table->dropColumn([
                'push_reporting_state',
                'push_reporting_failures',
                'push_reporting_paused_until',
                'push_reporting_last_failure_at',
                'push_reporting_last_error',
                'push_reporting_last_reported_at',
            ]);
        });
    }
};
