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
        Schema::create('servers', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->text('description')->nullable();
            $table->string('host');
            $table->unsignedSmallInteger('port')->default(22);
            $table->string('connection_type')->default('ssh');
            $table->string('ssh_user');
            $table->string('auth_method')->default('ssh_key');
            $table->string('ssh_key_name')->nullable();
            $table->string('environment');
            $table->boolean('has_docker')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamp('last_seen_at')->nullable();
            $table->string('last_status')->nullable();
            $table->json('tags')->nullable();
            $table->timestamps();

            $table->index(['environment', 'is_active']);
            $table->index('last_seen_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('servers');
    }
};
