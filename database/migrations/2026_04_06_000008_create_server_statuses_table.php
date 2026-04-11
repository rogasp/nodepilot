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
        Schema::create('server_statuses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->string('os_name');
            $table->string('os_version')->nullable();
            $table->string('kernel_version');
            $table->unsignedBigInteger('uptime_seconds');
            $table->decimal('cpu_load_1', 8, 2);
            $table->decimal('cpu_load_5', 8, 2);
            $table->decimal('cpu_load_15', 8, 2);
            $table->unsignedInteger('memory_total_mb');
            $table->unsignedInteger('memory_used_mb');
            $table->unsignedBigInteger('disk_total_kb');
            $table->unsignedBigInteger('disk_used_kb');
            $table->string('filesystem');
            $table->string('mount_point');
            $table->string('docker_version')->nullable();
            $table->string('docker_compose_version')->nullable();
            $table->timestamp('collected_at');
            $table->timestamps();

            $table->index(['server_id', 'collected_at']);
            $table->index('collected_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('server_statuses');
    }
};
