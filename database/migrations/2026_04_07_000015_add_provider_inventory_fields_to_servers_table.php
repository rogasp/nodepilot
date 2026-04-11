<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->string('provisioning_source')->default('manual')->after('description');
            $table->string('provider_server_id')->nullable()->after('provisioning_source');
            $table->string('provisioning_state')->nullable()->after('provider_server_id');
            $table->json('provider_metadata_json')->nullable()->after('provisioning_state');
            $table->timestamp('provisioned_at')->nullable()->after('is_active');
            $table->timestamp('managed_at')->nullable()->after('provisioned_at');

            $table->index(['provisioning_source', 'provisioning_state']);
            $table->index('provider_server_id');
        });
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->dropIndex(['provisioning_source', 'provisioning_state']);
            $table->dropIndex(['provider_server_id']);
            $table->dropColumn([
                'provisioning_source',
                'provider_server_id',
                'provisioning_state',
                'provider_metadata_json',
                'provisioned_at',
                'managed_at',
            ]);
        });
    }
};
