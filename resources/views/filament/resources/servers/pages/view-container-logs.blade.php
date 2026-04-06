<x-filament-panels::page>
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
                    <form wire:submit="loadLogs" class="grid gap-4 md:grid-cols-[minmax(0,1fr)_auto] md:items-end">
                        <div>
                            <label for="container-log-target" class="mb-2 block text-sm font-medium text-gray-950 dark:text-white">Container</label>
                            <select
                                id="container-log-target"
                                wire:model="selectedContainerSnapshotId"
                                class="block w-full rounded-lg border-0 bg-white px-3 py-2 text-sm text-gray-950 ring-1 ring-inset ring-gray-300 focus:ring-2 focus:ring-inset focus:ring-primary-600 dark:bg-white/5 dark:text-white dark:ring-white/10 dark:focus:ring-primary-500"
                            >
                                @foreach ($this->getContainerOptions() as $snapshotId => $label)
                                    <option value="{{ $snapshotId }}">{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>

                        <div>
                            <button
                                type="submit"
                                class="inline-flex items-center justify-center rounded-lg bg-gray-950 px-4 py-2 text-sm font-medium text-white transition hover:bg-gray-800 dark:bg-white dark:text-gray-950 dark:hover:bg-gray-200"
                            >
                                Load Logs
                            </button>
                        </div>
                    </form>
                @endif
            </div>
        </section>

        @if (filled($logError))
            <section class="rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-800 dark:border-red-900/60 dark:bg-red-950/30 dark:text-red-200">
                {{ $logError }}
            </section>
        @endif

        @if ($logOutput !== null)
            <section class="rounded-xl bg-gray-950 p-0 shadow-sm ring-1 ring-black/10">
                <div class="border-b border-white/10 px-4 py-3 text-sm font-medium text-white/80">
                    {{ $selectedContainerName !== null ? "Recent logs for {$selectedContainerName}" : 'Recent logs' }}
                </div>
                <pre class="overflow-x-auto p-4 text-xs leading-6 text-gray-100">{{ $logOutput }}</pre>
            </section>
        @endif
    </div>
</x-filament-panels::page>