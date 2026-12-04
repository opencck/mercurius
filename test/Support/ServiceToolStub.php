<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

/** A tool of the media-docs module. */
final class ServiceToolStub implements \OpenCCK\App\Agent\Tool\Tool, \OpenCCK\App\Agent\Tool\NeedsService {
    public function service(): string {
        return 'media-docs';
    }

    public function definition(): \Mercurius\Llm\ToolDefinition {
        return new \Mercurius\Llm\ToolDefinition('docs', 'docs', ['type' => 'object', 'properties' => []]);
    }

    public function danger(array $args): \OpenCCK\Domain\Agent\DangerClass {
        return \OpenCCK\Domain\Agent\DangerClass::Read;
    }

    public function untrusted(): bool {
        return false;
    }

    public function timeout(): int {
        return 30;
    }

    public function execute(array $args, \OpenCCK\App\Agent\Tool\ToolContext $context): \OpenCCK\App\Agent\Tool\ToolResult {
        return \OpenCCK\App\Agent\Tool\ToolResult::ok('docs');
    }
}
