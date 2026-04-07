<x-filament-panels::page>
    <div class="space-y-6">
        <section class="rounded-xl bg-white p-6 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
            <div class="space-y-5">
                <div>
                    <h2 class="text-base font-semibold text-gray-950 dark:text-white">1. Server type</h2>
                    <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
                        Choose resource type, then category, then architecture. Options that do not exist in the current combination are disabled automatically.
                    </p>
                </div>

                <div class="grid gap-4 lg:grid-cols-2">
                    @foreach ($this->serverTypeGroups() as $cpuType => $group)
                        <section class="rounded-xl border {{ $cpuTypeFilter === $cpuType ? 'border-sky-500 ring-2 ring-sky-500/15' : 'border-gray-200 dark:border-white/10' }} bg-gray-50 dark:bg-white/5">
                            <div class="border-b border-gray-200 px-4 py-3 text-center text-sm font-semibold text-gray-950 dark:border-white/10 dark:text-white">
                                {{ $group['name'] }}
                            </div>

                            <div class="grid gap-4 p-4 {{ count($group['categories']) > 1 ? 'lg:grid-cols-2' : '' }}">
                                @foreach ($group['categories'] as $category)
                                    @php
                                        $categoryAvailable = $this->isCategoryAvailable($cpuType, $category);
                                        $categorySelected = $this->isCategorySelected($cpuType, $category);
                                    @endphp
                                    <section class="rounded-xl border {{ $categorySelected ? 'border-sky-500 bg-sky-50 ring-2 ring-sky-500/15 dark:bg-sky-500/10' : 'border-gray-200 bg-white dark:border-white/10 dark:bg-gray-900' }} {{ ! $categoryAvailable ? 'opacity-50' : '' }}">
                                        <div class="px-4 py-4">
                                            <button
                                                type="button"
                                                wire:click="selectCategory('{{ $cpuType }}', '{{ $category }}')"
                                                @disabled(! $categoryAvailable)
                                                class="block w-full text-left {{ ! $categoryAvailable ? 'cursor-not-allowed' : '' }}"
                                            >
                                                <div class="text-lg font-semibold text-gray-950 dark:text-white">{{ $this->categoryFilterOptions()[$category] }}</div>
                                            </button>
                                            <div class="mt-3 text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Architecture</div>
                                            <div class="mt-2 flex flex-wrap gap-3">
                                                @foreach ($this->architectureFilterOptions() as $architecture => $architectureLabel)
                                                    @php
                                                        $architectureAvailable = $this->isArchitectureAvailable($cpuType, $category, $architecture);
                                                        $architectureSelected = $categorySelected && $architectureFilter === $architecture;
                                                    @endphp
                                                    <button
                                                        type="button"
                                                        wire:click.stop="selectArchitecture('{{ $cpuType }}', '{{ $category }}', '{{ $architecture }}')"
                                                        @disabled(! $architectureAvailable)
                                                        class="inline-flex items-center rounded-full border px-3 py-1.5 text-xs font-medium transition {{ $architectureSelected ? 'border-sky-600 bg-sky-600 text-white' : 'border-gray-300 bg-white text-gray-700 dark:border-white/10 dark:bg-white/5 dark:text-gray-200' }} {{ ! $architectureAvailable ? 'cursor-not-allowed opacity-40' : '' }}"
                                                    >
                                                        {{ $architectureLabel }}
                                                    </button>
                                                @endforeach
                                            </div>
                                        </div>
                                    </section>
                                @endforeach
                            </div>
                        </section>
                    @endforeach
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
                                            class="grid w-full grid-cols-[minmax(180px,2fr)_90px_90px_90px_110px_110px_110px] gap-0 text-left transition {{ $serverType === $row['code'] ? 'bg-sky-100 ring-2 ring-inset ring-sky-500 dark:bg-sky-500/15' : 'hover:bg-gray-50 dark:hover:bg-white/5' }}"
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