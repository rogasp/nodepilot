<?php

namespace Tests\Feature;

use Tests\TestCase;

class RuntimeTelemetryPushDocumentationTest extends TestCase
{
    public function test_the_runtime_telemetry_push_document_describes_the_nodepilot_ingest_endpoint(): void
    {
        $content = file_get_contents(base_path('docs/runtime-telemetry-agent.md'));

        $this->assertIsString($content);
        $this->assertStringContainsString('POST /api/servers/{server-slug}/runtime-telemetry', $content);
        $this->assertStringContainsString('Push agent to Nodepilot', $content);
        $this->assertStringContainsString('does not require the monitored server to expose a public listener', $content);
        $this->assertStringContainsString('systemctl enable nodepilot-runtime-telemetry-agent.service', $content);
        $this->assertStringContainsString('restart the existing service if it is already running', $content);
        $this->assertStringContainsString('Debian', $content);
        $this->assertStringContainsString('Fedora', $content);
        $this->assertStringContainsString('openSUSE', $content);
        $this->assertStringContainsString('/etc/os-release', $content);
        $this->assertStringContainsString('agent_version', $content);
        $this->assertStringContainsString('settings_revision', $content);
        $this->assertStringContainsString('/run/nodepilot-runtime-telemetry-agent/state.json', $content);
        $this->assertStringContainsString('/etc/nodepilot/runtime-telemetry-agent.env', $content);
        $this->assertStringContainsString('NODEPILOT_RUNTIME_TELEMETRY_PUBLIC_URL', $content);
        $this->assertStringContainsString('https://rogasp.ngrok.dev', $content);
        $this->assertStringContainsString('first installation can be bootstrapped directly from the Nodepilot UI over SSH as `root`', $content);
        $this->assertStringContainsString('Install Push Agent', $content);
    }

    public function test_the_installable_agent_posts_to_nodepilot(): void
    {
        $content = file_get_contents(base_path('scripts/runtime-telemetry-agent/nodepilot-runtime-telemetry-agent.py'));

        $this->assertIsString($content);
        $this->assertStringContainsString('/api/servers/', $content);
        $this->assertStringContainsString('AGENT_VERSION', $content);
        $this->assertStringContainsString('STATE_PATH', $content);
        $this->assertStringContainsString('Authorization', $content);
        $this->assertStringContainsString('Push failed with HTTP', $content);
        $this->assertStringContainsString('control_state', $content);
        $this->assertStringContainsString('settings_revision', $content);
        $this->assertStringContainsString('compute_failure_backoff', $content);
        $this->assertStringContainsString('ngrok-skip-browser-warning', $content);
        $this->assertStringContainsString('NodepilotRuntimeTelemetryAgent/1.0', $content);
    }

    public function test_the_install_bundle_includes_a_systemd_service_and_installer(): void
    {
        $service = file_get_contents(base_path('scripts/runtime-telemetry-agent/nodepilot-runtime-telemetry-agent.service'));
        $installer = file_get_contents(base_path('scripts/runtime-telemetry-agent/install.sh'));

        $this->assertIsString($service);
        $this->assertIsString($installer);
        $this->assertStringContainsString('EnvironmentFile=/etc/nodepilot/runtime-telemetry-agent.env', $service);
        $this->assertStringContainsString('RuntimeDirectory=nodepilot-runtime-telemetry-agent', $service);
        $this->assertStringContainsString('Restart=always', $service);
        $this->assertStringContainsString('source /etc/os-release', $installer);
        $this->assertStringContainsString('dnf upgrade -y', $installer);
        $this->assertStringContainsString('zypper --non-interactive update', $installer);
        $this->assertStringContainsString('--package-upgrade|--apt-upgrade', $installer);
        $this->assertStringContainsString('Unsupported Linux distribution for Nodepilot bootstrap.', $installer);
        $this->assertStringContainsString('systemctl enable nodepilot-runtime-telemetry-agent.service', $installer);
        $this->assertStringContainsString('systemctl restart nodepilot-runtime-telemetry-agent.service', $installer);
        $this->assertStringContainsString('systemctl start nodepilot-runtime-telemetry-agent.service', $installer);
        $this->assertStringContainsString('NODEPILOT_RUNTIME_TELEMETRY_TOKEN', $installer);
    }
}
