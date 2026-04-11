<?php

namespace Tests\Feature;

use Tests\TestCase;

class BackgroundRefreshDocumentationTest extends TestCase
{
    public function test_the_background_refresh_document_exists(): void
    {
        $this->assertFileExists(base_path('docs/background-refresh.md'));
    }

    public function test_the_background_refresh_document_describes_the_initial_scheduler_strategy(): void
    {
        $content = file_get_contents(base_path('docs/background-refresh.md'));

        $this->assertIsString($content);
        $this->assertStringContainsString('every `30 seconds`', $content);
        $this->assertStringContainsString('every `1 minute`', $content);
        $this->assertStringContainsString('every `15 minutes`', $content);
        $this->assertStringContainsString('SyncProviderInventoryJob', $content);
        $this->assertStringContainsString('RefreshServerStatusJob', $content);
        $this->assertStringContainsString('RefreshRuntimeTelemetryJob', $content);
        $this->assertStringContainsString('deleted at the provider', $content);
        $this->assertStringContainsString('queue worker', $content);
        $this->assertStringContainsString('schedule:run', $content);
        $this->assertStringContainsString('Test Connection', $content);
        $this->assertStringContainsString('operations monitor', $content);
    }
}
