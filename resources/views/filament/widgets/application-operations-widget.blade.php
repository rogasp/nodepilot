<x-filament-widgets::widget>
    <div class="space-y-6">
        @switch($this->activePollingInterval())
            @case('1s')
                <div class="hidden" wire:poll.1s="refreshMonitor"></div>
                @break
            @case('2s')
                <div class="hidden" wire:poll.2s="refreshMonitor"></div>
                @break
            @case('5s')
                <div class="hidden" wire:poll.5s="refreshMonitor"></div>
                @break
            @case('10s')
                <div class="hidden" wire:poll.10s="refreshMonitor"></div>
                @break
            @case('20s')
                <div class="hidden" wire:poll.20s="refreshMonitor"></div>
                @break
            @case('60s')
                <div class="hidden" wire:poll.60s="refreshMonitor"></div>
                @break
            @case('120s')
                <div class="hidden" wire:poll.120s="refreshMonitor"></div>
                @break
        @endswitch

        <section class="rounded-2xl border border-gray-200 bg-white p-6 shadow-sm dark:border-white/10 dark:bg-gray-900">
            <div class="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
                <div>
                    <h2 class="text-lg font-semibold text-gray-950 dark:text-white">Application Operations</h2>
                    <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">Monitor the local queue and scheduler chain that powers background refresh and other queued work.</p>
                    @if ($updatedAt)
                        <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">Updated at {{ $updatedAt }}</p>
                    @endif
                    <p class="mt-2 text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">{{ $this->refreshStatusLabel() }}</p>
                </div>

                <div class="w-full max-w-xl rounded-2xl border border-gray-200 bg-gray-50 p-4 dark:border-white/10 dark:bg-white/5">
                    <div class="flex flex-col gap-4">
                        <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                            <div>
                                <div class="text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">Refresh Controls</div>
                                <div class="mt-2 flex flex-wrap items-center gap-3">
                                    @php($refreshModeBadge = $this->refreshModeBadge())
                                    <span class="rounded-full px-3 py-1 text-xs font-semibold {{ match ($refreshModeBadge['color']) {
                                        'success' => 'bg-emerald-100 text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-300',
                                        'warning' => 'bg-amber-100 text-amber-700 dark:bg-amber-500/15 dark:text-amber-300',
                                        default => 'bg-gray-100 text-gray-700 dark:bg-white/10 dark:text-gray-300',
                                    } }}">{{ $refreshModeBadge['label'] }}</span>
                                    <span class="text-sm text-gray-600 dark:text-gray-300">{{ $this->refreshModeDescription() }}</span>
                                </div>
                            </div>

                            <label class="flex flex-col gap-2 text-sm text-gray-700 dark:text-gray-200 sm:min-w-44">
                                <span class="text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">Polling Interval</span>
                                <select
                                    wire:model.live="refreshInterval"
                                    class="min-h-11 rounded-xl border border-gray-200 bg-white px-4 py-2 text-sm font-medium text-gray-700 transition dark:border-white/10 dark:bg-gray-900 dark:text-gray-200"
                                >
                                    @foreach ($this->refreshIntervalOptions() as $value => $label)
                                        <option value="{{ $value }}">{{ $label }}</option>
                                    @endforeach
                                </select>
                            </label>
                        </div>

                        <div class="flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:justify-end">
                            <button
                                type="button"
                                wire:click="toggleAutoRefresh"
                                @disabled($refreshInterval === 'manual')
                                class="inline-flex min-h-11 items-center justify-center rounded-xl border px-4 py-2 text-sm font-medium transition {{ $refreshInterval === 'manual'
                                    ? 'cursor-not-allowed border-gray-200 bg-gray-100 text-gray-400 dark:border-white/10 dark:bg-gray-900 dark:text-gray-500'
                                    : ($autoRefreshRunning
                                        ? 'border-amber-300 bg-white text-amber-700 hover:bg-amber-50 dark:border-amber-500/20 dark:bg-amber-500/10 dark:text-amber-200 dark:hover:bg-amber-500/20'
                                        : 'border-emerald-300 bg-white text-emerald-700 hover:bg-emerald-50 dark:border-emerald-500/20 dark:bg-emerald-500/10 dark:text-emerald-200 dark:hover:bg-emerald-500/20') }}"
                            >{{ $this->toggleAutoRefreshLabel() }}</button>

                            <button
                                type="button"
                                wire:click="refreshMonitor"
                                class="inline-flex min-h-11 items-center justify-center rounded-xl border border-gray-200 bg-white px-4 py-2 text-sm font-medium text-gray-700 transition hover:bg-gray-50 dark:border-white/10 dark:bg-gray-900 dark:text-gray-200 dark:hover:bg-white/10"
                            >Refresh Now</button>
                        </div>
                    </div>
                </div>
            </div>

            <div class="mt-6 grid gap-4 md:grid-cols-2 xl:grid-cols-5">
                <div class="rounded-xl bg-gray-50 p-4 dark:bg-white/5">
                    <div class="flex items-center justify-between gap-3">
                        <div class="text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">Background Refresh</div>
                        <span class="rounded-full px-3 py-1 text-xs font-semibold {{ match ($backgroundRefreshSignal['color'] ?? 'gray') {
                            'success' => 'bg-emerald-100 text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-300',
                            'danger' => 'bg-rose-100 text-rose-700 dark:bg-rose-500/15 dark:text-rose-300',
                            'warning' => 'bg-amber-100 text-amber-700 dark:bg-amber-500/15 dark:text-amber-300',
                            default => 'bg-gray-100 text-gray-700 dark:bg-white/5 dark:text-gray-300',
                        } }}">
                            {{ $backgroundRefreshSignal['label'] ?? 'Unknown' }}
                        </span>
                    </div>
                    <div class="mt-2 text-xs text-gray-500 dark:text-gray-400">{{ $backgroundRefreshSignal['message'] ?? 'No refresh health message is available.' }}</div>
                </div>

                <div class="rounded-xl bg-gray-50 p-4 dark:bg-white/5">
                    <div class="text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">Ready Queue Jobs</div>
                    <div class="mt-2 text-2xl font-semibold text-gray-950 dark:text-white">{{ $metrics['ready_jobs'] ?? 0 }}</div>
                    <div class="mt-2 text-xs text-gray-500 dark:text-gray-400">Oldest ready: {{ $metrics['oldest_queued_at'] ?? 'None' }}</div>
                    <div class="mt-2 text-xs text-gray-500 dark:text-gray-400">Delayed: {{ $metrics['delayed_jobs'] ?? 0 }} · In-flight: {{ $metrics['in_flight_jobs'] ?? 0 }} · Total rows: {{ $metrics['queued_jobs'] ?? 0 }}</div>
                    @if (($metrics['next_delayed_at'] ?? null) !== null)
                        <div class="mt-1 text-xs text-gray-500 dark:text-gray-400">Next delayed run: {{ $metrics['next_delayed_at'] }}</div>
                    @endif
                </div>

                <div class="rounded-xl bg-gray-50 p-4 dark:bg-white/5">
                    <div class="flex items-center justify-between gap-3">
                        <div class="text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">Failed Jobs</div>
                        <div class="flex items-center gap-2">
                            @if (($metrics['failed_jobs'] ?? 0) > 0)
                                <button
                                    type="button"
                                    wire:click="clearFailedJobs"
                                    class="inline-flex min-h-9 items-center justify-center rounded-full border border-rose-300 bg-white px-3 py-1.5 text-xs font-semibold text-rose-700 transition hover:bg-rose-50 dark:border-rose-500/20 dark:bg-rose-500/10 dark:text-rose-200 dark:hover:bg-rose-500/20"
                                >Clear Failed</button>
                            @endif

                            <span class="rounded-full px-3 py-1 text-xs font-semibold {{ match ($metrics['failed_jobs_signal']['color'] ?? 'gray') {
                                'success' => 'bg-emerald-100 text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-300',
                                'danger' => 'bg-rose-100 text-rose-700 dark:bg-rose-500/15 dark:text-rose-300',
                                'warning' => 'bg-amber-100 text-amber-700 dark:bg-amber-500/15 dark:text-amber-300',
                                default => 'bg-gray-100 text-gray-700 dark:bg-white/5 dark:text-gray-300',
                            } }}">
                                {{ $metrics['failed_jobs_signal']['label'] ?? 'Unknown' }}
                            </span>
                        </div>
                    </div>
                    <div class="mt-2 text-2xl font-semibold {{ ($metrics['failed_jobs'] ?? 0) > 0 ? 'text-rose-600 dark:text-rose-300' : 'text-gray-950 dark:text-white' }}">{{ $metrics['failed_jobs'] ?? 0 }}</div>
                    <div class="mt-2 text-xs text-gray-500 dark:text-gray-400">{{ $metrics['failed_jobs_signal']['message'] ?? 'Latest failed: '.($metrics['latest_failed_at'] ?? 'None') }}</div>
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
                                <button
                                    type="button"
                                    wire:click="openServiceLogs('{{ $service['key'] }}')"
                                    class="inline-flex min-h-11 items-center justify-center rounded-full border border-sky-300 bg-white px-4 py-2 text-sm font-medium text-sky-700 transition hover:bg-sky-50 dark:border-sky-500/20 dark:bg-sky-500/10 dark:text-sky-200 dark:hover:bg-sky-500/20"
                                >Logs</button>

                                <button
                                    type="button"
                                    wire:click="startService('{{ $service['key'] }}')"
                                    class="inline-flex min-h-11 items-center justify-center rounded-full border border-emerald-300 bg-white px-4 py-2 text-sm font-medium text-emerald-700 transition hover:bg-emerald-50 dark:border-emerald-500/20 dark:bg-emerald-500/10 dark:text-emerald-200 dark:hover:bg-emerald-500/20"
                                >Start</button>

                                <button
                                    type="button"
                                    wire:click="stopService('{{ $service['key'] }}')"
                                    class="inline-flex min-h-11 items-center justify-center rounded-full border border-rose-300 bg-white px-4 py-2 text-sm font-medium text-rose-700 transition hover:bg-rose-50 dark:border-rose-500/20 dark:bg-rose-500/10 dark:text-rose-200 dark:hover:bg-rose-500/20"
                                >Stop</button>

                                <button
                                    type="button"
                                    wire:click="restartService('{{ $service['key'] }}')"
                                    class="inline-flex min-h-11 items-center justify-center rounded-full border border-gray-200 bg-white px-4 py-2 text-sm font-medium text-gray-700 transition hover:bg-gray-50 dark:border-white/10 dark:bg-white/5 dark:text-gray-200 dark:hover:bg-white/10"
                                >Restart</button>
                            </div>
                        </div>

                        @if (! $composeControlAvailable)
                            <div class="mt-4 grid gap-3 md:grid-cols-3">
                                <div>
                                    <div class="text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">Manual Start</div>
                                    <pre class="mt-2 overflow-x-auto rounded-xl bg-gray-950 px-4 py-3 text-xs leading-6 text-gray-100"><code>{{ $service['manual_start_command'] }}</code></pre>
                                </div>

                                <div>
                                    <div class="text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">Manual Restart</div>
                                    <pre class="mt-2 overflow-x-auto rounded-xl bg-gray-950 px-4 py-3 text-xs leading-6 text-gray-100"><code>{{ $service['manual_restart_command'] }}</code></pre>
                                </div>

                                <div>
                                    <div class="text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">Manual Stop</div>
                                    <pre class="mt-2 overflow-x-auto rounded-xl bg-gray-950 px-4 py-3 text-xs leading-6 text-gray-100"><code>{{ $service['manual_stop_command'] }}</code></pre>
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

            <div class="mt-6 grid gap-4 xl:grid-cols-3">
                <section class="rounded-2xl border border-gray-200 p-5 dark:border-white/10">
                    <div class="flex items-center justify-between gap-3">
                        <div>
                            <h3 class="text-base font-semibold text-gray-950 dark:text-white">Ready Queue Jobs</h3>
                            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">Jobs that can run immediately.</p>
                        </div>
                        <span class="rounded-full bg-amber-100 px-3 py-1 text-xs font-semibold text-amber-700 dark:bg-amber-500/15 dark:text-amber-300">{{ count($metrics['ready_job_entries'] ?? []) }}</span>
                    </div>

                    <div class="mt-4 max-h-[20rem] space-y-3 overflow-y-auto overflow-x-hidden pr-1">
                        @forelse (($metrics['ready_job_entries'] ?? []) as $job)
                            <button
                                type="button"
                                wire:click="openJobDetail('ready', {{ $job['id'] }})"
                                class="block w-full overflow-hidden rounded-xl bg-gray-50 p-4 text-left transition hover:bg-gray-100 dark:bg-white/5 dark:hover:bg-white/10"
                            >
                                <div class="flex items-start justify-between gap-3">
                                    <div>
                                        <div class="text-sm font-semibold text-gray-950 dark:text-white">{{ $job['job_label'] }}</div>
                                        <div class="mt-1 text-xs text-gray-500 dark:text-gray-400">Queue: {{ $job['queue'] }}</div>
                                    </div>
                                    <div class="text-xs text-gray-500 dark:text-gray-400">#{{ $job['id'] }}</div>
                                </div>

                                @if (($job['server']['id'] ?? null) !== null)
                                    <div class="mt-2 truncate text-xs text-gray-600 dark:text-gray-300">Server: {{ $job['server']['name'] ?? 'Unknown server' }} @if(($job['server']['host'] ?? null) !== null)· {{ $job['server']['host'] }} @endif · #{{ $job['server']['id'] }}</div>
                                @endif

                                <div class="mt-2 text-xs text-gray-500 dark:text-gray-400">Queued: {{ $job['created_at'] ?? 'Unknown' }}</div>
                            </button>
                        @empty
                            <div class="rounded-xl bg-gray-50 p-4 text-sm text-gray-500 dark:bg-white/5 dark:text-gray-400">No ready jobs are waiting right now.</div>
                        @endforelse
                    </div>
                </section>

                <section class="rounded-2xl border border-gray-200 p-5 dark:border-white/10">
                    <div class="flex items-center justify-between gap-3">
                        <div>
                            <h3 class="text-base font-semibold text-gray-950 dark:text-white">Delayed Queue Jobs</h3>
                            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">Jobs scheduled for a future run time.</p>
                        </div>
                        <span class="rounded-full bg-gray-100 px-3 py-1 text-xs font-semibold text-gray-700 dark:bg-white/5 dark:text-gray-300">{{ count($metrics['delayed_job_entries'] ?? []) }}</span>
                    </div>

                    <div class="mt-4 max-h-[20rem] space-y-3 overflow-y-auto overflow-x-hidden pr-1">
                        @forelse (($metrics['delayed_job_entries'] ?? []) as $job)
                            <button
                                type="button"
                                wire:click="openJobDetail('delayed', {{ $job['id'] }})"
                                class="block w-full overflow-hidden rounded-xl bg-gray-50 p-4 text-left transition hover:bg-gray-100 dark:bg-white/5 dark:hover:bg-white/10"
                            >
                                <div class="flex items-start justify-between gap-3">
                                    <div>
                                        <div class="text-sm font-semibold text-gray-950 dark:text-white">{{ $job['job_label'] }}</div>
                                        <div class="mt-1 text-xs text-gray-500 dark:text-gray-400">Queue: {{ $job['queue'] }}</div>
                                    </div>
                                    <div class="text-xs text-gray-500 dark:text-gray-400">#{{ $job['id'] }}</div>
                                </div>

                                @if (($job['server']['id'] ?? null) !== null)
                                    <div class="mt-2 truncate text-xs text-gray-600 dark:text-gray-300">Server: {{ $job['server']['name'] ?? 'Unknown server' }} @if(($job['server']['host'] ?? null) !== null)· {{ $job['server']['host'] }} @endif · #{{ $job['server']['id'] }}</div>
                                @endif

                                <div class="mt-2 text-xs text-gray-500 dark:text-gray-400">Runs at: {{ $job['available_at'] ?? 'Unknown' }}</div>
                            </button>
                        @empty
                            <div class="rounded-xl bg-gray-50 p-4 text-sm text-gray-500 dark:bg-white/5 dark:text-gray-400">No delayed jobs are currently scheduled.</div>
                        @endforelse
                    </div>
                </section>

                <section class="rounded-2xl border border-gray-200 p-5 dark:border-white/10">
                    <div class="flex items-center justify-between gap-3">
                        <div>
                            <h3 class="text-base font-semibold text-gray-950 dark:text-white">Failed Jobs</h3>
                            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">Recent failures available for triage.</p>
                        </div>
                        <div class="flex items-center gap-2">
                            @if (($metrics['failed_jobs'] ?? 0) > 0)
                                <button
                                    type="button"
                                    wire:click="clearFailedJobs"
                                    class="inline-flex min-h-9 items-center justify-center rounded-full border border-rose-300 bg-white px-3 py-1.5 text-xs font-semibold text-rose-700 transition hover:bg-rose-50 dark:border-rose-500/20 dark:bg-rose-500/10 dark:text-rose-200 dark:hover:bg-rose-500/20"
                                >Clear Failed</button>
                            @endif

                            <span class="rounded-full bg-rose-100 px-3 py-1 text-xs font-semibold text-rose-700 dark:bg-rose-500/15 dark:text-rose-300">{{ count($metrics['failed_job_entries'] ?? []) }}</span>
                        </div>
                    </div>

                    <div class="mt-4 max-h-[20rem] space-y-3 overflow-y-auto overflow-x-hidden pr-1">
                        @forelse (($metrics['failed_job_entries'] ?? []) as $job)
                            <button
                                type="button"
                                wire:click="openJobDetail('failed', {{ $job['id'] }})"
                                class="block w-full overflow-hidden rounded-xl bg-gray-50 p-4 text-left transition hover:bg-gray-100 dark:bg-white/5 dark:hover:bg-white/10"
                            >
                                <div class="flex items-start justify-between gap-3">
                                    <div>
                                        <div class="text-sm font-semibold text-gray-950 dark:text-white">{{ $job['job_label'] }}</div>
                                        <div class="mt-1 text-xs text-gray-500 dark:text-gray-400">Queue: {{ $job['queue'] }}</div>
                                    </div>
                                    <div class="text-xs text-gray-500 dark:text-gray-400">{{ $job['failed_at'] ?? 'Unknown' }}</div>
                                </div>

                                @if (($job['server']['id'] ?? null) !== null)
                                    <div class="mt-2 truncate text-xs text-gray-600 dark:text-gray-300">Server: {{ $job['server']['name'] ?? 'Unknown server' }} @if(($job['server']['host'] ?? null) !== null)· {{ $job['server']['host'] }} @endif · #{{ $job['server']['id'] }}</div>
                                @endif
                            </button>
                        @empty
                            <div class="rounded-xl bg-gray-50 p-4 text-sm text-gray-500 dark:bg-white/5 dark:text-gray-400">No failed jobs are currently recorded.</div>
                        @endforelse
                    </div>
                </section>
            </div>

            @if ($selectedJobDetail !== null)
                <div class="fixed inset-0 z-40 flex items-center justify-center bg-gray-950/60 px-4 py-6" wire:key="job-detail-modal">
                    <div class="flex h-[calc(100vh-3rem)] w-full max-w-3xl flex-col overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-2xl dark:border-white/10 dark:bg-gray-900">
                        <div class="shrink-0 border-b border-gray-200 px-6 py-5 dark:border-white/10">
                            <div class="flex items-start justify-between gap-4">
                                <div>
                                    <div class="text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">{{ strtoupper(str_replace('_', ' ', $selectedJobSection ?? 'job')) }}</div>
                                    <h3 class="mt-2 text-lg font-semibold text-gray-950 dark:text-white">{{ $selectedJobDetail['job_label'] ?? 'Job details' }}</h3>
                                    <div class="mt-1 break-all text-sm text-gray-500 dark:text-gray-400">{{ $selectedJobDetail['job_class'] ?? 'Unknown job class' }}</div>
                                    <div class="mt-3 flex flex-wrap gap-x-4 gap-y-1 text-xs text-gray-500 dark:text-gray-400">
                                        <div>Queue: {{ $selectedJobDetail['queue'] ?? 'default' }}</div>
                                        @if (($selectedJobDetail['server']['name'] ?? null) !== null)
                                            <div>Server: {{ $selectedJobDetail['server']['name'] }}@if(($selectedJobDetail['server']['host'] ?? null) !== null) · {{ $selectedJobDetail['server']['host'] }}@endif</div>
                                        @endif
                                        @if (($selectedJobDetail['failed_at'] ?? null) !== null)
                                            <div>Failed: {{ $selectedJobDetail['failed_at'] }}</div>
                                        @elseif (($selectedJobDetail['available_at'] ?? null) !== null)
                                            <div>Run at: {{ $selectedJobDetail['available_at'] }}</div>
                                        @elseif (($selectedJobDetail['created_at'] ?? null) !== null)
                                            <div>Queued: {{ $selectedJobDetail['created_at'] }}</div>
                                        @endif
                                    </div>
                                </div>

                                <button
                                    type="button"
                                    wire:click="closeJobDetail"
                                    aria-label="Close job details"
                                    class="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-full border border-gray-200 bg-white text-lg font-semibold text-gray-700 transition hover:bg-gray-50 dark:border-white/10 dark:bg-white/5 dark:text-gray-200 dark:hover:bg-white/10"
                                >&times;</button>
                            </div>
                        </div>

                        <div class="min-h-0 flex-1 overflow-y-auto overflow-x-hidden px-6 py-5">
                            <div class="grid gap-4 md:grid-cols-2">
                                <div class="rounded-xl bg-gray-50 p-4 dark:bg-white/5">
                                    <div class="text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">Metadata</div>
                                    <dl class="mt-3 space-y-2 text-sm text-gray-700 dark:text-gray-300">
                                        <div><span class="font-medium">Row ID:</span> {{ $selectedJobDetail['id'] ?? 'Unknown' }}</div>
                                        @if (($selectedJobDetail['uuid'] ?? null) !== null)
                                            <div><span class="font-medium">UUID:</span> {{ $selectedJobDetail['uuid'] }}</div>
                                        @endif
                                        <div><span class="font-medium">Queue:</span> {{ $selectedJobDetail['queue'] ?? 'default' }}</div>
                                        @if (($selectedJobDetail['attempts'] ?? null) !== null)
                                            <div><span class="font-medium">Attempts:</span> {{ $selectedJobDetail['attempts'] }}</div>
                                        @endif
                                        @if (($selectedJobDetail['created_at'] ?? null) !== null)
                                            <div><span class="font-medium">Queued:</span> {{ $selectedJobDetail['created_at'] }}</div>
                                        @endif
                                        @if (($selectedJobDetail['available_at'] ?? null) !== null)
                                            <div><span class="font-medium">Available At:</span> {{ $selectedJobDetail['available_at'] }}</div>
                                        @endif
                                        @if (($selectedJobDetail['reserved_at'] ?? null) !== null)
                                            <div><span class="font-medium">Reserved At:</span> {{ $selectedJobDetail['reserved_at'] }}</div>
                                        @endif
                                        @if (($selectedJobDetail['failed_at'] ?? null) !== null)
                                            <div><span class="font-medium">Failed At:</span> {{ $selectedJobDetail['failed_at'] }}</div>
                                        @endif
                                    </dl>
                                </div>

                                <div class="rounded-xl bg-gray-50 p-4 dark:bg-white/5">
                                    <div class="text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">Server</div>
                                    @if (($selectedJobDetail['server']['id'] ?? null) !== null)
                                        <dl class="mt-3 space-y-2 text-sm text-gray-700 dark:text-gray-300">
                                            <div><span class="font-medium">Name:</span> {{ $selectedJobDetail['server']['name'] ?? 'Unknown server' }}</div>
                                            <div><span class="font-medium">Host:</span> {{ $selectedJobDetail['server']['host'] ?? 'Unknown host' }}</div>
                                            <div><span class="font-medium">Server ID:</span> {{ $selectedJobDetail['server']['id'] }}</div>
                                        </dl>
                                    @else
                                        <div class="mt-3 text-sm text-gray-500 dark:text-gray-400">No server reference could be extracted from this payload.</div>
                                    @endif
                                </div>
                            </div>

                            @if (($selectedJobDetail['exception'] ?? null) !== null)
                                <div class="mt-4 rounded-xl bg-gray-50 p-4 dark:bg-white/5">
                                    <div class="text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">Exception</div>
                                    <pre class="mt-3 overflow-x-hidden whitespace-pre-wrap break-words text-xs leading-6 text-gray-700 dark:text-gray-300"><code>{{ $selectedJobDetail['exception'] }}</code></pre>
                                </div>
                            @endif

                            @if (($selectedJobDetail['payload'] ?? null) !== null)
                                <div class="mt-4 rounded-xl bg-gray-50 p-4 dark:bg-white/5">
                                    <div class="text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">Payload</div>
                                    <pre class="mt-3 overflow-x-hidden whitespace-pre-wrap break-all text-xs leading-6 text-gray-700 dark:text-gray-300"><code>{{ $selectedJobDetail['payload'] }}</code></pre>
                                </div>
                            @endif
                        </div>

                        <div class="shrink-0 border-t border-gray-200 px-6 py-4 dark:border-white/10">
                            <div class="flex flex-wrap justify-end gap-3">
                                <button
                                    type="button"
                                    wire:click="refreshMonitor"
                                    class="inline-flex min-h-11 items-center justify-center rounded-full border border-gray-200 bg-white px-4 py-2 text-sm font-medium text-gray-700 transition hover:bg-gray-50 dark:border-white/10 dark:bg-white/5 dark:text-gray-200 dark:hover:bg-white/10"
                                >Refresh Snapshot</button>

                                <button
                                    type="button"
                                    wire:click="closeJobDetail"
                                    class="inline-flex min-h-11 items-center justify-center rounded-full border border-gray-200 bg-white px-4 py-2 text-sm font-medium text-gray-700 transition hover:bg-gray-50 dark:border-white/10 dark:bg-white/5 dark:text-gray-200 dark:hover:bg-white/10"
                                >Close</button>

                                @if (($selectedJobSection ?? null) === 'failed' && ($selectedJobDetail['uuid'] ?? null) !== null)
                                    <button
                                        type="button"
                                        wire:click="clearFailedJobs"
                                        class="inline-flex min-h-11 items-center justify-center rounded-full border border-rose-300 bg-white px-4 py-2 text-sm font-medium text-rose-700 transition hover:bg-rose-50 dark:border-rose-500/20 dark:bg-rose-500/10 dark:text-rose-200 dark:hover:bg-rose-500/20"
                                    >Clear Failed Jobs</button>

                                    <button
                                        type="button"
                                        wire:click="retryFailedJob('{{ $selectedJobDetail['uuid'] }}')"
                                        class="inline-flex min-h-11 items-center justify-center rounded-full border border-emerald-300 bg-white px-4 py-2 text-sm font-medium text-emerald-700 transition hover:bg-emerald-50 dark:border-emerald-500/20 dark:bg-emerald-500/10 dark:text-emerald-200 dark:hover:bg-emerald-500/20"
                                    >Retry Failed Job</button>
                                @endif
                            </div>
                        </div>
                    </div>
                </div>
            @endif

            @if ($selectedServiceLogs !== null)
                <div class="fixed inset-0 z-40 flex items-center justify-center bg-gray-950/60 px-4 py-6" wire:key="service-logs-modal">
                    <div class="flex h-[calc(100vh-3rem)] w-full max-w-5xl flex-col overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-2xl dark:border-white/10 dark:bg-gray-900">
                        <div class="shrink-0 border-b border-gray-200 px-6 py-5 dark:border-white/10">
                            <div class="flex items-start justify-between gap-4">
                                <div>
                                    <div class="text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">Service Logs</div>
                                    <h3 class="mt-2 text-lg font-semibold text-gray-950 dark:text-white">{{ $selectedServiceLogs['label'] ?? 'Service logs' }}</h3>
                                    <div class="mt-1 text-sm text-gray-500 dark:text-gray-400">Compose service: {{ $selectedServiceLogs['compose_service'] ?? 'Unknown' }}</div>
                                    <div class="mt-3 flex flex-wrap gap-x-4 gap-y-1 text-xs text-gray-500 dark:text-gray-400">
                                        <div>Fetched: {{ $selectedServiceLogs['fetched_at'] ?? 'Unknown' }}</div>
                                        <div>Lines: {{ count($selectedServiceLogs['lines'] ?? []) }}</div>
                                    </div>
                                </div>

                                <button
                                    type="button"
                                    wire:click="closeServiceLogs"
                                    aria-label="Close service logs"
                                    class="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-full border border-gray-200 bg-white text-lg font-semibold text-gray-700 transition hover:bg-gray-50 dark:border-white/10 dark:bg-white/5 dark:text-gray-200 dark:hover:bg-white/10"
                                >&times;</button>
                            </div>
                        </div>

                        <div class="min-h-0 flex-1 overflow-y-auto overflow-x-hidden px-6 py-5">
                            @if (($selectedServiceLogs['lines'] ?? []) !== [])
                                <div class="rounded-xl bg-gray-950 p-4">
                                    <pre class="overflow-x-hidden whitespace-pre-wrap break-words text-xs leading-6 text-gray-100"><code>{{ implode("\n", $selectedServiceLogs['lines']) }}</code></pre>
                                </div>
                            @else
                                <div class="rounded-xl bg-gray-50 p-4 text-sm text-gray-500 dark:bg-white/5 dark:text-gray-400">No recent log lines were returned for this service.</div>
                            @endif

                            <div class="mt-4 rounded-xl bg-gray-50 p-4 dark:bg-white/5">
                                <div class="text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">Manual Logs Command</div>
                                <pre class="mt-3 overflow-x-hidden whitespace-pre-wrap break-all text-xs leading-6 text-gray-700 dark:text-gray-300"><code>{{ $selectedServiceLogs['manual_logs_command'] ?? 'docker compose logs' }}</code></pre>
                            </div>
                        </div>

                        <div class="shrink-0 border-t border-gray-200 px-6 py-4 dark:border-white/10">
                            <div class="flex flex-wrap justify-end gap-3">
                                <button
                                    type="button"
                                    wire:click="refreshServiceLogs"
                                    class="inline-flex min-h-11 items-center justify-center rounded-full border border-sky-300 bg-white px-4 py-2 text-sm font-medium text-sky-700 transition hover:bg-sky-50 dark:border-sky-500/20 dark:bg-sky-500/10 dark:text-sky-200 dark:hover:bg-sky-500/20"
                                >Refresh Logs</button>

                                @if (($selectedServiceLogs['service_key'] ?? null) !== null)
                                    <button
                                        type="button"
                                        wire:click="startService('{{ $selectedServiceLogs['service_key'] }}')"
                                        class="inline-flex min-h-11 items-center justify-center rounded-full border border-emerald-300 bg-white px-4 py-2 text-sm font-medium text-emerald-700 transition hover:bg-emerald-50 dark:border-emerald-500/20 dark:bg-emerald-500/10 dark:text-emerald-200 dark:hover:bg-emerald-500/20"
                                    >Start</button>

                                    <button
                                        type="button"
                                        wire:click="stopService('{{ $selectedServiceLogs['service_key'] }}')"
                                        class="inline-flex min-h-11 items-center justify-center rounded-full border border-rose-300 bg-white px-4 py-2 text-sm font-medium text-rose-700 transition hover:bg-rose-50 dark:border-rose-500/20 dark:bg-rose-500/10 dark:text-rose-200 dark:hover:bg-rose-500/20"
                                    >Stop</button>

                                    <button
                                        type="button"
                                        wire:click="restartService('{{ $selectedServiceLogs['service_key'] }}')"
                                        class="inline-flex min-h-11 items-center justify-center rounded-full border border-gray-200 bg-white px-4 py-2 text-sm font-medium text-gray-700 transition hover:bg-gray-50 dark:border-white/10 dark:bg-white/5 dark:text-gray-200 dark:hover:bg-white/10"
                                    >Restart</button>
                                @endif

                                <button
                                    type="button"
                                    wire:click="closeServiceLogs"
                                    class="inline-flex min-h-11 items-center justify-center rounded-full border border-gray-200 bg-white px-4 py-2 text-sm font-medium text-gray-700 transition hover:bg-gray-50 dark:border-white/10 dark:bg-white/5 dark:text-gray-200 dark:hover:bg-white/10"
                                >Close</button>
                            </div>
                        </div>
                    </div>
                </div>
            @endif
        </section>
    </div>
</x-filament-widgets::widget>