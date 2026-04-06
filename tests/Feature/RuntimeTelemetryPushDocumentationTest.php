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
    }

    public function test_the_reference_agent_posts_to_nodepilot_instead_of_serving_http(): void
    {
        $content = file_get_contents(base_path('docs/examples/runtime-telemetry-agent.py'));

        $this->assertIsString($content);
        $this->assertStringContainsString('/api/servers/', $content);
        $this->assertStringContainsString('Authorization', $content);
        $this->assertStringNotContainsString('HTTPServer', $content);
    }
}