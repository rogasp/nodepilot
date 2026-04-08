<x-filament-panels::page>
    @php($table = $this->getAuditLogTable())

    <div class="space-y-6" x-data="{ detailsOpen: $wire.entangle('isActionDetailsModalOpen'), filtersOpen: false }">
        @switch($this->activePollingInterval())
            @case('2s')
                <div class="hidden" wire:poll.2s="refreshAuditLog"></div>
                @break
            @case('5s')
                <div class="hidden" wire:poll.5s="refreshAuditLog"></div>
                @break
            @case('10s')
                <div class="hidden" wire:poll.10s="refreshAuditLog"></div>
                @break
            @case('20s')
                <div class="hidden" wire:poll.20s="refreshAuditLog"></div>
                @break
            @case('60s')
                <div class="hidden" wire:poll.60s="refreshAuditLog"></div>
                @break
        @endswitch

        <section class="rounded-2xl border border-gray-200 bg-white p-6 shadow-sm dark:border-white/10 dark:bg-gray-900">
            <div class="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
                <div>
                    <h2 class="text-lg font-semibold text-gray-950 dark:text-white">Global Action History</h2>
                    <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">Inspect audit entries across all servers from one place.</p>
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
                                <select wire:model.live="refreshInterval" class="min-h-11 rounded-xl border border-gray-200 bg-white px-4 py-2 text-sm font-medium text-gray-700 transition dark:border-white/10 dark:bg-gray-900 dark:text-gray-200">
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

                            <button type="button" wire:click="refreshAuditLog" class="inline-flex min-h-11 items-center justify-center rounded-xl border border-gray-200 bg-white px-4 py-2 text-sm font-medium text-gray-700 transition hover:bg-gray-100 dark:border-white/10 dark:bg-gray-900 dark:text-gray-200 dark:hover:bg-white/10">Refresh Now</button>
                        </div>
                    </div>

                    <div class="grid w-full grid-cols-2 gap-2 sm:w-56">
                        <button type="button" x-on:click="filtersOpen = ! filtersOpen" class="inline-flex min-h-11 w-full items-center justify-center rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm font-medium text-gray-700 transition hover:bg-gray-100 dark:border-white/10 dark:bg-gray-950 dark:text-gray-200 dark:hover:bg-white/10">
                            <span x-text="filtersOpen ? 'Hide Filters' : 'Show Filters'"></span>
                        </button>

                        <button type="button" wire:click="resetFilters" class="inline-flex min-h-11 w-full items-center justify-center rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm font-medium text-gray-700 transition hover:bg-gray-100 dark:border-white/10 dark:bg-gray-950 dark:text-gray-200 dark:hover:bg-white/10">Reset</button>
                    </div>
                </div>
            </div>

            <div x-show="filtersOpen" x-collapse class="mt-4 grid gap-3 md:grid-cols-2 xl:grid-cols-5">
                <label class="space-y-2">
                    <span class="text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">Server</span>
                    <select wire:model.live="serverFilter" class="w-full rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm text-gray-700 dark:border-white/10 dark:bg-gray-950 dark:text-gray-200">
                        <option value="">All servers</option>
                        @foreach ($this->serverOptions() as $value => $label)
                            <option value="{{ $value }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </label>

                <label class="space-y-2">
                    <span class="text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">Action</span>
                    <select wire:model.live="actionFilter" class="w-full rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm text-gray-700 dark:border-white/10 dark:bg-gray-950 dark:text-gray-200">
                        <option value="">All actions</option>
                        @foreach ($this->actionOptions() as $value => $label)
                            <option value="{{ $value }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </label>

                <label class="space-y-2">
                    <span class="text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">Target</span>
                    <input wire:model.live.debounce.300ms="targetFilter" type="text" placeholder="Search target" class="w-full rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm text-gray-700 placeholder:text-gray-400 dark:border-white/10 dark:bg-gray-950 dark:text-gray-200 dark:placeholder:text-gray-500" />
                </label>

                <label class="space-y-2">
                    <span class="text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">Status</span>
                    <select wire:model.live="statusFilter" class="w-full rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm text-gray-700 dark:border-white/10 dark:bg-gray-950 dark:text-gray-200">
                        <option value="">All statuses</option>
                        @foreach ($this->statusOptions() as $value => $label)
                            <option value="{{ $value }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </label>

                <label class="space-y-2">
                    <span class="text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">Actor</span>
                    <select wire:model.live="actorFilter" class="w-full rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm text-gray-700 dark:border-white/10 dark:bg-gray-950 dark:text-gray-200">
                        <option value="">All actors</option>
                        @foreach ($this->actorOptions() as $value => $label)
                            <option value="{{ $value }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
            </div>
        </section>

        @if ($table['rows'] === [])
            <div class="rounded-xl border border-dashed border-gray-300 p-6 text-sm text-gray-600 dark:border-white/10 dark:text-gray-400">
                No audit entries match the current filters.
            </div>
        @else
            <div class="rounded-2xl border border-gray-200 bg-white shadow-sm dark:border-white/10 dark:bg-gray-900">
                <div class="overflow-x-auto rounded-2xl">
                    <table class="min-w-full divide-y divide-gray-200 dark:divide-white/10">
                        <thead class="bg-gray-50 dark:bg-white/5">
                            <tr>
                                @foreach ($this->sortableColumns() as $column => $label)
                                    <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">
                                        <button type="button" wire:click="sortBy('{{ $column }}')" class="inline-flex items-center gap-2 transition hover:text-gray-900 dark:hover:text-white">
                                            <span>{{ $label }}</span>
                                            @if ($this->sortColumn === $column)
                                                <span>{{ $this->sortDirection === 'asc' ? '↑' : '↓' }}</span>
                                            @endif
                                        </button>
                                    </th>
                                @endforeach
                                <th class="px-4 py-3 text-right text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400"><span class="sr-only">Menu</span></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200 bg-white dark:divide-white/10 dark:bg-gray-900">
                            @foreach ($table['rows'] as $action)
                                <tr wire:key="audit-log-row-{{ $action['id'] }}" class="align-top">
                                    <td class="px-4 py-3 text-sm font-semibold text-gray-950 dark:text-white">{{ $action['server_name'] }}</td>
                                    <td class="px-4 py-3 text-sm font-semibold text-gray-950 dark:text-white">{{ $action['action_label'] }}</td>
                                    <td class="px-4 py-3">
                                        <div class="flex flex-col items-start gap-1">
                                            <span class="rounded-full px-2.5 py-1 text-xs font-semibold {{ match ($action['status_color']) {
                                                'success' => 'bg-emerald-100 text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-300',
                                                'danger' => 'bg-rose-100 text-rose-700 dark:bg-rose-500/15 dark:text-rose-300',
                                                'info' => 'bg-sky-100 text-sky-700 dark:bg-sky-500/15 dark:text-sky-300',
                                                default => 'bg-gray-100 text-gray-700 dark:bg-white/5 dark:text-gray-300',
                                            } }}">{{ $action['status_label'] }}</span>
                                            @if ($action['has_details'])
                                                <span class="text-xs text-gray-500 dark:text-gray-400">Details available</span>
                                            @endif
                                        </div>
                                    </td>
                                    <td class="px-4 py-3 text-sm text-gray-700 dark:text-gray-300">
                                        <div class="font-medium text-gray-900 dark:text-white">{{ $action['target'] }}</div>
                                        <div class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ $action['target_type'] }}</div>
                                    </td>
                                    <td class="px-4 py-3 text-sm text-gray-700 dark:text-gray-300">{{ $action['actor'] }}</td>
                                    <td class="px-4 py-3 text-sm text-gray-700 dark:text-gray-300">{{ $action['started_at'] }}</td>
                                    <td class="px-4 py-3 text-sm text-gray-700 dark:text-gray-300">{{ $action['duration'] }}</td>
                                    <td class="px-4 py-3 text-right">
                                        <button type="button" wire:click="openActionDetails({{ $action['id'] }})" class="inline-flex min-h-10 items-center justify-center rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm font-medium text-gray-700 transition hover:bg-gray-100 dark:border-white/10 dark:bg-gray-950 dark:text-gray-200 dark:hover:bg-white/10">View</button>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="flex flex-col gap-3 text-sm text-gray-600 dark:text-gray-400 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    Showing {{ $table['from'] }}-{{ $table['to'] }} of {{ $table['total'] }} action{{ $table['total'] === 1 ? '' : 's' }}
                </div>
                <div class="flex flex-col gap-2 sm:flex-row sm:items-center">
                    <label class="flex items-center gap-2">
                        <span class="text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">Rows</span>
                        <select wire:model.live="perPage" class="rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm text-gray-700 dark:border-white/10 dark:bg-gray-950 dark:text-gray-200">
                            @foreach ($this->perPageOptions() as $value => $label)
                                <option value="{{ $value }}">{{ $label }}</option>
                            @endforeach
                        </select>
                    </label>

                    <div class="flex items-center gap-2">
                    <button type="button" wire:click="previousPage" @disabled(! $table['has_previous_page']) class="inline-flex min-h-10 items-center justify-center rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm font-medium text-gray-700 transition hover:bg-gray-100 disabled:cursor-not-allowed disabled:opacity-50 dark:border-white/10 dark:bg-gray-950 dark:text-gray-200 dark:hover:bg-white/10">Previous</button>
                    <span>Page {{ $table['current_page'] }} of {{ $table['last_page'] }}</span>
                    <button type="button" wire:click="nextPage" @disabled(! $table['has_next_page']) class="inline-flex min-h-10 items-center justify-center rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm font-medium text-gray-700 transition hover:bg-gray-100 disabled:cursor-not-allowed disabled:opacity-50 dark:border-white/10 dark:bg-gray-950 dark:text-gray-200 dark:hover:bg-white/10">Next</button>
                    </div>
                </div>
            </div>
        @endif

        <div x-show="detailsOpen" x-cloak class="fixed inset-0 z-[120] flex items-center justify-center p-4">
            <div x-on:click="detailsOpen = false; $wire.closeActionDetails()" class="absolute inset-0 bg-gray-950/50 backdrop-blur-sm"></div>

            <div class="relative z-[121] flex h-[calc(100vh-3rem)] w-full max-w-4xl flex-col overflow-hidden rounded-3xl border border-gray-200 bg-white shadow-2xl dark:border-white/10 dark:bg-gray-900">
                <div class="flex items-start justify-between gap-4 border-b border-gray-200 px-6 py-5 dark:border-white/10">
                    <div>
                        <h3 class="text-lg font-semibold text-gray-950 dark:text-white">{{ $this->selectedAction['action_label'] ?? 'Action Details' }}</h3>
                        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ $this->selectedAction['server_name'] ?? 'Selected action' }}</p>
                    </div>

                    <button type="button" x-on:click="detailsOpen = false; $wire.closeActionDetails()" class="inline-flex h-10 w-10 items-center justify-center rounded-full border border-gray-200 text-gray-500 transition hover:bg-gray-50 hover:text-gray-700 dark:border-white/10 dark:text-gray-400 dark:hover:bg-white/5 dark:hover:text-white" aria-label="Close action details">
                        <svg class="h-5 w-5" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                            <path fill-rule="evenodd" d="M4.22 4.22a.75.75 0 0 1 1.06 0L10 8.94l4.72-4.72a.75.75 0 1 1 1.06 1.06L11.06 10l4.72 4.72a.75.75 0 1 1-1.06 1.06L10 11.06l-4.72 4.72a.75.75 0 0 1-1.06-1.06L8.94 10 4.22 5.28a.75.75 0 0 1 0-1.06Z" clip-rule="evenodd" />
                        </svg>
                    </button>
                </div>

                <div class="min-h-0 flex-1 overflow-y-auto overflow-x-hidden px-6 py-5">
                    @if ($this->selectedAction)
                        <div class="space-y-5">
                            <div class="flex flex-wrap items-center gap-3">
                                <span class="rounded-full px-2.5 py-1 text-xs font-semibold {{ match ($this->selectedAction['status_color']) {
                                    'success' => 'bg-emerald-100 text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-300',
                                    'danger' => 'bg-rose-100 text-rose-700 dark:bg-rose-500/15 dark:text-rose-300',
                                    'info' => 'bg-sky-100 text-sky-700 dark:bg-sky-500/15 dark:text-sky-300',
                                    default => 'bg-gray-100 text-gray-700 dark:bg-white/5 dark:text-gray-300',
                                } }}">{{ $this->selectedAction['status_label'] }}</span>

                                @if ($this->selectedAction['server_url'])
                                    <a href="{{ $this->selectedAction['server_url'] }}" class="text-sm font-medium text-sky-700 hover:text-sky-800 dark:text-sky-300 dark:hover:text-sky-200">Open server</a>
                                @endif
                            </div>

                            <div class="grid gap-4 sm:grid-cols-2">
                                <div class="rounded-xl bg-gray-50 p-4 dark:bg-white/5">
                                    <div class="text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">Target</div>
                                    <div class="mt-2 text-sm font-semibold text-gray-950 dark:text-white">{{ $this->selectedAction['target'] }}</div>
                                    <div class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ $this->selectedAction['target_type'] }}</div>
                                </div>
                                <div class="rounded-xl bg-gray-50 p-4 dark:bg-white/5">
                                    <div class="text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">Actor</div>
                                    <div class="mt-2 text-sm font-semibold text-gray-950 dark:text-white">{{ $this->selectedAction['actor'] }}</div>
                                </div>
                                <div class="rounded-xl bg-gray-50 p-4 dark:bg-white/5">
                                    <div class="text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">Started</div>
                                    <div class="mt-2 text-sm font-semibold text-gray-950 dark:text-white">{{ $this->selectedAction['started_at'] }}</div>
                                </div>
                                <div class="rounded-xl bg-gray-50 p-4 dark:bg-white/5">
                                    <div class="text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">Finished</div>
                                    <div class="mt-2 text-sm font-semibold text-gray-950 dark:text-white">{{ $this->selectedAction['finished_at'] }}</div>
                                    <div class="mt-1 text-xs text-gray-500 dark:text-gray-400">Duration: {{ $this->selectedAction['duration'] }}</div>
                                </div>
                            </div>

                            @if ($this->selectedAction['error_detail'])
                                <div class="rounded-2xl border border-rose-200 bg-rose-50 px-4 py-4 dark:border-rose-500/20 dark:bg-rose-500/10">
                                    <div class="text-xs font-medium uppercase tracking-[0.16em] text-rose-700 dark:text-rose-300">Error</div>
                                    @if ($this->selectedAction['error_detail']['type'] === 'sections')
                                        <div class="mt-3 overflow-hidden rounded-xl border border-rose-200/60 bg-white/70 dark:border-rose-500/20 dark:bg-rose-950/20">
                                            <div class="overflow-x-auto">
                                                <table class="min-w-full divide-y divide-rose-200/60 dark:divide-rose-500/20">
                                                    <tbody class="divide-y divide-rose-200/60 dark:divide-rose-500/20">
                                                        @foreach ($this->selectedAction['error_detail']['sections'] as $section)
                                                            <tr>
                                                                <td class="w-44 px-4 py-3 align-top text-xs font-medium uppercase tracking-[0.16em] text-rose-700 dark:text-rose-300">{{ $section['label'] }}</td>
                                                                <td class="px-4 py-3 text-sm text-rose-900 dark:text-rose-100">
                                                                    <div class="max-h-72 overflow-auto rounded-lg bg-white/60 p-3 dark:bg-rose-950/20">
                                                                        <pre class="min-w-max whitespace-pre font-mono text-[13px] leading-6">{{ $section['content'] }}</pre>
                                                                    </div>
                                                                </td>
                                                            </tr>
                                                        @endforeach
                                                    </tbody>
                                                </table>
                                            </div>
                                        </div>
                                    @else
                                        <div class="mt-3 max-h-72 overflow-auto rounded-xl border border-rose-200/60 bg-white/70 p-3 dark:border-rose-500/20 dark:bg-rose-950/20">
                                            <pre class="min-w-max whitespace-pre font-mono text-[13px] leading-6 text-rose-900 dark:text-rose-100">{{ $this->selectedAction['error_detail']['content'] }}</pre>
                                        </div>
                                    @endif
                                </div>
                            @endif

                            @if ($this->selectedAction['output_detail'])
                                <div class="rounded-2xl border border-gray-200 bg-gray-50 px-4 py-4 dark:border-white/10 dark:bg-gray-950">
                                    <div class="text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">Output</div>
                                    @if ($this->selectedAction['output_detail']['type'] === 'sections')
                                        <div class="mt-3 overflow-hidden rounded-xl border border-gray-200 bg-white dark:border-white/10 dark:bg-gray-900">
                                            <div class="overflow-x-auto">
                                                <table class="min-w-full divide-y divide-gray-200 dark:divide-white/10">
                                                    <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                                                        @foreach ($this->selectedAction['output_detail']['sections'] as $section)
                                                            <tr>
                                                                <td class="w-44 px-4 py-3 align-top text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">{{ $section['label'] }}</td>
                                                                <td class="px-4 py-3 text-sm text-gray-900 dark:text-gray-100">
                                                                    <div class="max-h-72 overflow-auto rounded-lg bg-gray-50 p-3 dark:bg-gray-950">
                                                                        <pre class="min-w-max whitespace-pre font-mono text-[13px] leading-6">{{ $section['content'] }}</pre>
                                                                    </div>
                                                                </td>
                                                            </tr>
                                                        @endforeach
                                                    </tbody>
                                                </table>
                                            </div>
                                        </div>
                                    @else
                                        <div class="mt-3 max-h-72 overflow-auto rounded-xl border border-gray-200 bg-white p-3 dark:border-white/10 dark:bg-gray-900">
                                            <pre class="min-w-max whitespace-pre font-mono text-[13px] leading-6 text-gray-900 dark:text-gray-100">{{ $this->selectedAction['output_detail']['content'] }}</pre>
                                        </div>
                                    @endif
                                </div>
                            @endif
                        </div>
                    @endif
                </div>

                <div class="shrink-0 border-t border-gray-200 px-6 py-4 dark:border-white/10">
                    <div class="flex flex-wrap justify-end gap-3">
                        @if (($this->selectedAction['server_url'] ?? null) !== null)
                            <a href="{{ $this->selectedAction['server_url'] }}" class="inline-flex min-h-11 items-center justify-center rounded-xl border border-sky-300 bg-white px-4 py-2 text-sm font-medium text-sky-700 transition hover:bg-sky-50 dark:border-sky-500/20 dark:bg-sky-500/10 dark:text-sky-200 dark:hover:bg-sky-500/20">Open Server</a>
                        @endif

                        <button type="button" x-on:click="detailsOpen = false; $wire.closeActionDetails()" class="inline-flex min-h-11 items-center justify-center rounded-xl border border-gray-200 bg-white px-4 py-2 text-sm font-medium text-gray-700 transition hover:bg-gray-50 dark:border-white/10 dark:bg-white/5 dark:text-gray-200 dark:hover:bg-white/10">Close</button>
                    </div>
                </div>
            </div>
        </div>
    </div>
</x-filament-panels::page>