<x-filament-panels::page>
    <div class="space-y-6">
        <section class="rounded-xl bg-white p-6 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
            <div class="space-y-5">
                <div>
                    <h2 class="text-base font-semibold text-gray-950 dark:text-white">1. Location</h2>
                    <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
                        Start by choosing where the server should live. UpCloud plans are generally available across zones, so this step stays simple and front-loaded.
                    </p>
                </div>

                @if ($this->zoneOptions() === [] || $this->planRows() === [] || $this->templateOptions() === [])
                    <div class="rounded-xl border border-dashed border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-100">
                        Nodepilot could not load the full UpCloud catalog. Confirm that an active UpCloud API token is configured, then refresh the catalog.
                    </div>
                @endif

                <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                    @foreach ($this->zoneCards() as $zoneCode => $zoneCard)
                        @php $zoneSelected = $zone === $zoneCode; @endphp
                        <button
                            type="button"
                            wire:click="selectZone('{{ $zoneCode }}')"
                            class="rounded-xl border px-4 py-4 text-left transition {{ $zoneSelected ? 'border-sky-500 bg-sky-50 ring-2 ring-sky-500/15 dark:bg-sky-500/10' : 'border-gray-200 bg-white dark:border-white/10 dark:bg-gray-900 hover:border-sky-300 hover:bg-gray-50 dark:hover:bg-white/5' }}"
                        >
                            <div class="text-base font-semibold text-gray-950 dark:text-white">{{ $zoneCard['name'] }}</div>
                            <div class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ $zoneCard['region'] }}</div>
                        </button>
                    @endforeach
                </div>

                @error('zone')<p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>@enderror
            </div>
        </section>

        <section class="rounded-xl bg-white p-6 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
            <div class="space-y-5">
                <div>
                    <h2 class="text-base font-semibold text-gray-950 dark:text-white">2. Plan family</h2>
                    <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
                        Choose the broad plan family first, then pick the exact server type from the available UpCloud plans inside that family.
                    </p>
                </div>

                <div class="grid gap-4 lg:grid-cols-3">
                    @foreach ($this->planFamilyCards() as $familyKey => $family)
                        @php $familySelected = $planFamily === $familyKey; @endphp
                        <button
                            type="button"
                            wire:click="selectPlanFamily('{{ $familyKey }}')"
                            class="rounded-xl border px-4 py-4 text-left transition {{ $familySelected ? 'border-sky-500 bg-sky-50 ring-2 ring-sky-500/15 dark:bg-sky-500/10' : 'border-gray-200 bg-white dark:border-white/10 dark:bg-gray-900 hover:border-sky-300 hover:bg-gray-50 dark:hover:bg-white/5' }}"
                        >
                            <div class="text-lg font-semibold text-gray-950 dark:text-white">{{ $family['label'] }}</div>
                            <div class="mt-2 text-sm text-gray-600 dark:text-gray-400">{{ $family['summary'] }}</div>
                        </button>
                    @endforeach
                </div>

                <div class="overflow-x-auto rounded-xl border border-gray-200 dark:border-white/10">
                    <table class="min-w-full table-fixed divide-y divide-gray-200 text-sm dark:divide-white/10">
                        <colgroup>
                            <col class="w-[30%]" />
                            <col class="w-[12%]" />
                            <col class="w-[16%]" />
                            <col class="w-[16%]" />
                            <col class="w-[26%]" />
                        </colgroup>
                        <thead class="bg-gray-50 dark:bg-white/5">
                            <tr class="text-left text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">
                                <th class="px-4 py-3">Server type</th>
                                <th class="px-4 py-3 text-right">vCPU</th>
                                <th class="px-4 py-3 text-right">RAM</th>
                                <th class="px-4 py-3 text-right">Disk</th>
                                <th class="px-4 py-3">Notes</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200 bg-white dark:divide-white/10 dark:bg-gray-900">
                            @forelse ($this->planRows() as $row)
                                <tr
                                    wire:click="selectPlan('{{ $row['code'] }}')"
                                    class="cursor-pointer transition {{ $plan === $row['code'] ? 'bg-sky-100 ring-2 ring-inset ring-sky-500 dark:bg-sky-500/15' : 'hover:bg-gray-50 dark:hover:bg-white/5' }}"
                                >
                                    <td class="px-4 py-3 align-top">
                                        <span class="block font-semibold text-gray-950 dark:text-white">{{ $row['name'] }}</span>
                                        <span class="mt-1 block text-xs text-gray-500 dark:text-gray-400">{{ $row['family_label'] }}</span>
                                    </td>
                                    <td class="px-4 py-3 text-right tabular-nums text-gray-700 dark:text-gray-200">{{ $row['cores'] }}</td>
                                    <td class="px-4 py-3 text-right tabular-nums text-gray-700 dark:text-gray-200">{{ rtrim(rtrim(number_format($row['memory_gb'], 1, '.', ''), '0'), '.') }} GB</td>
                                    <td class="px-4 py-3 text-right tabular-nums text-gray-700 dark:text-gray-200">
                                        @if ($row['storage_gb'] > 0)
                                            {{ $row['storage_gb'] }} GB
                                        @else
                                            Included by attached storage
                                        @endif
                                    </td>
                                    <td class="px-4 py-3 text-gray-700 dark:text-gray-200">
                                        @if ($row['gpu_label'])
                                            {{ $row['gpu_label'] }}
                                        @else
                                            {{ strtoupper($row['storage_type']) }} storage tier
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="5" class="px-4 py-8 text-center text-sm text-gray-500 dark:text-gray-400">
                                        No UpCloud plans are available in the selected family.
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                <div class="rounded-xl border border-gray-200 bg-gray-50 px-4 py-3 text-sm text-gray-700 dark:border-white/10 dark:bg-white/5 dark:text-gray-200">
                    {{ $this->selectedPlanLabel() }}
                </div>

                @error('plan')<p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>@enderror
            </div>
        </section>

        <section class="rounded-xl bg-white p-6 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
            <div class="space-y-5">
                <div>
                    <h2 class="text-base font-semibold text-gray-950 dark:text-white">3. Operating system</h2>
                    <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
                        Pick an OS family first, then the exact version you want cloned from UpCloud's public template catalog.
                    </p>
                </div>

                <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-4">
                    @foreach ($this->templateFamilies() as $familyKey => $family)
                        <section class="rounded-xl border {{ $templateFamily === $familyKey ? 'border-sky-500 bg-sky-50 ring-2 ring-sky-500/15 dark:bg-sky-500/10' : 'border-gray-200 bg-white dark:border-white/10 dark:bg-gray-900' }}">
                            <div class="border-b border-gray-200 px-4 py-4 dark:border-white/10">
                                <button
                                    type="button"
                                    wire:click="selectTemplateFamily('{{ $familyKey }}')"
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
                                        wire:click="selectTemplate('{{ $version['uuid'] }}')"
                                        class="inline-flex items-center rounded-full border px-3 py-1.5 text-xs font-medium transition {{ $version['selected'] ? 'border-sky-600 bg-sky-600 text-white' : 'border-gray-300 bg-white text-gray-700 dark:border-white/10 dark:bg-white/5 dark:text-gray-200' }}"
                                    >
                                        {{ $version['label'] }}
                                    </button>
                                @endforeach
                            </div>
                        </section>
                    @endforeach
                </div>

                <div class="rounded-xl border border-gray-200 bg-gray-50 px-4 py-3 text-sm text-gray-700 dark:border-white/10 dark:bg-white/5 dark:text-gray-200">
                    {{ $this->selectedTemplateLabel() }}
                </div>

                @error('template')<p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>@enderror
            </div>
        </section>

        <section class="rounded-xl bg-white p-6 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
            <div class="space-y-5">
                <div>
                    <h2 class="text-base font-semibold text-gray-950 dark:text-white">4. SSH access</h2>
                    <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
                        Nodepilot sends the selected public key directly to UpCloud during server creation. There is no separate remote SSH-key registry sync step for this provider.
                    </p>
                </div>

                <div>
                    {{ $this->accessForm }}
                </div>
            </div>
        </section>

        <section class="rounded-xl bg-white p-6 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
            <div class="space-y-5">
                <div>
                    <h2 class="text-base font-semibold text-gray-950 dark:text-white">5. Provisioning details</h2>
                    <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
                        Complete the Nodepilot inventory details. The selected location, plan, and OS are summarized here before the create request is sent.
                    </p>
                </div>

                <div class="grid gap-4 md:grid-cols-3">
                    <div class="rounded-xl border border-gray-200 bg-gray-50 px-4 py-3 dark:border-white/10 dark:bg-white/5">
                        <div class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">Location</div>
                        <div class="mt-2 text-sm font-medium text-gray-900 dark:text-white">{{ $this->selectedZoneLabel() }}</div>
                    </div>
                    <div class="rounded-xl border border-gray-200 bg-gray-50 px-4 py-3 dark:border-white/10 dark:bg-white/5">
                        <div class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">Plan</div>
                        <div class="mt-2 text-sm font-medium text-gray-900 dark:text-white">{{ $this->selectedPlanLabel() }}</div>
                    </div>
                    <div class="rounded-xl border border-gray-200 bg-gray-50 px-4 py-3 dark:border-white/10 dark:bg-white/5">
                        <div class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">Operating system</div>
                        <div class="mt-2 text-sm font-medium text-gray-900 dark:text-white">{{ $this->selectedTemplateLabel() }}</div>
                    </div>
                </div>
            </div>
        </section>

        <section class="rounded-xl bg-white p-6 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
            <div class="space-y-5">
                <div>
                    <h2 class="text-base font-semibold text-gray-950 dark:text-white">6. Nodepilot inventory</h2>
                    <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
                        These values define how the new machine is registered in Nodepilot once UpCloud accepts the create request.
                    </p>
                </div>

                <div>
                    {{ $this->detailsForm }}
                </div>

                @if ($this->shouldOfferAutomaticPushAgentInstall())
                    <div>
                        {{ $this->automationForm }}
                    </div>
                @endif

                <div class="flex justify-end">
                    <button
                        type="button"
                        wire:click="provision"
                        class="inline-flex items-center justify-center rounded-xl bg-sky-600 px-4 py-2 text-sm font-medium text-white transition hover:bg-sky-500"
                    >
                        Provision UpCloud server
                    </button>
                </div>
            </div>
        </section>
    </div>
</x-filament-panels::page>