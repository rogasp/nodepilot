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
        Schema::create('docker_projects', function (Blueprint $table) {
            $table->id();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('path');
            $table->string('compose_file')->nullable();
            $table->boolean('is_managed')->default(false);
            $table->timestamp('last_deployed_at')->nullable();
            $table->timestamps();

            $table->unique(['server_id', 'path']);
            $table->index(['server_id', 'name']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('docker_projects');
    }
};
