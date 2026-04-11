<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('discovered_provider_servers', function (Blueprint $table) {
            $table->id();
            $table->string('provider_key');
            $table->string('provider_server_id');
            $table->string('server_name');
            $table->string('preferred_host')->nullable();
            $table->string('public_ipv4')->nullable();
            $table->string('public_ipv6')->nullable();
            $table->string('region')->nullable();
            $table->string('image')->nullable();
            $table->string('instance_type')->nullable();
            $table->string('provider_status')->nullable();
            $table->json('provider_metadata_json')->nullable();
            $table->timestamp('first_discovered_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->string('resolution')->nullable();
            $table->foreignId('adopted_server_id')->nullable()->constrained('servers')->nullOnDelete();
            $table->timestamps();

            $table->unique(['provider_key', 'provider_server_id'], 'discovered_provider_servers_provider_unique');
            $table->index(['provider_key', 'resolved_at'], 'discovered_provider_servers_provider_resolved_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('discovered_provider_servers');
    }
};
