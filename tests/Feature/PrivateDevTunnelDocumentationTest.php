<?php

namespace Tests\Feature;

use Tests\TestCase;

class PrivateDevTunnelDocumentationTest extends TestCase
{
    public function test_the_private_dev_tunnel_document_exists(): void
    {
        $this->assertFileExists(base_path('docs/private-dev-tunnel.md'));
    }

    public function test_the_private_dev_tunnel_document_describes_the_safe_reverse_ssh_pattern(): void
    {
        $content = file_get_contents(base_path('docs/private-dev-tunnel.md'));

        $this->assertIsString($content);
        $this->assertStringContainsString('127.0.0.1:18080:127.0.0.1:80', $content);
        $this->assertStringContainsString('curl -I http://127.0.0.1:18080', $content);
        $this->assertStringContainsString('0.0.0.0', $content);
        $this->assertStringContainsString('WireGuard', $content);
    }
}
