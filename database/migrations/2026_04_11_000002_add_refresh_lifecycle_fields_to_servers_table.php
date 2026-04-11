<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->string('status_refresh_state')->default('active')->after('last_status');
            $table->unsignedInteger('status_refresh_failures')->default(0)->after('status_refresh_state');
            $table->timestamp('status_refresh_paused_until')->nullable()->after('status_refresh_failures');
            $table->timestamp('status_refresh_last_failure_at')->nullable()->after('status_refresh_paused_until');
            $table->text('status_refresh_last_error')->nullable()->after('status_refresh_last_failure_at');
            $table->string('runtime_refresh_state')->default('active')->after('status_refresh_last_error');
            $table->unsignedInteger('runtime_refresh_failures')->default(0)->after('runtime_refresh_state');
            $table->timestamp('runtime_refresh_paused_until')->nullable()->after('runtime_refresh_failures');
            $table->timestamp('runtime_refresh_last_failure_at')->nullable()->after('runtime_refresh_paused_until');
            $table->text('runtime_refresh_last_error')->nullable()->after('runtime_refresh_last_failure_at');

            $table->index(['status_refresh_state', 'is_active'], 'servers_status_refresh_state_is_active_index');
            $table->index(['runtime_refresh_state', 'is_active'], 'servers_runtime_refresh_state_is_active_index');
        });
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->dropIndex('servers_status_refresh_state_is_active_index');
            $table->dropIndex('servers_runtime_refresh_state_is_active_index');
            $table->dropColumn([
                'status_refresh_state',
                'status_refresh_failures',
                'status_refresh_paused_until',
                'status_refresh_last_failure_at',
                'status_refresh_last_error',
                'runtime_refresh_state',
                'runtime_refresh_failures',
                'runtime_refresh_paused_until',
                'runtime_refresh_last_failure_at',
                'runtime_refresh_last_error',
            ]);
        });
    }
};
