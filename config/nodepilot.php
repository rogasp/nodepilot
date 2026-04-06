<?php

return [
    'runtime_telemetry' => [
        'public_base_url' => env('NODEPILOT_RUNTIME_TELEMETRY_PUBLIC_URL'),
    ],

    'command_transport' => [
        'fallback' => 'ssh',
        'preferences' => [
            'runtime_telemetry' => ['ssh'],
            'server_status' => ['ssh'],
            'docker_container_inventory' => ['ssh'],
            'docker_container_logs' => ['ssh'],
            'docker_container_action' => ['ssh'],
        ],
    ],
];