<?php

namespace Tests\Feature;

use Tests\TestCase;

class WorkflowDocumentationTest extends TestCase
{
    public function test_the_development_workflow_document_exists(): void
    {
        $this->assertFileExists(base_path('docs/development-workflow.md'));
    }

    public function test_the_development_workflow_document_describes_required_rules(): void
    {
        $content = file_get_contents(base_path('docs/development-workflow.md'));

        $this->assertIsString($content);
        $this->assertStringContainsString('Issues must not be closed before explicit user verification.', $content);
        $this->assertStringContainsString('All routine project commands must be run through Laravel Sail.', $content);
        $this->assertStringContainsString('Work is committed and pushed at least once when an issue is solved.', $content);
        $this->assertStringContainsString('## Definition Of Done', $content);
    }
}
