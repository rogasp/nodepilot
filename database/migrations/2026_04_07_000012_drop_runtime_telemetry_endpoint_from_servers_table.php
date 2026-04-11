<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('servers', 'runtime_telemetry_endpoint')) {
            return;
        }

        Schema::table('servers', function (Blueprint $table) {
            $table->dropColumn('runtime_telemetry_endpoint');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('servers', 'runtime_telemetry_endpoint')) {
            return;
        }

        Schema::table('servers', function (Blueprint $table) {
            $table->string('runtime_telemetry_endpoint')
                ->nullable()
                ->after('runtime_telemetry_transport');
        });
    }
};
