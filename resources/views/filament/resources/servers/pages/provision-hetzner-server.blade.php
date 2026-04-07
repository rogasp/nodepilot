<x-filament-panels::page>
    <div class="space-y-6">
        <section class="rounded-xl bg-white p-6 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
            <div class="space-y-5">
                <div>
                    <h2 class="text-base font-semibold text-gray-950 dark:text-white">1. Server type</h2>
                    <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
                        Filter the Hetzner catalog by resource type, category, and architecture. Prices update when a location is selected below.
                    </p>
                </div>

                <div class="grid gap-4 lg:grid-cols-3">
                    <section class="rounded-xl border border-gray-200 bg-gray-50 p-4 dark:border-white/10 dark:bg-white/5">
                        <h3 class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Resource type</h3>
                        <div class="mt-3 flex flex-wrap gap-2">
                            @foreach ($this->cpuTypeFilterOptions() as $value => $label)
                                <button
                                    type="button"
                                    wire:click="setCpuTypeFilter('{{ $value }}')"
                                    class="rounded-full px-3 py-2 text-xs font-medium transition {{ $cpuTypeFilter === $value ? 'bg-sky-600 text-white' : 'bg-white text-gray-700 ring-1 ring-gray-200 hover:bg-gray-100 dark:bg-gray-900 dark:text-gray-200 dark:ring-white/10 dark:hover:bg-white/10' }}"
                                >
                                    {{ $label }}
                                </button>
                            @endforeach
                        </div>
                    </section>

                    <section class="rounded-xl border border-gray-200 bg-gray-50 p-4 dark:border-white/10 dark:bg-white/5">
                        <h3 class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Category</h3>
                        <div class="mt-3 flex flex-wrap gap-2">
                            @foreach ($this->categoryFilterOptions() as $value => $label)
                                <button
                                    type="button"
                                    wire:click="setCategoryFilter('{{ $value }}')"
                                    class="rounded-full px-3 py-2 text-xs font-medium transition {{ $categoryFilter === $value ? 'bg-sky-600 text-white' : 'bg-white text-gray-700 ring-1 ring-gray-200 hover:bg-gray-100 dark:bg-gray-900 dark:text-gray-200 dark:ring-white/10 dark:hover:bg-white/10' }}"
                                >
                                    {{ $label }}
                                </button>
                            @endforeach
                        </div>
                    </section>

                    <section class="rounded-xl border border-gray-200 bg-gray-50 p-4 dark:border-white/10 dark:bg-white/5">
                        <h3 class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Architecture</h3>
                        <div class="mt-3 flex flex-wrap gap-2">
                            @foreach ($this->architectureFilterOptions() as $value => $label)
                                <button
                                    type="button"
                                    wire:click="setArchitectureFilter('{{ $value }}')"
                                    class="rounded-full px-3 py-2 text-xs font-medium transition {{ $architectureFilter === $value ? 'bg-sky-600 text-white' : 'bg-white text-gray-700 ring-1 ring-gray-200 hover:bg-gray-100 dark:bg-gray-900 dark:text-gray-200 dark:ring-white/10 dark:hover:bg-white/10' }}"
                                >
                                    {{ $label }}
                                </button>
                            @endforeach
                        </div>
                    </section>
                </div>

                <div class="rounded-xl border border-gray-200 bg-gray-50 p-4 text-sm text-gray-700 dark:border-white/10 dark:bg-white/5 dark:text-gray-200">
                    {!! nl2br(e($this->selectedServerTypeDetails())) !!}
                </div>

                <div class="overflow-x-auto rounded-xl border border-gray-200 dark:border-white/10">
                    <table class="min-w-full divide-y divide-gray-200 text-sm dark:divide-white/10">
                        <thead class="bg-gray-50 dark:bg-white/5">
                            <tr class="text-left text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">
                                <th class="px-4 py-3">Name</th>
                                <th class="px-4 py-3">vCPU</th>
                                <th class="px-4 py-3">RAM</th>
                                <th class="px-4 py-3">SSD</th>
                                <th class="px-4 py-3">Traffic</th>
                                <th class="px-4 py-3">Price/h</th>
                                <th class="px-4 py-3">Price/mo</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200 bg-white dark:divide-white/10 dark:bg-gray-900">
                            @forelse ($this->getServerTypeRows() as $row)
                                <tr>
                                    <td colspan="7" class="p-0">
                                        <button
                                            type="button"
                                            wire:click="selectServerType('{{ $row['code'] }}')"
                                            class="grid w-full grid-cols-[minmax(180px,2fr)_90px_90px_90px_110px_110px_110px] gap-0 text-left transition {{ $serverType === $row['code'] ? 'bg-sky-50 dark:bg-sky-500/10' : 'hover:bg-gray-50 dark:hover:bg-white/5' }}"
                                        >
                                            <span class="px-4 py-3">
                                                <span class="block font-semibold text-gray-950 dark:text-white">{{ $row['name'] }}</span>
                                                <span class="mt-1 block text-xs text-gray-500 dark:text-gray-400">{{ $row['cpu_type_label'] }} / {{ $row['category_label'] }} / {{ $row['architecture_label'] }}</span>
                                            </span>
                                            <span class="px-4 py-3 text-gray-700 dark:text-gray-200">{{ $row['cores'] }}</span>
                                            <span class="px-4 py-3 text-gray-700 dark:text-gray-200">{{ $row['memory_gb'] }} GB</span>
                                            <span class="px-4 py-3 text-gray-700 dark:text-gray-200">{{ $row['disk_gb'] }} GB</span>
                                            <span class="px-4 py-3 text-gray-700 dark:text-gray-200">{{ $row['traffic_tb'] !== null ? rtrim(rtrim(number_format($row['traffic_tb'], 1, '.', ''), '0'), '.') : 'n/a' }} TB</span>
                                            <span class="px-4 py-3 text-gray-700 dark:text-gray-200">{{ $row['price_hourly_gross'] !== null ? 'EUR '.number_format($row['price_hourly_gross'], 2, '.', '') : 'n/a' }}</span>
                                            <span class="px-4 py-3 text-gray-700 dark:text-gray-200">{{ $row['price_monthly_gross'] !== null ? 'EUR '.number_format($row['price_monthly_gross'], 2, '.', '') : 'n/a' }}</span>
                                        </button>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="7" class="px-4 py-8 text-center text-sm text-gray-500 dark:text-gray-400">
                                        No Hetzner server types match the current filters.
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                @error('serverType')<p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>@enderror
            </div>
        </section>

        <section class="rounded-xl bg-white p-6 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
            <div class="space-y-5">
                <div>
                    <h2 class="text-base font-semibold text-gray-950 dark:text-white">2. Provisioning details</h2>
                    <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
                        Complete the inventory and bootstrap details that Nodepilot needs after Hetzner creates the machine.
                    </p>
                </div>

                <div class="grid gap-5 lg:grid-cols-2">
                    <div>
                        <label class="text-sm font-medium text-gray-700 dark:text-gray-300">Name</label>
                        <input wire:model.live="name" type="text" class="mt-1 w-full rounded-xl border-gray-300 text-sm shadow-sm dark:border-white/10 dark:bg-white/5 dark:text-white" />
                        @error('name')<p class="mt-1 text-sm text-red-600 dark:text-red-400">{{ $message }}</p>@enderror
                    </div>

                    <div>
                        <label class="text-sm font-medium text-gray-700 dark:text-gray-300">Inventory slug</label>
                        <input wire:model="inventorySlug" type="text" class="mt-1 w-full rounded-xl border-gray-300 text-sm shadow-sm dark:border-white/10 dark:bg-white/5 dark:text-white" />
                        @error('inventorySlug')<p class="mt-1 text-sm text-red-600 dark:text-red-400">{{ $message }}</p>@enderror
                    </div>

                    <div>
                        <label class="text-sm font-medium text-gray-700 dark:text-gray-300">Environment</label>
                        <select wire:model="environment" class="mt-1 w-full rounded-xl border-gray-300 text-sm shadow-sm dark:border-white/10 dark:bg-white/5 dark:text-white">
                            <option value="home">Home</option>
                            <option value="lab">Lab</option>
                            <option value="prod">Prod</option>
                            <option value="test">Test</option>
                        </select>
                    </div>

                    <div>
                        <label class="text-sm font-medium text-gray-700 dark:text-gray-300">Nodepilot SSH key</label>
                        <select wire:model="sshKeyId" class="mt-1 w-full rounded-xl border-gray-300 text-sm shadow-sm dark:border-white/10 dark:bg-white/5 dark:text-white">
                            <option value="">Select a key</option>
                            @foreach ($this->sshKeyOptions() as $value => $label)
                                <option value="{{ $value }}">{{ $label }}</option>
                            @endforeach
                        </select>
                        @error('sshKeyId')<p class="mt-1 text-sm text-red-600 dark:text-red-400">{{ $message }}</p>@enderror
                    </div>

                    <div>
                        <label class="text-sm font-medium text-gray-700 dark:text-gray-300">Location</label>
                        <select wire:model.live="location" class="mt-1 w-full rounded-xl border-gray-300 text-sm shadow-sm dark:border-white/10 dark:bg-white/5 dark:text-white">
                            <option value="">Select a location</option>
                            @foreach ($this->locationOptions() as $value => $label)
                                <option value="{{ $value }}">{{ $label }}</option>
                            @endforeach
                        </select>
                        @error('location')<p class="mt-1 text-sm text-red-600 dark:text-red-400">{{ $message }}</p>@enderror
                    </div>

                    <div>
                        <label class="text-sm font-medium text-gray-700 dark:text-gray-300">Datacenter</label>
                        <select wire:model="datacenter" class="mt-1 w-full rounded-xl border-gray-300 text-sm shadow-sm dark:border-white/10 dark:bg-white/5 dark:text-white">
                            <option value="">Select a datacenter</option>
                            @foreach ($this->datacenterOptions() as $value => $label)
                                <option value="{{ $value }}">{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>

                    <div>
                        <label class="text-sm font-medium text-gray-700 dark:text-gray-300">Image</label>
                        <select wire:model="image" class="mt-1 w-full rounded-xl border-gray-300 text-sm shadow-sm dark:border-white/10 dark:bg-white/5 dark:text-white">
                            @foreach ($this->imageOptions() as $value => $label)
                                <option value="{{ $value }}">{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>

                    <div>
                        <label class="text-sm font-medium text-gray-700 dark:text-gray-300">SSH user</label>
                        <input wire:model="sshUser" type="text" class="mt-1 w-full rounded-xl border-gray-300 text-sm shadow-sm dark:border-white/10 dark:bg-white/5 dark:text-white" />
                        @error('sshUser')<p class="mt-1 text-sm text-red-600 dark:text-red-400">{{ $message }}</p>@enderror
                    </div>

                    <div>
                        <label class="text-sm font-medium text-gray-700 dark:text-gray-300">Telemetry transport</label>
                        <select wire:model.live="runtimeTelemetryTransport" class="mt-1 w-full rounded-xl border-gray-300 text-sm shadow-sm dark:border-white/10 dark:bg-white/5 dark:text-white">
                            <option value="ssh">SSH only</option>
                            <option value="push">Push agent to Nodepilot</option>
                        </select>
                    </div>

                    @if ($runtimeTelemetryTransport === 'push')
                        <div class="lg:col-span-2">
                            <label class="text-sm font-medium text-gray-700 dark:text-gray-300">Ingest token</label>
                            <input wire:model="runtimeTelemetryToken" type="text" class="mt-1 w-full rounded-xl border-gray-300 text-sm shadow-sm dark:border-white/10 dark:bg-white/5 dark:text-white" />
                            @error('runtimeTelemetryToken')<p class="mt-1 text-sm text-red-600 dark:text-red-400">{{ $message }}</p>@enderror
                        </div>
                    @endif

                    <div class="lg:col-span-2">
                        <label class="text-sm font-medium text-gray-700 dark:text-gray-300">Tags</label>
                        <input wire:model="tagsInput" type="text" placeholder="Comma-separated tags" class="mt-1 w-full rounded-xl border-gray-300 text-sm shadow-sm dark:border-white/10 dark:bg-white/5 dark:text-white" />
                    </div>

                    <div class="lg:col-span-2">
                        <label class="text-sm font-medium text-gray-700 dark:text-gray-300">Description</label>
                        <textarea wire:model="description" rows="4" class="mt-1 w-full rounded-xl border-gray-300 text-sm shadow-sm dark:border-white/10 dark:bg-white/5 dark:text-white"></textarea>
                    </div>
                </div>

                <div class="flex justify-end">
                    <button
                        type="button"
                        wire:click="provision"
                        class="inline-flex items-center justify-center rounded-xl bg-sky-600 px-4 py-2 text-sm font-medium text-white transition hover:bg-sky-500"
                    >
                        Provision Hetzner server
                    </button>
                </div>
            </div>
        </section>
    </div>
</x-filament-panels::page>