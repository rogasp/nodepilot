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
        Schema::create('container_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('docker_project_id')->nullable();
            $table->string('container_name');
            $table->string('container_id', 128);
            $table->string('image');
            $table->string('state', 64);
            $table->string('status_text');
            $table->json('ports_json')->nullable();
            $table->timestamp('collected_at');
            $table->timestamps();

            $table->index(['server_id', 'collected_at']);
            $table->index(['server_id', 'container_name']);
            $table->index('docker_project_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('container_snapshots');
    }
};
