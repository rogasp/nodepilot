<?php

namespace Tests\Feature;

use Tests\TestCase;

class RefreshProfileDocumentationTest extends TestCase
{
    public function test_the_refresh_profiles_document_exists(): void
    {
        $this->assertFileExists(base_path('docs/refresh-profiles.md'));
    }

    public function test_the_refresh_profiles_document_describes_fast_slow_and_manual_paths(): void
    {
        $content = file_get_contents(base_path('docs/refresh-profiles.md'));

        $this->assertIsString($content);
        $this->assertStringContainsString('Fast Runtime Profile', $content);
        $this->assertStringContainsString('Inventory Profile', $content);
        $this->assertStringContainsString('Capability Profile', $content);
        $this->assertStringContainsString('Manual Full Probe', $content);
        $this->assertStringContainsString('Test Connection', $content);
        $this->assertStringContainsString('every `1 minute`', $content);
        $this->assertStringContainsString('every `10 minutes`', $content);
        $this->assertStringContainsString('every `60 minutes`', $content);
        $this->assertStringContainsString('RefreshRuntimeTelemetryJob', $content);
    }
}
