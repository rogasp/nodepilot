<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->string('runtime_telemetry_transport')
                ->default('ssh')
                ->after('auth_method');
            $table->text('runtime_telemetry_token')
                ->nullable()
                ->after('runtime_telemetry_transport');
        });
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->dropColumn([
                'runtime_telemetry_transport',
                'runtime_telemetry_token',
            ]);
        });
    }
};
