<x-filament-widgets::widget>
    <div class="space-y-6">
        <section class="rounded-2xl border border-gray-200 bg-white p-6 shadow-sm dark:border-white/10 dark:bg-gray-900">
            <div class="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
                <div>
                    <h2 class="text-lg font-semibold text-gray-950 dark:text-white">Application Operations</h2>
                    <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">Monitor the local queue and scheduler chain that powers background refresh and other queued work.</p>
                    @if ($updatedAt)
                        <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">Updated at {{ $updatedAt }}</p>
                    @endif
                </div>

                <button
                    type="button"
                    wire:click="refreshMonitor"
                    class="inline-flex min-h-11 items-center justify-center rounded-full border border-gray-200 bg-white px-4 py-2 text-sm font-medium text-gray-700 transition hover:bg-gray-50 dark:border-white/10 dark:bg-white/5 dark:text-gray-200 dark:hover:bg-white/10"
                >Refresh</button>
            </div>

            <div class="mt-6 grid gap-4 md:grid-cols-2 xl:grid-cols-4">
                <div class="rounded-xl bg-gray-50 p-4 dark:bg-white/5">
                    <div class="text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">Queued Jobs</div>
                    <div class="mt-2 text-2xl font-semibold text-gray-950 dark:text-white">{{ $metrics['queued_jobs'] ?? 0 }}</div>
                    <div class="mt-2 text-xs text-gray-500 dark:text-gray-400">Oldest queued: {{ $metrics['oldest_queued_at'] ?? 'None' }}</div>
                </div>

                <div class="rounded-xl bg-gray-50 p-4 dark:bg-white/5">
                    <div class="text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">Failed Jobs</div>
                    <div class="mt-2 text-2xl font-semibold {{ ($metrics['failed_jobs'] ?? 0) > 0 ? 'text-rose-600 dark:text-rose-300' : 'text-gray-950 dark:text-white' }}">{{ $metrics['failed_jobs'] ?? 0 }}</div>
                    <div class="mt-2 text-xs text-gray-500 dark:text-gray-400">Latest failed: {{ $metrics['latest_failed_at'] ?? 'None' }}</div>
                </div>

                <div class="rounded-xl bg-gray-50 p-4 dark:bg-white/5">
                    <div class="text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">Unique Locks</div>
                    <div class="mt-2 text-2xl font-semibold text-gray-950 dark:text-white">{{ $metrics['unique_locks'] ?? 0 }}</div>
                    <div class="mt-2 text-xs text-gray-500 dark:text-gray-400">Background refresh uniqueness locks currently stored in cache.</div>
                </div>

                <div class="rounded-xl bg-gray-50 p-4 dark:bg-white/5">
                    <div class="text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">Latest Queue Heartbeat</div>
                    <div class="mt-2 text-sm font-semibold text-gray-950 dark:text-white">{{ $services[0]['heartbeat_at'] ?? 'Not recorded' }}</div>
                    <div class="mt-2 text-xs text-gray-500 dark:text-gray-400">Latest job type: {{ $metrics['queue_last_job_type'] ?? 'Unknown' }}</div>
                </div>
            </div>

            @if ($alerts !== [])
                <div class="mt-6 space-y-3">
                    @foreach ($alerts as $alert)
                        <div class="rounded-xl border px-4 py-3 text-sm {{ match ($alert['color']) {
                            'danger' => 'border-rose-200 bg-rose-50 text-rose-700 dark:border-rose-500/20 dark:bg-rose-500/10 dark:text-rose-200',
                            'success' => 'border-emerald-200 bg-emerald-50 text-emerald-700 dark:border-emerald-500/20 dark:bg-emerald-500/10 dark:text-emerald-200',
                            default => 'border-amber-200 bg-amber-50 text-amber-700 dark:border-amber-500/20 dark:bg-amber-500/10 dark:text-amber-200',
                        } }}">
                            {{ $alert['message'] }}
                        </div>
                    @endforeach
                </div>
            @endif

            <div class="mt-6 grid gap-4 lg:grid-cols-2">
                @foreach ($services as $service)
                    <div class="rounded-2xl border border-gray-200 p-5 dark:border-white/10">
                        <div class="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
                            <div>
                                <div class="flex items-center gap-3">
                                    <h3 class="text-base font-semibold text-gray-950 dark:text-white">{{ $service['label'] }}</h3>
                                    <span class="rounded-full px-3 py-1 text-xs font-semibold {{ match ($service['health']['color']) {
                                        'success' => 'bg-emerald-100 text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-300',
                                        'danger' => 'bg-rose-100 text-rose-700 dark:bg-rose-500/15 dark:text-rose-300',
                                        'warning' => 'bg-amber-100 text-amber-700 dark:bg-amber-500/15 dark:text-amber-300',
                                        default => 'bg-gray-100 text-gray-700 dark:bg-white/5 dark:text-gray-300',
                                    } }}">
                                        {{ $service['health']['label'] }}
                                    </span>
                                </div>

                                <p class="mt-2 text-sm text-gray-600 dark:text-gray-400">{{ $service['heartbeat_freshness'] }}</p>
                                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">Compose state: {{ $service['compose_status'] }}</p>
                            </div>

                            <div class="flex flex-wrap gap-2">
                                @if ($composeControlAvailable)
                                    <button
                                        type="button"
                                        wire:click="startService('{{ $service['key'] }}')"
                                        class="inline-flex min-h-11 items-center justify-center rounded-full border border-emerald-300 bg-white px-4 py-2 text-sm font-medium text-emerald-700 transition hover:bg-emerald-50 dark:border-emerald-500/20 dark:bg-emerald-500/10 dark:text-emerald-200 dark:hover:bg-emerald-500/20"
                                    >Start</button>

                                    <button
                                        type="button"
                                        wire:click="restartService('{{ $service['key'] }}')"
                                        class="inline-flex min-h-11 items-center justify-center rounded-full border border-gray-200 bg-white px-4 py-2 text-sm font-medium text-gray-700 transition hover:bg-gray-50 dark:border-white/10 dark:bg-white/5 dark:text-gray-200 dark:hover:bg-white/10"
                                    >Restart</button>
                                @endif
                            </div>
                        </div>

                        @if (! $composeControlAvailable)
                            <div class="mt-4 grid gap-3 md:grid-cols-2">
                                <div>
                                    <div class="text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">Manual Start</div>
                                    <pre class="mt-2 overflow-x-auto rounded-xl bg-gray-950 px-4 py-3 text-xs leading-6 text-gray-100"><code>{{ $service['manual_start_command'] }}</code></pre>
                                </div>

                                <div>
                                    <div class="text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">Manual Restart</div>
                                    <pre class="mt-2 overflow-x-auto rounded-xl bg-gray-950 px-4 py-3 text-xs leading-6 text-gray-100"><code>{{ $service['manual_restart_command'] }}</code></pre>
                                </div>
                            </div>
                        @endif
                    </div>
                @endforeach
            </div>

            @if (($metrics['latest_failed_summary'] ?? null) !== null)
                <div class="mt-6 rounded-xl border border-gray-200 bg-gray-50 p-4 dark:border-white/10 dark:bg-white/5">
                    <div class="text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">Latest Failed Job Summary</div>
                    <div class="mt-2 text-sm text-gray-700 dark:text-gray-300">{{ $metrics['latest_failed_summary'] }}</div>
                </div>
            @endif
        </section>
    </div>
</x-filament-widgets::widget>