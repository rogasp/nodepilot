<x-filament-panels::page>
    @php($status = $this->getLatestStatusPanel())
    @php($runtimeMetadata = $this->getRuntimeMetadataItems())
    @php($runtimeTelemetryInstall = $this->getRuntimeTelemetryInstallPanel())
    @php($containers = $this->getDockerContainers())
    @php($projects = $this->getDockerProjects())
    @php($actionHistory = $this->getActionHistoryTable())
    @php($hideLiveStatePanels = $this->hidesLiveStatePanels())

    <div
        wire:poll.visible.{{ $this->liveRefreshInterval() }}="refreshLiveData"
        class="space-y-6"
        x-data="{
            tab: $wire.entangle('activeTab'),
            logModalOpen: $wire.entangle('isContainerLogsModalOpen'),
            historyModalOpen: $wire.entangle('isActionHistoryModalOpen'),
            composeModalOpen: $wire.entangle('isComposeProjectModalOpen'),
            historyLogFollowTail: true,
            historyLogBottomThreshold: 24,
            updateHistoryLogFollowState(element) {
                const distanceFromBottom = element.scrollHeight - element.scrollTop - element.clientHeight;
                this.historyLogFollowTail = distanceFromBottom <= this.historyLogBottomThreshold;
            },
            scrollHistoryLogsToBottom() {
                this.$nextTick(() => {
                    if (!this.historyLogFollowTail) {
                        return;
                    }

                    this.$root.querySelectorAll('[data-history-log]').forEach((element) => {
                        element.scrollTop = element.scrollHeight;
                    });
                });
            },
            initHistoryLogAutoScroll() {
                this.$watch('historyModalOpen', (open) => {
                    if (open) {
                        this.historyLogFollowTail = true;
                        this.scrollHistoryLogsToBottom();
                    }
                });

                const observer = new MutationObserver(() => {
                    if (this.historyModalOpen) {
                        this.scrollHistoryLogsToBottom();
                    }
                });

                observer.observe(this.$root, {
                    childList: true,
                    subtree: true,
                    characterData: true,
                });
            },
        }"
        x-init="initHistoryLogAutoScroll()"
    >
        <div class="grid gap-6 lg:grid-cols-2">
            <section class="rounded-2xl border border-gray-200 bg-white p-6 shadow-sm dark:border-white/10 dark:bg-gray-900">
                <div class="mb-5 flex items-start justify-between gap-4">
                    <div>
                        <h2 class="text-lg font-semibold text-gray-950 dark:text-white">Inventory</h2>
                        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">Stable server inventory and connection details.</p>
                    </div>
                    <div class="rounded-full bg-gray-100 px-3 py-1 text-xs font-medium text-gray-600 dark:bg-white/5 dark:text-gray-300">
                        {{ $this->getRecord()->name }}
                    </div>
                </div>

                <dl class="grid gap-x-6 gap-y-5 sm:grid-cols-2">
                    @foreach ($this->getInventoryItems() as $item)
                        <div
                            class="relative"
                            @if (($item['copyable'] ?? false) === true)
                                x-data="{
                                    hovering: false,
                                    copied: false,
                                    copyFailed: false,
                                    currentLabel() {
                                        if (this.copyFailed) {
                                            return 'Copy failed'
                                        }

                                        if (this.copied) {
                                            return 'Copied'
                                        }

                                        return 'Copy'
                                    },
                                    currentClasses() {
                                        if (this.copyFailed) {
                                            return 'bg-rose-500 text-white'
                                        }

                                        if (this.copied) {
                                            return 'bg-emerald-500 text-white'
                                        }

                                        return 'bg-gray-950 text-white dark:bg-white dark:text-gray-950'
                                    },
                                    showCopiedState() {
                                        this.copyFailed = false
                                        this.copied = true
                                        setTimeout(() => this.copied = false, 1000)
                                    },
                                    showCopyFailedState() {
                                        this.copied = false
                                        this.copyFailed = true
                                        setTimeout(() => this.copyFailed = false, 1400)
                                    },
                                    fallbackCopy(value) {
                                        const textarea = document.createElement('textarea')
                                        textarea.value = value
                                        textarea.setAttribute('readonly', '')
                                        textarea.style.position = 'absolute'
                                        textarea.style.left = '-9999px'
                                        document.body.appendChild(textarea)
                                        textarea.select()

                                        try {
                                            const succeeded = document.execCommand('copy')

                                            if (succeeded) {
                                                this.showCopiedState()
                                            } else {
                                                this.showCopyFailedState()
                                            }
                                        } catch (_) {
                                            this.showCopyFailedState()
                                        } finally {
                                            document.body.removeChild(textarea)
                                        }
                                    },
                                    copy(value) {
                                        if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
                                            navigator.clipboard.writeText(value)
                                                .then(() => this.showCopiedState())
                                                .catch(() => this.fallbackCopy(value))

                                            return
                                        }

                                        this.fallbackCopy(value)
                                    }
                                }"
                                x-on:mouseenter="hovering = true"
                                x-on:mouseleave="hovering = false"
                            @endif
                        >
                            <dt class="text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">{{ $item['label'] }}</dt>
                            <dd
                                @if (($item['copyable'] ?? false) === true)
                                    role="button"
                                    tabindex="0"
                                    x-on:click="copy(@js($item['value']))"
                                    x-on:keydown.enter.prevent="copy(@js($item['value']))"
                                    x-on:keydown.space.prevent="copy(@js($item['value']))"
                                    class="mt-2 min-w-0 cursor-copy break-all rounded-lg px-2 py-1 pr-16 text-sm font-medium text-gray-950 transition hover:bg-gray-100 focus:bg-gray-100 focus:outline-none dark:text-white dark:hover:bg-white/5 dark:focus:bg-white/5"
                                @else
                                    class="mt-2 min-w-0 break-all text-sm font-medium text-gray-950 dark:text-white"
                                @endif
                            >{{ $item['value'] }}</dd>

                            @if (($item['copyable'] ?? false) === true)
                                <div class="pointer-events-none absolute right-0 top-5">
                                    <div
                                        x-show="hovering || copied || copyFailed"
                                        x-cloak
                                        x-text="currentLabel()"
                                        x-bind:class="currentClasses()"
                                        class="rounded-md px-2.5 py-1 text-xs font-semibold shadow-lg"
                                    ></div>
                                </div>
                            @endif

                            @if (filled($item['hint'] ?? null))
                                <p class="mt-2 text-xs leading-5 text-gray-500 dark:text-gray-400">{{ $item['hint'] }}</p>
                            @endif
                        </div>
                    @endforeach
                </dl>
            </section>

            <section class="rounded-2xl border border-gray-200 bg-white p-6 shadow-sm dark:border-white/10 dark:bg-gray-900">
                <div class="mb-5 flex items-start justify-between gap-4">
                    <div>
                        <h2 class="text-lg font-semibold text-gray-950 dark:text-white">{{ $hideLiveStatePanels ? 'Deleted at Provider' : 'Latest Status' }}</h2>
                        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
                            {{ $hideLiveStatePanels
                                ? 'This server no longer exists at the provider. Provider metadata, runtime telemetry, and collected runtime snapshots have been cleared.'
                                : 'Last collected runtime snapshot with quick health context.' }}
                        </p>
                    </div>
                    @if (! $hideLiveStatePanels)
                        <span class="rounded-full px-3 py-1 text-xs font-semibold {{ match ($status['freshness_color']) {
                            'success' => 'bg-emerald-100 text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-300',
                            'warning' => 'bg-amber-100 text-amber-700 dark:bg-amber-500/15 dark:text-amber-300',
                            default => 'bg-gray-100 text-gray-700 dark:bg-white/5 dark:text-gray-300',
                        } }}">
                            {{ $status['freshness_label'] }}
                        </span>
                    @endif
                </div>

                @if ($hideLiveStatePanels)
                    <div class="rounded-xl border border-dashed border-rose-200 bg-rose-50/70 p-5 text-sm text-rose-800 dark:border-rose-500/20 dark:bg-rose-500/10 dark:text-rose-200">
                        Nodepilot has marked this server as deleted at the provider. Only inventory history and action history remain available until you remove the local record.
                    </div>
                @else
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div class="rounded-xl bg-gray-50 p-4 dark:bg-white/5">
                            <div class="text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">Operating system</div>
                            <div class="mt-2 text-sm font-semibold text-gray-950 dark:text-white">{{ $status['os_name'] }}</div>
                            <div class="mt-2 text-xs text-gray-600 dark:text-gray-400">Kernel: {{ $status['kernel_version'] }}</div>
                        </div>

                        <div class="rounded-xl bg-gray-50 p-4 dark:bg-white/5">
                            <div class="text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">Last contact</div>
                            <div class="mt-2 text-sm font-semibold text-gray-950 dark:text-white">{{ $status['last_contact'] }}</div>
                            <div class="mt-2 text-xs text-gray-600 dark:text-gray-400">Uptime: {{ $status['uptime'] }}</div>
                        </div>

                        <div class="rounded-xl bg-gray-50 p-4 dark:bg-white/5">
                            <div class="flex items-center justify-between gap-3">
                                <div class="text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">{{ $status['memory']['label'] }}</div>
                                <div class="text-xs font-semibold text-gray-700 dark:text-gray-300">{{ $status['memory']['percent'] }}%</div>
                            </div>
                            <div class="mt-3 h-2 overflow-hidden rounded-full bg-gray-200 dark:bg-white/10">
                                <div class="h-full rounded-full bg-sky-500" style="width: {{ $status['memory']['percent'] }}%"></div>
                            </div>
                            <div class="mt-3 text-sm font-semibold text-gray-950 dark:text-white">{{ $status['memory']['value'] }}</div>
                        </div>

                        <div class="rounded-xl bg-gray-50 p-4 dark:bg-white/5">
                            <div class="flex items-center justify-between gap-3">
                                <div class="text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">{{ $status['disk']['label'] }}</div>
                                <div class="text-xs font-semibold text-gray-700 dark:text-gray-300">{{ $status['disk']['percent'] }}%</div>
                            </div>
                            <div class="mt-3 h-2 overflow-hidden rounded-full bg-gray-200 dark:bg-white/10">
                                <div class="h-full rounded-full bg-amber-500" style="width: {{ $status['disk']['percent'] }}%"></div>
                            </div>
                            <div class="mt-3 text-sm font-semibold text-gray-950 dark:text-white">{{ $status['disk']['value'] }}</div>
                        </div>
                    </div>

                    <div class="mt-4 rounded-xl border border-dashed border-gray-200 p-4 dark:border-white/10">
                        <div class="text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">Load average</div>
                        <div class="mt-2 text-sm font-semibold text-gray-950 dark:text-white">{{ $status['load_average'] }}</div>
                    </div>
                @endif
            </section>
        </div>

        <section class="rounded-2xl border border-gray-200 bg-white shadow-sm dark:border-white/10 dark:bg-gray-900">
            <div class="border-b border-gray-200 px-4 py-3 dark:border-white/10">
                <div class="flex flex-wrap gap-2">
                    @if (! $hideLiveStatePanels)
                        <button type="button" x-on:click="tab = 'runtime'" x-bind:class="tab === 'runtime' ? 'bg-gray-950 text-white dark:bg-white dark:text-gray-950' : 'bg-gray-100 text-gray-700 dark:bg-white/5 dark:text-gray-300'" class="min-h-11 rounded-full px-4 py-2.5 text-sm font-medium transition">Runtime Metadata</button>
                        <button type="button" x-on:click="tab = 'containers'" x-bind:class="tab === 'containers' ? 'bg-gray-950 text-white dark:bg-white dark:text-gray-950' : 'bg-gray-100 text-gray-700 dark:bg-white/5 dark:text-gray-300'" class="min-h-11 rounded-full px-4 py-2.5 text-sm font-medium transition">Docker Containers</button>
                        <button type="button" x-on:click="tab = 'compose'" x-bind:class="tab === 'compose' ? 'bg-gray-950 text-white dark:bg-white dark:text-gray-950' : 'bg-gray-100 text-gray-700 dark:bg-white/5 dark:text-gray-300'" class="min-h-11 rounded-full px-4 py-2.5 text-sm font-medium transition">Compose Projects</button>
                    @endif
                    <button type="button" x-on:click="tab = 'history'" x-bind:class="tab === 'history' ? 'bg-gray-950 text-white dark:bg-white dark:text-gray-950' : 'bg-gray-100 text-gray-700 dark:bg-white/5 dark:text-gray-300'" class="min-h-11 rounded-full px-4 py-2.5 text-sm font-medium transition">Action History</button>
                    <button type="button" x-on:click="tab = 'notes'" x-bind:class="tab === 'notes' ? 'bg-gray-950 text-white dark:bg-white dark:text-gray-950' : 'bg-gray-100 text-gray-700 dark:bg-white/5 dark:text-gray-300'" class="min-h-11 rounded-full px-4 py-2.5 text-sm font-medium transition">Notes</button>
                </div>
            </div>

            <div class="p-6">
                @if (! $hideLiveStatePanels)
                <div x-show="tab === 'runtime'" x-cloak>
                    <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                        @foreach ($runtimeMetadata as $item)
                            <div class="rounded-xl bg-gray-50 p-4 dark:bg-white/5">
                                <div class="text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">{{ $item['label'] }}</div>
                                <div class="mt-2 text-sm font-semibold text-gray-950 dark:text-white">{{ $item['value'] }}</div>
                            </div>
                        @endforeach
                    </div>

                    @if ($runtimeTelemetryInstall !== null)
                        <div class="mt-6 rounded-2xl border border-sky-200 bg-sky-50/70 p-5 dark:border-sky-500/20 dark:bg-sky-500/10" x-data="{ copied: false }">
                            <div class="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
                                <div>
                                    <h3 class="text-base font-semibold text-gray-950 dark:text-white">Install Push Agent</h3>
                                    <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">The agent targets {{ $runtimeTelemetryInstall['base_url'] }} through the dedicated runtime telemetry public URL setting and configures {{ $runtimeTelemetryInstall['service_name'] }}.</p>
                                    <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">Environment file: {{ $runtimeTelemetryInstall['env_path'] }}</p>
                                    <p class="mt-2 text-xs font-medium text-sky-700 dark:text-sky-300">{{ $runtimeTelemetryInstall['ssh_bootstrap_hint'] }}</p>
                                </div>

                                <button
                                    type="button"
                                    x-on:click="navigator.clipboard.writeText(@js($runtimeTelemetryInstall['repo_command'])); copied = true; setTimeout(() => copied = false, 1500)"
                                    class="inline-flex min-h-11 items-center justify-center rounded-full border border-sky-300 bg-white px-4 py-2 text-sm font-medium text-sky-700 transition hover:bg-sky-100 dark:border-sky-400/30 dark:bg-sky-500/10 dark:text-sky-200 dark:hover:bg-sky-500/20"
                                >
                                    <span x-show="! copied">Copy repo install command</span>
                                    <span x-show="copied" x-cloak>Copied</span>
                                </button>
                            </div>

                            <div class="mt-4 space-y-4">
                                <div>
                                    <div class="text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">Install Over SSH From The UI</div>
                                    <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">Click the <span class="font-semibold text-gray-950 dark:text-white">Install Push Agent</span> action above. Nodepilot will connect over SSH, upload the bundled files, and run the installer on the target server automatically.</p>
                                </div>

                                <div>
                                    <div class="text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">Install From A Local Repo Checkout On The Monitored Server</div>
                                    <pre class="mt-3 overflow-x-auto rounded-xl bg-gray-950 px-4 py-4 text-xs leading-6 text-gray-100"><code>{{ $runtimeTelemetryInstall['repo_command'] }}</code></pre>
                                </div>
                            </div>
                        </div>
                    @endif
                </div>
                @endif

                @if (! $hideLiveStatePanels)
                <div x-show="tab === 'containers'" x-cloak>
                    @if ($containers === [])
                        <div class="rounded-xl border border-dashed border-gray-300 p-6 text-sm text-gray-600 dark:border-white/10 dark:text-gray-400">
                            No known Docker containers are available yet. Run Test Connection to refresh the current container inventory.
                        </div>
                    @else
                        <div class="rounded-2xl border border-gray-200 dark:border-white/10">
                            <div class="border-b border-gray-200 bg-gray-50 px-4 py-3 text-sm text-gray-600 dark:border-white/10 dark:bg-white/5 dark:text-gray-400">
                                {{ count($containers) }} known container{{ count($containers) === 1 ? '' : 's' }}
                            </div>

                            <div class="overflow-visible">
                                <div class="overflow-x-auto rounded-b-2xl">
                                <table class="min-w-full divide-y divide-gray-200 dark:divide-white/10">
                                    <thead class="bg-white dark:bg-gray-900">
                                        <tr>
                                            <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">Container</th>
                                            <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">Image</th>
                                            <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">State</th>
                                            <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">Status</th>
                                            <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">Ports</th>
                                            <th class="px-4 py-3 text-right text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">
                                                <span class="sr-only">Menu</span>
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-gray-200 bg-white dark:divide-white/10 dark:bg-gray-900">
                                        @foreach ($containers as $container)
                                            <tr
                                                wire:key="container-row-{{ $container['id'] }}"
                                                x-data="{
                                                    open: false,
                                                    top: 0,
                                                    left: 0,
                                                    placement: 'up',
                                                    loading: false,
                                                    pendingOperation: null,
                                                    toggleMenu() {
                                                        if (this.loading) {
                                                            return;
                                                        }

                                                        if (this.open) {
                                                            this.open = false;
                                                            return;
                                                        }

                                                        const rect = this.$refs.button.getBoundingClientRect();
                                                        const estimatedMenuHeight = 172;
                                                        this.placement = rect.top > estimatedMenuHeight + 24 ? 'up' : 'down';
                                                        this.top = this.placement === 'up' ? rect.top - 8 : rect.bottom + 8;
                                                        this.left = rect.right;
                                                        this.open = true;
                                                    },
                                                    async runAction(operation) {
                                                        this.loading = true;
                                                        this.pendingOperation = operation;
                                                        this.open = false;

                                                        try {
                                                            await $wire.runContainerActionForSnapshot({{ $container['id'] }}, operation);
                                                        } finally {
                                                            this.loading = false;
                                                            this.pendingOperation = null;
                                                        }
                                                    },
                                                    progressLabel() {
                                                        if (this.pendingOperation === null) {
                                                            return '';
                                                        }

                                                        return `${this.pendingOperation.charAt(0).toUpperCase()}${this.pendingOperation.slice(1)}ing...`;
                                                    },
                                                }"
                                                class="align-top"
                                            >
                                                <td class="px-4 py-3 text-sm font-semibold text-gray-950 dark:text-white">{{ $container['name'] }}</td>
                                                <td class="px-4 py-3 text-sm text-gray-700 dark:text-gray-300">{{ $container['image'] }}</td>
                                                <td class="px-4 py-3">
                                                    <span class="rounded-full px-2.5 py-1 text-xs font-medium {{ $container['state'] === 'running'
                                                        ? 'bg-emerald-100 text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-300'
                                                        : 'bg-amber-100 text-amber-700 dark:bg-amber-500/15 dark:text-amber-300' }}">
                                                        {{ $container['state'] }}
                                                    </span>
                                                </td>
                                                <td class="px-4 py-3 text-sm text-gray-700 dark:text-gray-300">
                                                    <div x-show="! loading" x-cloak="false">
                                                        {{ $container['status_text'] }}
                                                    </div>

                                                    <div x-show="loading" x-cloak class="inline-flex items-center gap-2 text-xs font-medium text-sky-600 dark:text-sky-400">
                                                        <svg class="h-4 w-4 animate-spin" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                                                            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                                            <path class="opacity-90" fill="currentColor" d="M4 12a8 8 0 0 1 8-8v4a4 4 0 0 0-4 4H4z"></path>
                                                        </svg>
                                                        <span x-text="progressLabel()"></span>
                                                    </div>
                                                </td>
                                                <td class="px-4 py-3 text-sm text-gray-500 dark:text-gray-400">{{ $container['ports'] }}</td>
                                                <td class="px-4 py-3 text-right">
                                                    @can('manageActions', $this->getRecord())
                                                        <div x-on:keydown.escape.window="open = false" x-on:scroll.window="open = false" x-on:resize.window="open = false" class="inline-flex items-center text-left">
                                                            <div class="inline-block">
                                                            <button
                                                                x-ref="button"
                                                                type="button"
                                                                x-on:click="toggleMenu()"
                                                                x-bind:disabled="loading"
                                                                x-bind:class="loading ? 'cursor-wait opacity-60' : ''"
                                                                class="inline-flex h-9 w-9 items-center justify-center rounded-lg border border-gray-200 bg-white text-gray-700 transition hover:bg-gray-50 disabled:pointer-events-none dark:border-white/10 dark:bg-white/5 dark:text-gray-300 dark:hover:bg-white/10"
                                                                aria-label="Open container menu"
                                                            >
                                                                <span class="sr-only">Open container menu</span>
                                                                <svg class="h-4 w-4" viewBox="0 0 16 16" fill="currentColor" aria-hidden="true">
                                                                    <circle cx="8" cy="3" r="1.25" />
                                                                    <circle cx="8" cy="8" r="1.25" />
                                                                    <circle cx="8" cy="13" r="1.25" />
                                                                </svg>
                                                            </button>

                                                            <template x-teleport="body">
                                                                <div
                                                                    x-show="open"
                                                                    x-cloak
                                                                    x-on:click.outside="open = false"
                                                                    x-bind:style="placement === 'up'
                                                                        ? `top: ${top}px; left: ${left}px; transform: translate(-100%, -100%);`
                                                                        : `top: ${top}px; left: ${left}px; transform: translateX(-100%);`"
                                                                    class="fixed z-[100] w-36 overflow-hidden rounded-xl border border-gray-200 bg-white shadow-lg dark:border-white/10 dark:bg-gray-900"
                                                                >
                                                                    <button
                                                                        type="button"
                                                                        x-on:click="runAction('start')"
                                                                        @disabled(! $container['can_start'])
                                                                        class="block w-full px-3 py-2 text-left text-sm text-gray-700 transition hover:bg-gray-50 disabled:cursor-not-allowed disabled:bg-gray-50 disabled:text-gray-400 dark:text-gray-300 dark:hover:bg-white/5 dark:disabled:bg-white/5 dark:disabled:text-gray-500"
                                                                    >Start</button>
                                                                    <button
                                                                        type="button"
                                                                        x-on:click="runAction('stop')"
                                                                        @disabled(! $container['can_stop'])
                                                                        class="block w-full px-3 py-2 text-left text-sm text-gray-700 transition hover:bg-gray-50 disabled:cursor-not-allowed disabled:bg-gray-50 disabled:text-gray-400 dark:text-gray-300 dark:hover:bg-white/5 dark:disabled:bg-white/5 dark:disabled:text-gray-500"
                                                                    >Stop</button>
                                                                    <button type="button" x-on:click="runAction('restart')" class="block w-full px-3 py-2 text-left text-sm text-gray-700 transition hover:bg-gray-50 dark:text-gray-300 dark:hover:bg-white/5">Restart</button>
                                                                    <button type="button" x-on:click="open = false; $wire.openContainerLogsModal({{ $container['id'] }})" class="block w-full px-3 py-2 text-left text-sm text-gray-700 transition hover:bg-gray-50 dark:text-gray-300 dark:hover:bg-white/5">View Logs</button>
                                                                </div>
                                                            </template>
                                                            </div>
                                                        </div>
                                                    @endcan
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                                </div>
                            </div>
                        </div>
                    @endif
                </div>
                @endif

                @if (! $hideLiveStatePanels)
                <div x-show="tab === 'compose'" x-cloak>
                    @if ($projects === [])
                        <div class="rounded-xl border border-dashed border-gray-300 p-6 text-sm text-gray-600 dark:border-white/10 dark:text-gray-400">
                            No Docker Compose projects are registered for this server yet.
                        </div>
                    @else
                        <div class="rounded-2xl border border-gray-200 dark:border-white/10">
                            <div class="border-b border-gray-200 bg-gray-50 px-4 py-3 text-sm text-gray-600 dark:border-white/10 dark:bg-white/5 dark:text-gray-400">
                                {{ count($projects) }} registered project{{ count($projects) === 1 ? '' : 's' }}
                            </div>

                            <div class="overflow-x-auto rounded-b-2xl">
                                <table class="min-w-full divide-y divide-gray-200 dark:divide-white/10">
                                    <thead class="bg-white dark:bg-gray-900">
                                        <tr>
                                            <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">Project</th>
                                            <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">Managed</th>
                                            <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">Compose File</th>
                                            <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">Linked</th>
                                            <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">Last Deployed</th>
                                            <th class="px-4 py-3 text-right text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400"><span class="sr-only">Menu</span></th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-gray-200 bg-white dark:divide-white/10 dark:bg-gray-900">
                                        @foreach ($projects as $project)
                                            <tr
                                                wire:key="compose-project-row-{{ $project['id'] }}"
                                                x-data="{
                                                    open: false,
                                                    top: 0,
                                                    left: 0,
                                                    placement: 'down',
                                                    toggleMenu() {
                                                        if (this.open) {
                                                            this.open = false;
                                                            return;
                                                        }

                                                        const rect = this.$refs.button.getBoundingClientRect();
                                                        const estimatedMenuHeight = 56;
                                                        this.placement = window.innerHeight - rect.bottom > estimatedMenuHeight + 24 ? 'down' : 'up';
                                                        this.top = this.placement === 'up' ? rect.top - 8 : rect.bottom + 8;
                                                        this.left = rect.right;
                                                        this.open = true;
                                                    },
                                                }"
                                                class="align-top"
                                            >
                                                <td class="px-4 py-3 text-sm text-gray-700 dark:text-gray-300">
                                                    <div class="font-semibold text-gray-950 dark:text-white">{{ $project['name'] }}</div>
                                                    <div class="mt-1 truncate text-xs text-gray-500 dark:text-gray-400">{{ $project['path'] }}</div>
                                                </td>
                                                <td class="px-4 py-3">
                                                    <span class="rounded-full px-2.5 py-1 text-xs font-semibold {{ $project['managed_color'] === 'success'
                                                        ? 'bg-emerald-100 text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-300'
                                                        : 'bg-gray-100 text-gray-700 dark:bg-white/5 dark:text-gray-300' }}">{{ $project['managed_label'] }}</span>
                                                </td>
                                                <td class="px-4 py-3 text-sm text-gray-700 dark:text-gray-300">{{ $project['compose_file'] }}</td>
                                                <td class="px-4 py-3 text-sm text-gray-700 dark:text-gray-300">{{ $project['linked_count'] }}</td>
                                                <td class="px-4 py-3 text-sm text-gray-700 dark:text-gray-300">{{ $project['last_deployed_at'] }}</td>
                                                <td class="px-4 py-3 text-right">
                                                    <div x-on:keydown.escape.window="open = false" x-on:scroll.window="open = false" x-on:resize.window="open = false" class="inline-flex items-center text-left">
                                                        <button
                                                            x-ref="button"
                                                            type="button"
                                                            x-on:click="toggleMenu()"
                                                            class="inline-flex h-9 w-9 items-center justify-center rounded-lg border border-gray-200 bg-white text-gray-700 transition hover:bg-gray-50 dark:border-white/10 dark:bg-white/5 dark:text-gray-300 dark:hover:bg-white/10"
                                                            aria-label="Open compose project menu"
                                                        >
                                                            <span class="sr-only">Open compose project menu</span>
                                                            <svg class="h-4 w-4" viewBox="0 0 16 16" fill="currentColor" aria-hidden="true">
                                                                <circle cx="8" cy="3" r="1.25" />
                                                                <circle cx="8" cy="8" r="1.25" />
                                                                <circle cx="8" cy="13" r="1.25" />
                                                            </svg>
                                                        </button>

                                                        <template x-teleport="body">
                                                            <div
                                                                x-show="open"
                                                                x-cloak
                                                                x-on:click.outside="open = false"
                                                                x-bind:style="placement === 'up'
                                                                    ? `top: ${top}px; left: ${left}px; transform: translate(-100%, -100%);`
                                                                    : `top: ${top}px; left: ${left}px; transform: translateX(-100%);`"
                                                                class="fixed z-[100] w-32 overflow-hidden rounded-xl border border-gray-200 bg-white shadow-lg dark:border-white/10 dark:bg-gray-900"
                                                            >
                                                                <button
                                                                    type="button"
                                                                    x-on:click="open = false; composeModalOpen = true; $wire.openComposeProjectModal('{{ addslashes($project['name']) }}')"
                                                                    class="block w-full px-3 py-2 text-left text-sm text-gray-700 transition hover:bg-gray-50 dark:text-gray-300 dark:hover:bg-white/5"
                                                                >View</button>
                                                            </div>
                                                        </template>
                                                    </div>
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    @endif
                </div>
                @endif

                <div x-show="tab === 'history'" x-cloak x-data="{ filtersOpen: false }">
                    @if ($actionHistory['rows'] === [])
                        <div class="rounded-xl border border-dashed border-gray-300 p-6 text-sm text-gray-600 dark:border-white/10 dark:text-gray-400">
                            No server-scoped actions have been recorded yet.
                        </div>
                    @else
                        <div class="space-y-4">
                            <div class="rounded-2xl border border-gray-200 bg-gray-50/80 p-4 dark:border-white/10 dark:bg-white/5">
                                <div class="flex flex-col gap-3 lg:flex-row lg:items-end lg:justify-between">
                                    <label class="block lg:min-w-[22rem] lg:flex-1">
                                        <span class="mb-2 block text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">Search target</span>
                                        <input wire:model.live.debounce.300ms="actionHistoryTargetFilter" type="text" placeholder="Search target name" class="w-full rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm text-gray-700 placeholder:text-gray-400 dark:border-white/10 dark:bg-gray-900 dark:text-gray-200 dark:placeholder:text-gray-500" />
                                    </label>

                                    <div class="flex flex-wrap items-center gap-2 lg:justify-end">
                                        <button type="button" x-on:click="filtersOpen = ! filtersOpen" class="inline-flex min-h-11 items-center justify-center rounded-xl border border-gray-200 bg-white px-4 py-2 text-sm font-medium text-gray-700 transition hover:bg-gray-100 dark:border-white/10 dark:bg-gray-900 dark:text-gray-200 dark:hover:bg-white/10">
                                            <span x-text="filtersOpen ? 'Hide Filters' : 'Show Filters'"></span>
                                        </button>

                                        <label class="flex items-center gap-2">
                                            <span class="text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">Rows</span>
                                            <select wire:model.live="actionHistoryPerPage" class="rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm text-gray-700 dark:border-white/10 dark:bg-gray-900 dark:text-gray-200">
                                                @foreach ($this->actionHistoryPerPageOptions() as $value => $label)
                                                    <option value="{{ $value }}">{{ $label }}</option>
                                                @endforeach
                                            </select>
                                        </label>

                                        <button type="button" wire:click="resetActionHistoryFilters" class="inline-flex min-h-11 items-center justify-center rounded-xl border border-gray-200 bg-white px-4 py-2 text-sm font-medium text-gray-700 transition hover:bg-gray-100 dark:border-white/10 dark:bg-gray-900 dark:text-gray-200 dark:hover:bg-white/10">Reset</button>
                                    </div>
                                </div>

                                <div x-show="filtersOpen" x-collapse class="mt-4 grid gap-3 md:grid-cols-3">
                                    <label class="space-y-2">
                                        <span class="text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">Action</span>
                                        <select wire:model.live="actionHistoryActionFilter" class="w-full rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm text-gray-700 dark:border-white/10 dark:bg-gray-900 dark:text-gray-200">
                                            <option value="">All actions</option>
                                            @foreach ($this->actionHistoryActionOptions() as $value => $label)
                                                <option value="{{ $value }}">{{ $label }}</option>
                                            @endforeach
                                        </select>
                                    </label>

                                    <label class="space-y-2">
                                        <span class="text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">Status</span>
                                        <select wire:model.live="actionHistoryStatusFilter" class="w-full rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm text-gray-700 dark:border-white/10 dark:bg-gray-900 dark:text-gray-200">
                                            <option value="">All statuses</option>
                                            @foreach ($this->actionHistoryStatusOptions() as $value => $label)
                                                <option value="{{ $value }}">{{ $label }}</option>
                                            @endforeach
                                        </select>
                                    </label>

                                    <label class="space-y-2">
                                        <span class="text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">Actor</span>
                                        <select wire:model.live="actionHistoryActorFilter" class="w-full rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm text-gray-700 dark:border-white/10 dark:bg-gray-900 dark:text-gray-200">
                                            <option value="">All actors</option>
                                            @foreach ($this->actionHistoryActorOptions() as $value => $label)
                                                <option value="{{ $value }}">{{ $label }}</option>
                                            @endforeach
                                        </select>
                                    </label>
                                </div>
                            </div>

                        <div class="rounded-2xl border border-gray-200 dark:border-white/10">
                            <div class="overflow-x-auto rounded-2xl">
                                <table class="min-w-full divide-y divide-gray-200 dark:divide-white/10">
                                    <thead class="bg-gray-50 dark:bg-white/5">
                                        <tr>
                                            @foreach ($this->actionHistorySortableColumns() as $column => $label)
                                                <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">
                                                    <button type="button" wire:click="sortActionHistoryBy('{{ $column }}')" class="inline-flex items-center gap-2 transition hover:text-gray-900 dark:hover:text-white">
                                                        <span>{{ $label }}</span>
                                                        @if ($this->actionHistorySortColumn === $column)
                                                            <span>{{ $this->actionHistorySortDirection === 'asc' ? '↑' : '↓' }}</span>
                                                        @endif
                                                    </button>
                                                </th>
                                            @endforeach
                                            <th class="px-4 py-3 text-right text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400"><span class="sr-only">Menu</span></th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-gray-200 bg-white dark:divide-white/10 dark:bg-gray-900">
                                        @foreach ($actionHistory['rows'] as $action)
                                            <tr
                                                wire:key="action-history-{{ $action['id'] }}"
                                                x-data="{
                                                    open: false,
                                                    top: 0,
                                                    left: 0,
                                                    placement: 'down',
                                                    toggleMenu() {
                                                        if (this.open) {
                                                            this.open = false;
                                                            return;
                                                        }

                                                        const rect = this.$refs.button.getBoundingClientRect();
                                                        const estimatedMenuHeight = 56;
                                                        this.placement = window.innerHeight - rect.bottom > estimatedMenuHeight + 24 ? 'down' : 'up';
                                                        this.top = this.placement === 'up' ? rect.top - 8 : rect.bottom + 8;
                                                        this.left = rect.right;
                                                        this.open = true;
                                                    },
                                                }"
                                                class="align-top"
                                            >
                                                <td class="px-4 py-3 text-sm font-semibold text-gray-950 dark:text-white">{{ $action['action_label'] }}</td>
                                                <td class="px-4 py-3">
                                                    <div class="flex flex-col items-start gap-1">
                                                        <span class="rounded-full px-2.5 py-1 text-xs font-semibold {{ match ($action['status_color']) {
                                                            'success' => 'bg-emerald-100 text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-300',
                                                            'danger' => 'bg-rose-100 text-rose-700 dark:bg-rose-500/15 dark:text-rose-300',
                                                            'info' => 'bg-sky-100 text-sky-700 dark:bg-sky-500/15 dark:text-sky-300',
                                                            default => 'bg-gray-100 text-gray-700 dark:bg-white/5 dark:text-gray-300',
                                                        } }}">
                                                            {{ $action['status_label'] }}
                                                        </span>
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
                                                    <div x-on:keydown.escape.window="open = false" x-on:scroll.window="open = false" x-on:resize.window="open = false" class="inline-flex items-center text-left">
                                                        <button
                                                            x-ref="button"
                                                            type="button"
                                                            x-on:click="toggleMenu()"
                                                            class="inline-flex h-9 w-9 items-center justify-center rounded-lg border border-gray-200 bg-white text-gray-700 transition hover:bg-gray-50 dark:border-white/10 dark:bg-white/5 dark:text-gray-300 dark:hover:bg-white/10"
                                                            aria-label="Open action history menu"
                                                        >
                                                            <span class="sr-only">Open action history menu</span>
                                                            <svg class="h-4 w-4" viewBox="0 0 16 16" fill="currentColor" aria-hidden="true">
                                                                <circle cx="8" cy="3" r="1.25" />
                                                                <circle cx="8" cy="8" r="1.25" />
                                                                <circle cx="8" cy="13" r="1.25" />
                                                            </svg>
                                                        </button>

                                                        <template x-teleport="body">
                                                            <div
                                                                x-show="open"
                                                                x-cloak
                                                                x-on:click.outside="open = false"
                                                                x-bind:style="placement === 'up'
                                                                    ? `top: ${top}px; left: ${left}px; transform: translate(-100%, -100%);`
                                                                    : `top: ${top}px; left: ${left}px; transform: translateX(-100%);`"
                                                                class="fixed z-[100] w-32 overflow-hidden rounded-xl border border-gray-200 bg-white shadow-lg dark:border-white/10 dark:bg-gray-900"
                                                            >
                                                                <button
                                                                    type="button"
                                                                    x-on:click="open = false; historyModalOpen = true; $wire.openActionHistoryModal({{ $action['id'] }})"
                                                                    class="block w-full px-3 py-2 text-left text-sm text-gray-700 transition hover:bg-gray-50 dark:text-gray-300 dark:hover:bg-white/5"
                                                                >View</button>
                                                            </div>
                                                        </template>
                                                    </div>
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        </div>

                            <div class="flex flex-col gap-3 text-sm text-gray-600 dark:text-gray-400 sm:flex-row sm:items-center sm:justify-between">
                                <div>
                                    Showing {{ $actionHistory['from'] }}-{{ $actionHistory['to'] }} of {{ $actionHistory['total'] }} action{{ $actionHistory['total'] === 1 ? '' : 's' }}
                                </div>
                                <div class="flex items-center gap-2">
                                    <button type="button" wire:click="previousActionHistoryPage" @disabled(! $actionHistory['has_previous_page']) class="inline-flex min-h-10 items-center justify-center rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm font-medium text-gray-700 transition hover:bg-gray-100 disabled:cursor-not-allowed disabled:opacity-50 dark:border-white/10 dark:bg-gray-900 dark:text-gray-200 dark:hover:bg-white/10">Previous</button>
                                    <span>Page {{ $actionHistory['current_page'] }} of {{ $actionHistory['last_page'] }}</span>
                                    <button type="button" wire:click="nextActionHistoryPage" @disabled(! $actionHistory['has_next_page']) class="inline-flex min-h-10 items-center justify-center rounded-xl border border-gray-200 bg-white px-3 py-2 text-sm font-medium text-gray-700 transition hover:bg-gray-100 disabled:cursor-not-allowed disabled:opacity-50 dark:border-white/10 dark:bg-gray-900 dark:text-gray-200 dark:hover:bg-white/10">Next</button>
                                </div>
                            </div>
                        </div>
                    @endif
                </div>

                <div x-show="tab === 'notes'" x-cloak>
                    <div class="rounded-xl border border-dashed border-gray-300 p-6 text-sm text-gray-600 dark:border-white/10 dark:text-gray-400">
                        Reserved for additional server-level notes or operational context later.
                    </div>
                </div>
            </div>
        </section>

        <div
            x-show="logModalOpen"
            x-cloak
            class="fixed inset-0 z-[120] flex items-center justify-center p-4"
        >
            <div x-on:click="logModalOpen = false; $wire.closeContainerLogsModal()" class="absolute inset-0 bg-gray-950/50 backdrop-blur-sm"></div>

            <div class="relative z-[121] flex h-[85vh] w-full max-w-4xl flex-col overflow-hidden rounded-3xl border border-gray-200 bg-white shadow-2xl dark:border-white/10 dark:bg-gray-900">
                <div class="flex items-start justify-between gap-4 border-b border-gray-200 px-6 py-5 dark:border-white/10">
                    <div>
                        <h3 class="text-lg font-semibold text-gray-950 dark:text-white">Container Logs</h3>
                        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ $this->containerLogsContainerName ?? 'Selected container' }}</p>
                    </div>

                    <div wire:loading.delay.flex wire:target="openContainerLogsModal" class="hidden items-center gap-3 rounded-full bg-gray-100 px-4 py-2 text-sm text-gray-700 dark:bg-white/5 dark:text-gray-200">
                        <svg class="h-4 w-4 animate-spin text-sky-500 dark:text-sky-400" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                            <path class="opacity-90" fill="currentColor" d="M4 12a8 8 0 0 1 8-8v4a4 4 0 0 0-4 4H4z"></path>
                        </svg>
                        Loading logs...
                    </div>

                    <button
                        type="button"
                        x-on:click="logModalOpen = false; $wire.closeContainerLogsModal()"
                        class="inline-flex h-10 w-10 items-center justify-center rounded-full border border-gray-200 text-gray-500 transition hover:bg-gray-50 hover:text-gray-700 dark:border-white/10 dark:text-gray-400 dark:hover:bg-white/5 dark:hover:text-white"
                        aria-label="Close container logs"
                    >
                        <svg class="h-5 w-5" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                            <path fill-rule="evenodd" d="M4.22 4.22a.75.75 0 0 1 1.06 0L10 8.94l4.72-4.72a.75.75 0 1 1 1.06 1.06L11.06 10l4.72 4.72a.75.75 0 1 1-1.06 1.06L10 11.06l-4.72 4.72a.75.75 0 0 1-1.06-1.06L8.94 10 4.22 5.28a.75.75 0 0 1 0-1.06Z" clip-rule="evenodd" />
                        </svg>
                    </button>
                </div>

                <div class="min-h-0 flex-1 bg-gray-950">
                    <div class="h-full overflow-y-auto px-6 py-5 text-sm text-gray-100">
                        <div wire:loading.remove wire:target="openContainerLogsModal">
                            @if ($this->containerLogsError)
                                <div class="rounded-2xl border border-rose-500/30 bg-rose-500/10 px-4 py-3 text-sm text-rose-100">
                                    {{ $this->containerLogsError }}
                                </div>
                            @elseif (filled($this->containerLogsOutput))
                                <pre class="whitespace-pre-wrap break-words font-mono text-[13px] leading-6 text-gray-100">{{ $this->containerLogsOutput }}</pre>
                            @else
                                <div class="rounded-2xl border border-white/10 bg-white/5 px-4 py-3 text-sm text-gray-300">
                                    No log output was returned for this container.
                                </div>
                            @endif
                        </div>
                    </div>
                </div>

                <div class="shrink-0 border-t border-white/10 bg-gray-950 px-6 py-4">
                    <div class="flex flex-wrap justify-end gap-3">
                        <a href="{{ \App\Filament\Resources\Servers\ServerResource::getUrl('logs', ['record' => $this->getRecord()]) }}" class="inline-flex min-h-11 items-center justify-center rounded-xl border border-sky-500/20 bg-sky-500/10 px-4 py-2 text-sm font-medium text-sky-200 transition hover:bg-sky-500/20">Open Log Page</a>
                        <button
                            type="button"
                            x-on:click="logModalOpen = false; $wire.closeContainerLogsModal()"
                            class="inline-flex min-h-11 items-center justify-center rounded-xl border border-white/10 bg-white/5 px-4 py-2 text-sm font-medium text-gray-100 transition hover:bg-white/10"
                        >Close</button>
                    </div>
                </div>
            </div>
        </div>

        <div
            x-show="historyModalOpen"
            x-cloak
            class="fixed inset-0 z-[120] flex items-center justify-center p-4"
        >
            <div x-on:click="historyModalOpen = false; $wire.closeActionHistoryModal()" class="absolute inset-0 bg-gray-950/50 backdrop-blur-sm"></div>

            <div class="relative z-[121] flex h-[calc(100vh-3rem)] w-full max-w-3xl flex-col overflow-hidden rounded-3xl border border-gray-200 bg-white shadow-2xl dark:border-white/10 dark:bg-gray-900">
                <div class="flex items-start justify-between gap-4 border-b border-gray-200 px-6 py-5 dark:border-white/10">
                    <div>
                        <h3 class="text-lg font-semibold text-gray-950 dark:text-white">{{ $this->selectedActionHistory['action_label'] ?? 'Action Details' }}</h3>
                        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ $this->selectedActionHistory['target'] ?? 'Selected action' }}</p>
                    </div>

                    <button
                        type="button"
                        x-on:click="historyModalOpen = false; $wire.closeActionHistoryModal()"
                        class="inline-flex h-10 w-10 items-center justify-center rounded-full border border-gray-200 text-gray-500 transition hover:bg-gray-50 hover:text-gray-700 dark:border-white/10 dark:text-gray-400 dark:hover:bg-white/5 dark:hover:text-white"
                        aria-label="Close action history details"
                    >
                        <svg class="h-5 w-5" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                            <path fill-rule="evenodd" d="M4.22 4.22a.75.75 0 0 1 1.06 0L10 8.94l4.72-4.72a.75.75 0 1 1 1.06 1.06L11.06 10l4.72 4.72a.75.75 0 1 1-1.06 1.06L10 11.06l-4.72 4.72a.75.75 0 0 1-1.06-1.06L8.94 10 4.22 5.28a.75.75 0 0 1 0-1.06Z" clip-rule="evenodd" />
                        </svg>
                    </button>
                </div>

                <div class="min-h-0 flex-1 overflow-y-auto overflow-x-hidden px-6 py-5">
                    @if ($this->selectedActionHistory)
                        <div class="space-y-5">
                            <div class="flex flex-wrap items-center gap-3">
                                <span class="rounded-full px-2.5 py-1 text-xs font-semibold {{ match ($this->selectedActionHistory['status_color']) {
                                    'success' => 'bg-emerald-100 text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-300',
                                    'danger' => 'bg-rose-100 text-rose-700 dark:bg-rose-500/15 dark:text-rose-300',
                                    'info' => 'bg-sky-100 text-sky-700 dark:bg-sky-500/15 dark:text-sky-300',
                                    default => 'bg-gray-100 text-gray-700 dark:bg-white/5 dark:text-gray-300',
                                } }}">
                                    {{ $this->selectedActionHistory['status_label'] }}
                                </span>
                            </div>

                            <div class="grid gap-4 sm:grid-cols-2">
                                <div class="rounded-xl bg-gray-50 p-4 dark:bg-white/5">
                                    <div class="text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">Target</div>
                                    <div class="mt-2 text-sm font-semibold text-gray-950 dark:text-white">{{ $this->selectedActionHistory['target'] }}</div>
                                    <div class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ $this->selectedActionHistory['target_type'] }}</div>
                                </div>
                                <div class="rounded-xl bg-gray-50 p-4 dark:bg-white/5">
                                    <div class="text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">Actor</div>
                                    <div class="mt-2 text-sm font-semibold text-gray-950 dark:text-white">{{ $this->selectedActionHistory['actor'] }}</div>
                                </div>
                                <div class="rounded-xl bg-gray-50 p-4 dark:bg-white/5">
                                    <div class="text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">Started</div>
                                    <div class="mt-2 text-sm font-semibold text-gray-950 dark:text-white">{{ $this->selectedActionHistory['started_at'] }}</div>
                                </div>
                                <div class="rounded-xl bg-gray-50 p-4 dark:bg-white/5">
                                    <div class="text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">Finished</div>
                                    <div class="mt-2 text-sm font-semibold text-gray-950 dark:text-white">{{ $this->selectedActionHistory['finished_at'] }}</div>
                                    <div class="mt-1 text-xs text-gray-500 dark:text-gray-400">Duration: {{ $this->selectedActionHistory['duration'] }}</div>
                                </div>
                            </div>

                            @if ($this->selectedActionHistory['error_detail'])
                                <div class="rounded-2xl border border-rose-200 bg-rose-50 px-4 py-4 dark:border-rose-500/20 dark:bg-rose-500/10">
                                    <div class="text-xs font-medium uppercase tracking-[0.16em] text-rose-700 dark:text-rose-300">Error</div>
                                    @if ($this->selectedActionHistory['error_detail']['type'] === 'sections')
                                        <div class="mt-3 overflow-hidden rounded-xl border border-rose-200/60 bg-white/70 dark:border-rose-500/20 dark:bg-rose-950/20">
                                            <div class="overflow-x-auto">
                                            <table class="min-w-full divide-y divide-rose-200/60 dark:divide-rose-500/20">
                                                <tbody class="divide-y divide-rose-200/60 dark:divide-rose-500/20">
                                                    @foreach ($this->selectedActionHistory['error_detail']['sections'] as $section)
                                                        <tr>
                                                            <td class="w-44 px-4 py-3 align-top text-xs font-medium uppercase tracking-[0.16em] text-rose-700 dark:text-rose-300">{{ $section['label'] }}</td>
                                                            <td class="px-4 py-3 text-sm text-rose-900 dark:text-rose-100">
                                                                <div
                                                                    data-history-log
                                                                    x-on:scroll="updateHistoryLogFollowState($event.currentTarget)"
                                                                    class="max-h-72 overflow-auto rounded-lg border p-3 shadow-inner"
                                                                    style="background-color: #000; color: #fff; border-color: rgba(255, 255, 255, 0.12);"
                                                                >
                                                                    <pre class="min-w-max whitespace-pre font-mono text-[13px] leading-6" style="color: #fff;">{{ $section['content'] }}</pre>
                                                                </div>
                                                            </td>
                                                        </tr>
                                                    @endforeach
                                                </tbody>
                                            </table>
                                            </div>
                                        </div>
                                    @else
                                        <div
                                            data-history-log
                                            x-on:scroll="updateHistoryLogFollowState($event.currentTarget)"
                                            class="mt-3 max-h-72 overflow-auto rounded-xl border p-3 shadow-inner"
                                            style="background-color: #000; color: #fff; border-color: rgba(255, 255, 255, 0.12);"
                                        >
                                            <pre class="min-w-max whitespace-pre font-mono text-[13px] leading-6" style="color: #fff;">{{ $this->selectedActionHistory['error_detail']['content'] }}</pre>
                                        </div>
                                    @endif
                                </div>
                            @endif

                            @if ($this->selectedActionHistory['output_detail'])
                                <div class="rounded-2xl border border-gray-200 bg-gray-50 px-4 py-4 dark:border-white/10 dark:bg-gray-950">
                                    <div class="text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">Output</div>
                                    @if ($this->selectedActionHistory['output_detail']['type'] === 'sections')
                                        <div class="mt-3 overflow-hidden rounded-xl border border-gray-200 bg-white dark:border-white/10 dark:bg-gray-900">
                                            <div class="overflow-x-auto">
                                            <table class="min-w-full divide-y divide-gray-200 dark:divide-white/10">
                                                <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                                                    @foreach ($this->selectedActionHistory['output_detail']['sections'] as $section)
                                                        <tr>
                                                            <td class="w-44 px-4 py-3 align-top text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">{{ $section['label'] }}</td>
                                                            <td class="px-4 py-3 text-sm text-gray-900 dark:text-gray-100">
                                                                <div
                                                                    data-history-log
                                                                    x-on:scroll="updateHistoryLogFollowState($event.currentTarget)"
                                                                    class="max-h-72 overflow-auto rounded-lg border p-3 shadow-inner"
                                                                    style="background-color: #000; color: #fff; border-color: rgba(255, 255, 255, 0.12);"
                                                                >
                                                                    <pre class="min-w-max whitespace-pre font-mono text-[13px] leading-6" style="color: #fff;">{{ $section['content'] }}</pre>
                                                                </div>
                                                            </td>
                                                        </tr>
                                                    @endforeach
                                                </tbody>
                                            </table>
                                            </div>
                                        </div>
                                    @else
                                        <div
                                            data-history-log
                                            x-on:scroll="updateHistoryLogFollowState($event.currentTarget)"
                                            class="mt-3 max-h-72 overflow-auto rounded-xl border p-3 shadow-inner"
                                            style="background-color: #000; color: #fff; border-color: rgba(255, 255, 255, 0.12);"
                                        >
                                            <pre class="min-w-max whitespace-pre font-mono text-[13px] leading-6" style="color: #fff;">{{ $this->selectedActionHistory['output_detail']['content'] }}</pre>
                                        </div>
                                    @endif
                                </div>
                            @endif
                        </div>
                    @endif
                </div>

                <div class="shrink-0 border-t border-gray-200 px-6 py-4 dark:border-white/10">
                    <div class="flex flex-wrap justify-end gap-3">
                        <button
                            type="button"
                            x-on:click="historyModalOpen = false; $wire.closeActionHistoryModal()"
                            class="inline-flex min-h-11 items-center justify-center rounded-xl border border-gray-200 bg-white px-4 py-2 text-sm font-medium text-gray-700 transition hover:bg-gray-50 dark:border-white/10 dark:bg-white/5 dark:text-gray-200 dark:hover:bg-white/10"
                        >Close</button>
                    </div>
                </div>
            </div>
        </div>

        <div
            x-show="composeModalOpen"
            x-cloak
            class="fixed inset-0 z-[120] flex items-center justify-center p-4"
        >
            <div x-on:click="composeModalOpen = false; $wire.closeComposeProjectModal()" class="absolute inset-0 bg-gray-950/50 backdrop-blur-sm"></div>

            <div class="relative z-[121] flex h-[calc(100vh-3rem)] w-full max-w-3xl flex-col overflow-hidden rounded-3xl border border-gray-200 bg-white shadow-2xl dark:border-white/10 dark:bg-gray-900">
                <div class="flex items-start justify-between gap-4 border-b border-gray-200 px-6 py-5 dark:border-white/10">
                    <div>
                        <h3 class="text-lg font-semibold text-gray-950 dark:text-white">{{ $this->selectedComposeProject['name'] ?? 'Compose Project' }}</h3>
                        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ $this->selectedComposeProject['path'] ?? 'Selected project' }}</p>
                    </div>

                    <button
                        type="button"
                        x-on:click="composeModalOpen = false; $wire.closeComposeProjectModal()"
                        class="inline-flex h-10 w-10 items-center justify-center rounded-full border border-gray-200 text-gray-500 transition hover:bg-gray-50 hover:text-gray-700 dark:border-white/10 dark:text-gray-400 dark:hover:bg-white/5 dark:hover:text-white"
                        aria-label="Close compose project details"
                    >
                        <svg class="h-5 w-5" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                            <path fill-rule="evenodd" d="M4.22 4.22a.75.75 0 0 1 1.06 0L10 8.94l4.72-4.72a.75.75 0 1 1 1.06 1.06L11.06 10l4.72 4.72a.75.75 0 1 1-1.06 1.06L10 11.06l-4.72 4.72a.75.75 0 0 1-1.06-1.06L8.94 10 4.22 5.28a.75.75 0 0 1 0-1.06Z" clip-rule="evenodd" />
                        </svg>
                    </button>
                </div>

                <div class="min-h-0 flex-1 overflow-y-auto overflow-x-hidden px-6 py-5">
                    @if ($this->selectedComposeProject)
                        <div class="space-y-5">
                            <div class="flex flex-wrap items-center gap-3">
                                <span class="rounded-full px-2.5 py-1 text-xs font-semibold {{ $this->selectedComposeProject['managed_color'] === 'success'
                                    ? 'bg-emerald-100 text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-300'
                                    : 'bg-gray-100 text-gray-700 dark:bg-white/5 dark:text-gray-300' }}">{{ $this->selectedComposeProject['managed_label'] }}</span>
                            </div>

                            <div class="grid gap-4 sm:grid-cols-2">
                                <div class="rounded-xl bg-gray-50 p-4 dark:bg-white/5">
                                    <div class="text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">Path</div>
                                    <div class="mt-2 text-sm font-semibold text-gray-950 dark:text-white">{{ $this->selectedComposeProject['path'] }}</div>
                                </div>
                                <div class="rounded-xl bg-gray-50 p-4 dark:bg-white/5">
                                    <div class="text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">Compose file</div>
                                    <div class="mt-2 text-sm font-semibold text-gray-950 dark:text-white">{{ $this->selectedComposeProject['compose_file'] }}</div>
                                </div>
                                <div class="rounded-xl bg-gray-50 p-4 dark:bg-white/5">
                                    <div class="text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">Last deployed</div>
                                    <div class="mt-2 text-sm font-semibold text-gray-950 dark:text-white">{{ $this->selectedComposeProject['last_deployed_at'] }}</div>
                                </div>
                                <div class="rounded-xl bg-gray-50 p-4 dark:bg-white/5">
                                    <div class="text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">Linked containers</div>
                                    <div class="mt-2 text-sm font-semibold text-gray-950 dark:text-white">{{ count($this->selectedComposeProject['linked_containers']) }}</div>
                                </div>
                            </div>

                            <div class="rounded-2xl border border-gray-200 bg-gray-50 px-4 py-4 dark:border-white/10 dark:bg-gray-950">
                                <div class="text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">Known containers</div>

                                @if ($this->selectedComposeProject['linked_containers'] === [])
                                    <div class="mt-3 text-sm text-gray-600 dark:text-gray-400">No known container snapshots are linked to this project yet.</div>
                                @else
                                    <div class="mt-3 overflow-x-auto rounded-xl border border-gray-200 bg-white dark:border-white/10 dark:bg-gray-900">
                                        <table class="min-w-full divide-y divide-gray-200 dark:divide-white/10">
                                            <thead class="bg-gray-50 dark:bg-white/5">
                                                <tr>
                                                    <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">Container</th>
                                                    <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">Image</th>
                                                    <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">State</th>
                                                    <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-[0.16em] text-gray-500 dark:text-gray-400">Status</th>
                                                </tr>
                                            </thead>
                                            <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                                                @foreach ($this->selectedComposeProject['linked_containers'] as $container)
                                                    <tr>
                                                        <td class="px-4 py-3 text-sm font-medium text-gray-900 dark:text-white">{{ $container['name'] }}</td>
                                                        <td class="px-4 py-3 text-sm text-gray-700 dark:text-gray-300">{{ $container['image'] }}</td>
                                                        <td class="px-4 py-3 text-sm text-gray-700 dark:text-gray-300">{{ $container['state'] }}</td>
                                                        <td class="px-4 py-3 text-sm text-gray-700 dark:text-gray-300">{{ $container['status_text'] }}</td>
                                                    </tr>
                                                @endforeach
                                            </tbody>
                                        </table>
                                    </div>
                                @endif
                            </div>
                        </div>
                    @endif
                </div>

                <div class="shrink-0 border-t border-gray-200 px-6 py-4 dark:border-white/10">
                    <div class="flex flex-wrap justify-end gap-3">
                        <button
                            type="button"
                            x-on:click="composeModalOpen = false; $wire.closeComposeProjectModal()"
                            class="inline-flex min-h-11 items-center justify-center rounded-xl border border-gray-200 bg-white px-4 py-2 text-sm font-medium text-gray-700 transition hover:bg-gray-50 dark:border-white/10 dark:bg-white/5 dark:text-gray-200 dark:hover:bg-white/10"
                        >Close</button>
                    </div>
                </div>
            </div>
        </div>
    </div>
</x-filament-panels::page>