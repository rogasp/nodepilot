<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('container_snapshots', function (Blueprint $table) {
            $table->foreign('docker_project_id')
                ->references('id')
                ->on('docker_projects')
                ->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('container_snapshots', function (Blueprint $table) {
            $table->dropForeign(['docker_project_id']);
        });
    }
};
