<?php

return [
    'runtime_telemetry' => [
        'public_base_url' => env('NODEPILOT_RUNTIME_TELEMETRY_PUBLIC_URL'),
    ],

    'operations' => [
        'compose_project' => env('NODEPILOT_COMPOSE_PROJECT', 'nodepilot'),
        'compose_working_dir' => env('NODEPILOT_COMPOSE_WORKING_DIR', env('IGNITION_LOCAL_SITES_PATH')),
        'services' => [
            'queue' => [
                'label' => 'Queue Worker',
                'compose_service' => 'queue',
                'heartbeat_key' => 'nodepilot:operations:heartbeats:queue:last_processed_at',
                'heartbeat_job_key' => 'nodepilot:operations:heartbeats:queue:last_job_type',
                'healthy_within_seconds' => 120,
            ],
            'scheduler' => [
                'label' => 'Scheduler',
                'compose_service' => 'scheduler',
                'heartbeat_key' => 'nodepilot:operations:heartbeats:scheduler:last_ran_at',
                'healthy_within_seconds' => 90,
            ],
        ],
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
