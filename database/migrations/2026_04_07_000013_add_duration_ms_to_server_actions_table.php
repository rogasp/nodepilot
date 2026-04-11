<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('server_actions', function (Blueprint $table) {
            $table->unsignedBigInteger('duration_ms')->nullable()->after('finished_at');
        });

        DB::table('server_actions')
            ->select(['id', 'started_at', 'finished_at'])
            ->whereNotNull('started_at')
            ->whereNotNull('finished_at')
            ->orderBy('id')
            ->get()
            ->each(function (object $action): void {
                $startedAt = Carbon::parse((string) $action->started_at);
                $finishedAt = Carbon::parse((string) $action->finished_at);

                DB::table('server_actions')
                    ->where('id', $action->id)
                    ->update([
                        'duration_ms' => $startedAt->diffInMilliseconds($finishedAt),
                    ]);
            });
    }

    public function down(): void
    {
        Schema::table('server_actions', function (Blueprint $table) {
            $table->dropColumn('duration_ms');
        });
    }
};
