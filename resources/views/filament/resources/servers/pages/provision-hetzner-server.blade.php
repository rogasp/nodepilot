<x-filament-panels::page>
    <div class="space-y-6">
        <section class="rounded-xl bg-white p-6 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
            <div class="space-y-5">
                <div>
                    <h2 class="text-base font-semibold text-gray-950 dark:text-white">1. Server type</h2>
                    <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
                        Choose a category first. Nodepilot preselects the first available architecture for that category, and you can switch architecture afterwards when more than one option exists.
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

                <div class="space-y-4 border-t border-gray-200 pt-5 dark:border-white/10">
                    <div>
                        <h3 class="text-base font-semibold text-gray-950 dark:text-white">2. Location</h3>
                        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
                            Nodepilot chooses the first available location from left to right for the current type filters. Switching location keeps the full server list visible but disables the types Hetzner cannot create there.
                        </p>
                    </div>

                    <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                        @foreach ($this->locationCards() as $locationCode => $locationCard)
                            @php
                                $locationAvailable = $this->isLocationAvailable($locationCode);
                                $locationSelected = $location === $locationCode;
                            @endphp
                            <button
                                type="button"
                                wire:click="selectLocation('{{ $locationCode }}')"
                                @disabled(! $locationAvailable)
                                class="rounded-xl border px-4 py-4 text-left transition {{ $locationSelected ? 'border-sky-500 bg-sky-50 ring-2 ring-sky-500/15 dark:bg-sky-500/10' : 'border-gray-200 bg-white dark:border-white/10 dark:bg-gray-900' }} {{ ! $locationAvailable ? 'cursor-not-allowed opacity-40' : 'hover:border-sky-300 hover:bg-gray-50 dark:hover:bg-white/5' }}"
                            >
                                <div class="text-base font-semibold text-gray-950 dark:text-white">{{ $locationCard['name'] }}</div>
                                <div class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ $locationCard['region'] }}</div>
                                @if (! $locationAvailable)
                                    <div class="mt-3 text-xs font-medium uppercase tracking-wide text-gray-400 dark:text-gray-500">Unavailable for current type</div>
                                @endif
                            </button>
                        @endforeach
                    </div>
                </div>

                <div class="overflow-x-auto rounded-xl border border-gray-200 dark:border-white/10">
                    <table class="min-w-full table-fixed divide-y divide-gray-200 text-sm dark:divide-white/10">
                        <colgroup>
                            <col class="w-[34%]" />
                            <col class="w-[9%]" />
                            <col class="w-[10%]" />
                            <col class="w-[10%]" />
                            <col class="w-[11%]" />
                            <col class="w-[13%]" />
                            <col class="w-[13%]" />
                        </colgroup>
                        <thead class="bg-gray-50 dark:bg-white/5">
                            <tr class="text-left text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">
                                <th class="px-4 py-3">Name</th>
                                <th class="px-4 py-3 text-right">vCPU</th>
                                <th class="px-4 py-3 text-right">RAM</th>
                                <th class="px-4 py-3 text-right">SSD</th>
                                <th class="px-4 py-3 text-right">Traffic</th>
                                <th class="px-4 py-3 text-right">Price/h</th>
                                <th class="px-4 py-3 text-right">Price/mo</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200 bg-white dark:divide-white/10 dark:bg-gray-900">
                            @forelse ($this->getServerTypeRows() as $row)
                                @php $rowAvailable = $row['available_in_location'] ?? false; @endphp
                                <tr
                                    @if ($rowAvailable) wire:click="selectServerType('{{ $row['code'] }}')" @endif
                                    class="transition {{ $serverType === $row['code'] ? 'bg-sky-100 ring-2 ring-inset ring-sky-500 dark:bg-sky-500/15' : 'hover:bg-gray-50 dark:hover:bg-white/5' }} {{ $rowAvailable ? 'cursor-pointer' : 'cursor-not-allowed opacity-45' }}"
                                >
                                    <td class="px-4 py-3 align-top">
                                        <span class="block font-semibold text-gray-950 dark:text-white">{{ $row['name'] }}</span>
                                        <span class="mt-1 block text-xs text-gray-500 dark:text-gray-400">{{ $row['cpu_type_label'] }} / {{ $row['category_label'] }} / {{ $row['architecture_label'] }}</span>
                                        @if (! $rowAvailable && filled($row['unavailable_in_location_label'] ?? null))
                                            <span class="mt-1 block text-xs font-medium uppercase tracking-wide text-rose-600 dark:text-rose-300">{{ $row['unavailable_in_location_label'] }}</span>
                                        @endif
                                    </td>
                                    <td class="px-4 py-3 text-right tabular-nums text-gray-700 dark:text-gray-200">{{ $row['cores'] }}</td>
                                    <td class="px-4 py-3 text-right tabular-nums text-gray-700 dark:text-gray-200">{{ $row['memory_gb'] }} GB</td>
                                    <td class="px-4 py-3 text-right tabular-nums text-gray-700 dark:text-gray-200">{{ $row['disk_gb'] }} GB</td>
                                    <td class="px-4 py-3 text-right tabular-nums text-gray-700 dark:text-gray-200">{{ $row['traffic_tb'] !== null ? rtrim(rtrim(number_format($row['traffic_tb'], 1, '.', ''), '0'), '.') : 'n/a' }} TB</td>
                                    <td class="px-4 py-3 text-right tabular-nums text-gray-700 dark:text-gray-200">{{ $row['price_hourly_gross'] !== null ? 'EUR '.number_format($row['price_hourly_gross'], 3, ',', '') : 'n/a' }}</td>
                                    <td class="px-4 py-3 text-right tabular-nums text-gray-700 dark:text-gray-200">{{ $row['price_monthly_gross'] !== null ? 'EUR '.number_format($row['price_monthly_gross'], 2, '.', '') : 'n/a' }}</td>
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
                    <h2 class="text-base font-semibold text-gray-950 dark:text-white">3. Image</h2>
                    <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
                        Choose either a stock operating system image or a prebuilt Hetzner app image. OS image versions follow the current architecture, and app images reflect the latest app image variants Hetzner currently exposes.
                    </p>
                </div>

                <div class="flex items-center gap-6 border-b border-gray-200 pb-3 dark:border-white/10">
                    @foreach ($this->imageSelectionTypeOptions() as $type => $label)
                        <button
                            type="button"
                            wire:click="selectImageSelectionType('{{ $type }}')"
                            class="border-b-2 px-1 pb-2 text-sm font-medium transition {{ $imageSelectionType === $type ? 'border-sky-600 text-sky-600 dark:text-sky-300' : 'border-transparent text-gray-500 hover:text-gray-800 dark:text-gray-400 dark:hover:text-white' }}"
                        >
                            {{ $label }}
                        </button>
                    @endforeach
                </div>

                @if ($imageSelectionType === 'system')
                    <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-4">
                        @foreach ($this->systemImageFamilies() as $familyKey => $family)
                            <section class="rounded-xl border {{ $imageFamily === $familyKey ? 'border-sky-500 bg-sky-50 ring-2 ring-sky-500/15 dark:bg-sky-500/10' : 'border-gray-200 bg-white dark:border-white/10 dark:bg-gray-900' }}">
                                <div class="border-b border-gray-200 px-4 py-4 dark:border-white/10">
                                    <button
                                        type="button"
                                        wire:click="selectSystemImageFamily('{{ $familyKey }}')"
                                        class="block w-full text-left"
                                    >
                                        <div class="text-lg font-semibold text-gray-950 dark:text-white">{{ $family['name'] }}</div>
                                        <div class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ $family['summary'] }}</div>
                                    </button>
                                </div>
                                <div class="flex flex-wrap gap-2 px-4 py-4">
                                    @foreach ($family['versions'] as $version)
                                        <button
                                            type="button"
                                            wire:click="selectSystemImage('{{ $familyKey }}', '{{ $version['code'] }}')"
                                            class="inline-flex items-center rounded-full border px-3 py-1.5 text-xs font-medium transition {{ $version['selected'] ? 'border-sky-600 bg-sky-600 text-white' : 'border-gray-300 bg-white text-gray-700 dark:border-white/10 dark:bg-white/5 dark:text-gray-200' }}"
                                        >
                                            {{ $version['label'] }}
                                        </button>
                                    @endforeach
                                </div>
                            </section>
                        @endforeach
                    </div>
                @else
                    <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-4">
                        @foreach ($this->appImageCards() as $app)
                            <button
                                type="button"
                                wire:click="selectAppImage('{{ $app['code'] }}')"
                                @disabled(! $app['available'])
                                class="rounded-xl border px-4 py-4 text-left transition {{ $app['selected'] ? 'border-sky-500 bg-sky-50 ring-2 ring-sky-500/15 dark:bg-sky-500/10' : 'border-gray-200 bg-white dark:border-white/10 dark:bg-gray-900' }} {{ ! $app['available'] ? 'cursor-not-allowed opacity-40' : 'hover:border-sky-300 hover:bg-gray-50 dark:hover:bg-white/5' }}"
                            >
                                <div class="text-lg font-semibold text-gray-950 dark:text-white">{{ $app['name'] }}</div>
                                <div class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ $app['summary'] }}</div>
                                <div class="mt-4 text-sm font-medium text-gray-900 dark:text-white">{{ $app['version_label'] }}</div>
                                @if (! $app['available'])
                                    <div class="mt-2 text-xs font-medium uppercase tracking-wide text-gray-400 dark:text-gray-500">Unavailable for current architecture</div>
                                @endif
                            </button>
                        @endforeach
                    </div>
                @endif

                <div class="rounded-xl border border-gray-200 bg-gray-50 px-4 py-3 text-sm text-gray-700 dark:border-white/10 dark:bg-white/5 dark:text-gray-200">
                    {{ $this->selectedImageLabel() }}
                </div>

                @error('image')<p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>@enderror
            </div>
        </section>

        <section class="rounded-xl bg-white p-6 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
            <div class="space-y-5">
                <div>
                    <h2 class="text-base font-semibold text-gray-950 dark:text-white">4. Networking</h2>
                    <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
                        Attach one existing Hetzner private network if you want internal addressing from day one. Nodepilot only shows existing networks and only enables the ones that match the selected location zone.
                    </p>
                </div>

                <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                    <button
                        type="button"
                        wire:click="selectPrivateNetwork('')"
                        class="rounded-xl border px-4 py-4 text-left transition {{ $privateNetworkId === null ? 'border-sky-500 bg-sky-50 ring-2 ring-sky-500/15 dark:bg-sky-500/10' : 'border-gray-200 bg-white dark:border-white/10 dark:bg-gray-900 hover:border-sky-300 hover:bg-gray-50 dark:hover:bg-white/5' }}"
                    >
                        <div class="text-base font-semibold text-gray-950 dark:text-white">No private network</div>
                        <div class="mt-1 text-sm text-gray-500 dark:text-gray-400">Provision with public networking only.</div>
                    </button>

                    @foreach ($this->privateNetworkCards() as $network)
                        <button
                            type="button"
                            wire:click="selectPrivateNetwork('{{ $network['id'] }}')"
                            @disabled(! $network['available'])
                            class="rounded-xl border px-4 py-4 text-left transition {{ $network['selected'] ? 'border-sky-500 bg-sky-50 ring-2 ring-sky-500/15 dark:bg-sky-500/10' : 'border-gray-200 bg-white dark:border-white/10 dark:bg-gray-900' }} {{ ! $network['available'] ? 'cursor-not-allowed opacity-40' : 'hover:border-sky-300 hover:bg-gray-50 dark:hover:bg-white/5' }}"
                        >
                            <div class="text-base font-semibold text-gray-950 dark:text-white">{{ $network['name'] }}</div>
                            <div class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ $network['ip_range'] }}</div>
                            <div class="mt-3 text-xs font-medium uppercase tracking-wide text-gray-400 dark:text-gray-500">{{ strtoupper($network['network_zone']) }} · {{ $network['subnet_count'] }} subnets</div>
                            @if (! $network['available'])
                                <div class="mt-2 text-xs font-medium uppercase tracking-wide text-rose-600 dark:text-rose-300">Unavailable for selected location</div>
                            @endif
                        </button>
                    @endforeach
                </div>

                @if (count($this->privateNetworkCards()) === 0)
                    <div class="rounded-xl border border-dashed border-gray-300 px-4 py-4 text-sm text-gray-600 dark:border-white/10 dark:text-gray-400">
                        No existing Hetzner private networks were found for the active credential.
                    </div>
                @endif

                <div class="rounded-xl border border-gray-200 bg-gray-50 px-4 py-3 text-sm text-gray-700 dark:border-white/10 dark:bg-white/5 dark:text-gray-200">
                    {{ $this->selectedPrivateNetworkLabel() }}
                </div>

                @error('privateNetworkId')<p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>@enderror
            </div>
        </section>

        <section class="rounded-xl bg-white p-6 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
            <div class="space-y-5">
                <div>
                    <h2 class="text-base font-semibold text-gray-950 dark:text-white">5. SSH access</h2>
                    <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
                        Select the Nodepilot-managed SSH key that should be installed on the server. Before provisioning, Nodepilot reuses the matching Hetzner project key when it already exists, or creates it once from the stored public key when it does not.
                    </p>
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
            </div>
        </section>

        <section class="rounded-xl bg-white p-6 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
            <div class="space-y-5">
                <div>
                    <h2 class="text-base font-semibold text-gray-950 dark:text-white">6. Provisioning details</h2>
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
                        <label class="text-sm font-medium text-gray-700 dark:text-gray-300">Location</label>
                        <div class="mt-1 rounded-xl border border-gray-200 bg-gray-50 px-3 py-2 text-sm text-gray-700 dark:border-white/10 dark:bg-white/5 dark:text-gray-200">
                            {{ $this->selectedLocationLabel() }}
                        </div>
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
                        <div class="mt-1 rounded-xl border border-gray-200 bg-gray-50 px-3 py-2 text-sm text-gray-700 dark:border-white/10 dark:bg-white/5 dark:text-gray-200">
                            {{ $this->selectedImageLabel() }}
                        </div>
                        @error('image')<p class="mt-1 text-sm text-red-600 dark:text-red-400">{{ $message }}</p>@enderror
                    </div>

                    <div>
                        <label class="text-sm font-medium text-gray-700 dark:text-gray-300">Private network</label>
                        <div class="mt-1 rounded-xl border border-gray-200 bg-gray-50 px-3 py-2 text-sm text-gray-700 dark:border-white/10 dark:bg-white/5 dark:text-gray-200">
                            {{ $this->selectedPrivateNetworkLabel() }}
                        </div>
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