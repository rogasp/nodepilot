<div class="space-y-4">
    <div class="rounded-lg border border-warning-200 bg-warning-50 px-4 py-3 text-sm text-warning-900">
        Review provider-backed servers found by background inventory sync. Adding one creates a normal Nodepilot server record using the first active SSH key and a default environment of PROD.
    </div>

    @if ($servers === [])
        <div class="rounded-lg border border-gray-200 bg-white px-4 py-6 text-sm text-gray-600">
            No discovered servers are waiting for review.
        </div>
    @else
        <div class="space-y-3">
            @foreach ($servers as $server)
                <div class="rounded-lg border border-gray-200 bg-white px-4 py-4 shadow-sm" wire:key="discovered-provider-server-{{ $server['id'] }}">
                    <div class="flex flex-col gap-3 lg:flex-row lg:items-start lg:justify-between">
                        <div class="space-y-2">
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="text-sm font-semibold text-gray-950">{{ $server['name'] }}</span>
                                <span class="rounded-full bg-gray-100 px-2 py-0.5 text-xs font-medium text-gray-700">{{ $server['provider'] }}</span>
                                @if ($server['status'] !== null)
                                    <span class="rounded-full bg-gray-100 px-2 py-0.5 text-xs text-gray-600">{{ $server['status'] }}</span>
                                @endif
                            </div>

                            <div class="grid gap-1 text-sm text-gray-600">
                                <div>IP address: {{ $server['host'] ?? 'Unavailable' }}</div>
                                <div>Location: {{ $server['location'] ?? 'Unknown' }}</div>
                                @if ($server['image'] !== null)
                                    <div>Image: {{ $server['image'] }}</div>
                                @endif
                            </div>

                            @if ($server['reason'] !== null)
                                <div class="text-xs text-danger-700">{{ $server['reason'] }}</div>
                            @endif
                        </div>

                        <div class="flex flex-col gap-2 sm:flex-row">
                            <button
                                type="button"
                                wire:click="addDiscoveredServer('{{ $server['id'] }}', 'ssh')"
                                @disabled(! $server['actionable'])
                                class="inline-flex items-center justify-center rounded-md bg-gray-900 px-3 py-2 text-sm font-medium text-white transition hover:bg-gray-800 disabled:cursor-not-allowed disabled:bg-gray-300"
                            >
                                Add SSH Only
                            </button>
                            <button
                                type="button"
                                wire:click="addDiscoveredServer('{{ $server['id'] }}', 'push')"
                                @disabled(! $server['actionable'])
                                class="inline-flex items-center justify-center rounded-md bg-primary-600 px-3 py-2 text-sm font-medium text-white transition hover:bg-primary-500 disabled:cursor-not-allowed disabled:bg-gray-300"
                            >
                                Add with Push Script
                            </button>
                        </div>
                    </div>
                </div>
            @endforeach
        </div>
    @endif
</div>