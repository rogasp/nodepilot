<?php

return [
    'command_transport' => [
        'fallback' => 'ssh',
        'preferences' => [
            'server_status' => ['ssh'],
            'docker_container_inventory' => ['ssh'],
            'docker_container_logs' => ['ssh'],
            'docker_container_action' => ['ssh'],
        ],
    ],
];