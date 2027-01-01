<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

/** A tool of a connected machine. */
final class MachineToolStub implements \OpenCCK\App\Agent\Tool\Tool, \OpenCCK\App\Agent\Tool\NeedsMachine {
    public function __construct(public bool $connected) {}

    public function available(): bool {
        return $this->connected;
    }

    public function definition(): \Mercurius\Llm\ToolDefinition {
        return new \Mercurius\Llm\ToolDefinition('machine_stub', 'Works on a machine.', ['type' => 'object', 'properties' => []]);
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
        return \OpenCCK\App\Agent\Tool\ToolResult::ok('done');
    }
}
