<x-filament-panels::page>
    <div class="space-y-6">
        <section class="rounded-xl bg-white p-6 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
            <div class="space-y-5">
                <div>
                    <h2 class="text-base font-semibold text-gray-950 dark:text-white">1. Existing Hetzner server</h2>
                    <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
                        Choose an existing Hetzner Cloud server to link into Nodepilot. Servers that are already linked or do not expose a public IP for SSH bootstrap cannot be selected.
                    </p>
                </div>

                <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                    @forelse ($this->existingServerCards() as $server)
                        <button
                            type="button"
                            wire:click="selectExistingServer('{{ $server['id'] }}')"
                            @disabled(! $server['adoptable'])
                            class="rounded-xl border px-4 py-4 text-left transition {{ $server['selected'] ? 'border-sky-500 bg-sky-50 ring-2 ring-sky-500/15 dark:bg-sky-500/10' : 'border-gray-200 bg-white dark:border-white/10 dark:bg-gray-900' }} {{ ! $server['adoptable'] ? 'cursor-not-allowed opacity-50' : 'hover:border-sky-300 hover:bg-gray-50 dark:hover:bg-white/5' }}"
                        >
                            <div class="flex items-start justify-between gap-3">
                                <div>
                                    <div class="text-base font-semibold text-gray-950 dark:text-white">{{ $server['name'] }}</div>
                                    <div class="mt-1 text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">ID {{ $server['id'] }}</div>
                                </div>
                                @if (filled($server['status']))
                                    <span class="inline-flex rounded-full bg-gray-100 px-2.5 py-1 text-[11px] font-semibold uppercase tracking-wide text-gray-700 dark:bg-white/10 dark:text-gray-200">
                                        {{ $server['status'] }}
                                    </span>
                                @endif
                            </div>

                            <div class="mt-4 space-y-1 text-sm text-gray-600 dark:text-gray-300">
                                <div><span class="font-medium text-gray-900 dark:text-white">Host:</span> {{ $server['host'] ?? 'Unavailable' }}</div>
                                @if (filled($server['instance_type']))
                                    <div><span class="font-medium text-gray-900 dark:text-white">Type:</span> {{ $server['instance_type'] }}</div>
                                @endif
                                @if (filled($server['image']))
                                    <div><span class="font-medium text-gray-900 dark:text-white">Image:</span> {{ $server['image'] }}</div>
                                @endif
                                @if (filled($server['region']))
                                    <div><span class="font-medium text-gray-900 dark:text-white">Location:</span> {{ strtoupper($server['region']) }}</div>
                                @endif
                            </div>

                            @if (filled($server['reason']))
                                <div class="mt-4 text-xs font-medium uppercase tracking-wide text-rose-600 dark:text-rose-300">
                                    {{ $server['reason'] }}
                                </div>
                            @endif
                        </button>
                    @empty
                        <div class="rounded-xl border border-dashed border-gray-300 px-4 py-6 text-sm text-gray-600 dark:border-white/10 dark:text-gray-400">
                            No Hetzner Cloud servers were found for the active credential.
                        </div>
                    @endforelse
                </div>

                @error('selectedServerId')<p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>@enderror
            </div>
        </section>

        <section class="rounded-xl bg-white p-6 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
            <div class="space-y-5">
                <div>
                    <h2 class="text-base font-semibold text-gray-950 dark:text-white">2. Nodepilot target</h2>
                    <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
                        Choose whether Nodepilot should create a new inventory record or attach the Hetzner server to an existing manual record.
                    </p>
                </div>

                <div class="grid gap-4 lg:grid-cols-2">
                    <button
                        type="button"
                        wire:click="selectInventoryMode('new')"
                        class="rounded-xl border px-4 py-4 text-left transition {{ $inventoryMode === 'new' ? 'border-sky-500 bg-sky-50 ring-2 ring-sky-500/15 dark:bg-sky-500/10' : 'border-gray-200 bg-white dark:border-white/10 dark:bg-gray-900 hover:border-sky-300 hover:bg-gray-50 dark:hover:bg-white/5' }}"
                    >
                        <div class="text-base font-semibold text-gray-950 dark:text-white">Create new Nodepilot server</div>
                        <div class="mt-1 text-sm text-gray-500 dark:text-gray-400">Use the selected Hetzner server as the basis for a new inventory record.</div>
                    </button>

                    <button
                        type="button"
                        wire:click="selectInventoryMode('existing')"
                        class="rounded-xl border px-4 py-4 text-left transition {{ $inventoryMode === 'existing' ? 'border-sky-500 bg-sky-50 ring-2 ring-sky-500/15 dark:bg-sky-500/10' : 'border-gray-200 bg-white dark:border-white/10 dark:bg-gray-900 hover:border-sky-300 hover:bg-gray-50 dark:hover:bg-white/5' }}"
                    >
                        <div class="text-base font-semibold text-gray-950 dark:text-white">Link existing manual Nodepilot server</div>
                        <div class="mt-1 text-sm text-gray-500 dark:text-gray-400">Keep the current Nodepilot record and add Hetzner provider linkage to it.</div>
                    </button>
                </div>

                <div class="rounded-xl border border-gray-200 bg-gray-50 p-4 text-sm text-gray-700 dark:border-white/10 dark:bg-white/5 dark:text-gray-200">
                    {!! nl2br(e($this->selectedInventorySummary())) !!}
                </div>

                @if ($inventoryMode === 'existing')
                    <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                        @forelse ($this->existingInventoryServerCards() as $server)
                            <button
                                type="button"
                                wire:click="selectExistingInventoryServer('{{ $server['id'] }}')"
                                class="rounded-xl border px-4 py-4 text-left transition {{ $server['selected'] ? 'border-sky-500 bg-sky-50 ring-2 ring-sky-500/15 dark:bg-sky-500/10' : 'border-gray-200 bg-white dark:border-white/10 dark:bg-gray-900 hover:border-sky-300 hover:bg-gray-50 dark:hover:bg-white/5' }}"
                            >
                                <div class="flex items-start justify-between gap-3">
                                    <div class="text-base font-semibold text-gray-950 dark:text-white">{{ $server['name'] }}</div>
                                    @if ($server['suggested_match'])
                                        <span class="inline-flex rounded-full bg-emerald-100 px-2.5 py-1 text-[11px] font-semibold uppercase tracking-wide text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-300">
                                            IP match
                                        </span>
                                    @endif
                                </div>
                                <div class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ $server['host'] }}</div>
                                <div class="mt-3 space-y-1 text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">
                                    <div>Environment: {{ strtoupper($server['environment']) }}</div>
                                    <div>SSH user: {{ $server['ssh_user'] }}</div>
                                    <div>Telemetry: {{ strtoupper($server['runtime_telemetry_transport']) }}</div>
                                </div>
                            </button>
                        @empty
                            <div class="rounded-xl border border-dashed border-gray-300 px-4 py-6 text-sm text-gray-600 dark:border-white/10 dark:text-gray-400">
                                No manual Nodepilot servers are available to link.
                            </div>
                        @endforelse
                    </div>

                    @error('existingInventoryServerId')<p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>@enderror
                @else
                    <div>
                        <h3 class="text-base font-semibold text-gray-950 dark:text-white">3. SSH access</h3>
                        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
                            Choose the Nodepilot SSH key record that already has access to this server. Adoption keeps the standard SSH/bootstrap lifecycle but does not inject new provider keys.
                        </p>
                    </div>

                    <div>
                        {{ $this->form }}
                    </div>
                @endif
            </div>
        </section>

        <section class="rounded-xl bg-white p-6 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
            <div class="space-y-5">
                <div>
                    <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ $inventoryMode === 'existing' ? '3. Link preview' : '4. Nodepilot inventory details' }}</h2>
                    <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
                        {{ $inventoryMode === 'existing'
                            ? 'Review the selected Hetzner server and the selected Nodepilot record before linking them together.'
                            : 'Confirm how this existing provider-hosted server should appear in Nodepilot. The provider identity and metadata are attached without creating a new remote server.' }}
                    </p>
                </div>

                <div class="rounded-xl border border-gray-200 bg-gray-50 p-4 text-sm text-gray-700 dark:border-white/10 dark:bg-white/5 dark:text-gray-200">
                    {!! nl2br(e($this->selectedServerSummary())) !!}
                </div>

                @if ($inventoryMode === 'new')
                    <div>
                        {{ $this->detailsForm }}
                    </div>
                @endif

                @if ($this->shouldOfferAutomaticPushAgentInstall())
                    <div>
                        {{ $this->automationForm }}
                    </div>
                @endif

                <div class="flex justify-end">
                    <button
                        type="button"
                        wire:click="adopt"
                        class="inline-flex items-center justify-center rounded-xl bg-sky-600 px-4 py-2 text-sm font-medium text-white transition hover:bg-sky-500"
                    >
                        {{ $inventoryMode === 'existing' ? 'Link Hetzner server' : 'Adopt Hetzner server' }}
                    </button>
                </div>
            </div>
        </section>
    </div>
</x-filament-panels::page>