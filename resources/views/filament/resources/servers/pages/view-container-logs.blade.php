<x-filament-panels::page>
    @php($selectedContainer = $this->getSelectedContainerCard())

    <div class="space-y-6">
        <section class="rounded-xl bg-white p-6 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
            <div class="space-y-4">
                <div>
                    <h2 class="text-base font-semibold text-gray-950 dark:text-white">Read-only container logs</h2>
                    <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
                        View recent logs for a known container on this server. Output is limited to the last {{ $this->getTailLimit() }} lines and at most {{ $this->getOutputByteLimit() }} bytes.
                    </p>
                </div>

                @if ($this->getContainerOptions() === [])
                    <div class="rounded-lg border border-dashed border-gray-300 p-4 text-sm text-gray-600 dark:border-gray-700 dark:text-gray-400">
                        No known container snapshots are available yet. Run Test Connection first.
                    </div>
                @else
                    <div class="grid gap-6 lg:grid-cols-[320px_minmax(0,1fr)]">
                        <section class="rounded-xl border border-gray-200 bg-gray-50 p-3 dark:border-white/10 dark:bg-white/5">
                            <div class="mb-3 px-2">
                                <h3 class="text-sm font-semibold text-gray-950 dark:text-white">Known containers</h3>
                                <p class="mt-1 text-xs text-gray-600 dark:text-gray-400">Click a container to load its latest bounded logs.</p>
                            </div>

                            <div class="space-y-2">
                                @foreach ($this->getContainerCards() as $snapshot)
                                    <button
                                        type="button"
                                        wire:click="selectContainer({{ $snapshot['id'] }})"
                                        class="block w-full rounded-xl border px-4 py-3 text-left transition {{ $selectedContainer !== null && $selectedContainer['id'] === $snapshot['id']
                                            ? 'border-sky-500 bg-sky-50 ring-2 ring-sky-500/20 dark:border-sky-400 dark:bg-sky-500/10 dark:ring-sky-400/20'
                                            : 'border-gray-200 bg-white hover:border-gray-300 hover:bg-gray-100 dark:border-white/10 dark:bg-gray-900 dark:hover:border-white/20 dark:hover:bg-white/5' }}"
                                    >
                                        <div class="flex items-start justify-between gap-3">
                                            <div class="min-w-0">
                                                <div class="truncate text-sm font-semibold text-gray-950 dark:text-white">{{ $snapshot['name'] }}</div>
                                                <div class="mt-1 truncate text-xs text-gray-500 dark:text-gray-400">{{ $snapshot['image'] }}</div>
                                            </div>
                                            <span class="shrink-0 rounded-full px-2 py-1 text-[11px] font-medium {{ $snapshot['state'] === 'running'
                                                ? 'bg-emerald-100 text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-300'
                                                : 'bg-amber-100 text-amber-700 dark:bg-amber-500/15 dark:text-amber-300' }}">
                                                {{ $snapshot['state'] }}
                                            </span>
                                        </div>
                                        <div class="mt-2 text-xs text-gray-600 dark:text-gray-400">{{ $snapshot['status_text'] }}</div>
                                    </button>
                                @endforeach
                            </div>
                        </section>

                        <section class="rounded-xl bg-gray-950 p-0 shadow-sm ring-1 ring-black/10">
                            <div class="border-b border-white/10 px-4 py-4 sm:flex sm:items-start sm:justify-between">
                                <div>
                                    <div class="text-sm font-semibold text-white">
                                        {{ $selectedContainer !== null ? $selectedContainer['name'] : 'No container selected' }}
                                    </div>
                                    @if ($selectedContainer !== null)
                                        <div class="mt-1 text-xs text-white/60">{{ $selectedContainer['image'] }} · {{ $selectedContainer['status_text'] }}</div>
                                    @endif
                                </div>

                                <button
                                    type="button"
                                    wire:click="loadLogs"
                                    class="mt-3 inline-flex items-center justify-center rounded-lg bg-white px-3 py-2 text-xs font-medium text-gray-950 transition hover:bg-gray-200 sm:mt-0"
                                >
                                    Refresh Logs
                                </button>
                            </div>

                            <div class="border-b border-white/10 px-4 py-3 text-xs text-white/60">
                                Showing at most {{ $this->getTailLimit() }} lines and {{ $this->getOutputByteLimit() }} bytes.
                            </div>

                            @if ($logOutput === null && ! filled($logError))
                                <div class="px-4 py-10 text-sm text-white/60">
                                    Select a container to view its latest logs.
                                </div>
                            @elseif ($logOutput === '')
                                <div class="px-4 py-10 text-sm text-white/60">
                                    No recent log output was returned within the current limits.
                                </div>
                            @else
                                <pre class="overflow-x-auto p-4 text-xs leading-6 text-gray-100">{{ $logOutput }}</pre>
                            @endif
                        </section>
                    </div>
                @endif
            </div>
        </section>

        @if (filled($logError))
            <section class="rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-800 dark:border-red-900/60 dark:bg-red-950/30 dark:text-red-200">
                {{ $logError }}
            </section>
        @endif
    </div>
</x-filament-panels::page>