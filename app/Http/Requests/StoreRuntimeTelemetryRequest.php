<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreRuntimeTelemetryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'uptime_seconds' => ['required', 'integer', 'min:0'],
            'cpu_load_1' => ['required', 'numeric', 'min:0'],
            'cpu_load_5' => ['required', 'numeric', 'min:0'],
            'cpu_load_15' => ['required', 'numeric', 'min:0'],
            'memory_total_mb' => ['required', 'integer', 'min:0'],
            'memory_used_mb' => ['required', 'integer', 'min:0', 'lte:memory_total_mb'],
            'disk_total_kb' => ['required', 'integer', 'min:0'],
            'disk_used_kb' => ['required', 'integer', 'min:0', 'lte:disk_total_kb'],
            'filesystem' => ['required', 'string', 'max:255'],
            'mount_point' => ['required', 'string', 'max:255'],
            'agent_version' => ['nullable', 'string', 'max:255'],
            'settings_revision' => ['nullable', 'string', 'max:255'],
            'collection_duration_ms' => ['nullable', 'integer', 'min:0'],
            'collection_complete' => ['nullable', 'boolean'],
            'collection_errors' => ['nullable', 'array'],
            'collection_errors.*' => ['string', 'max:500'],
            'agent_control_state' => ['nullable', 'string', 'max:255'],
            'agent_previously_paused' => ['nullable', 'boolean'],
        ];
    }
}
