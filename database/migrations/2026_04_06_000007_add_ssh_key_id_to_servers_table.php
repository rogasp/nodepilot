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
        Schema::table('servers', function (Blueprint $table) {
            $table->foreignId('ssh_key_id')
                ->nullable()
                ->constrained('ssh_keys')
                ->nullOnDelete();

            $table->dropColumn('ssh_key_name');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->string('ssh_key_name')->nullable();
            $table->dropConstrainedForeignId('ssh_key_id');
        });
    }
};
