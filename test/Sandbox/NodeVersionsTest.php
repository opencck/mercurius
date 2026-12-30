<?php

declare(strict_types=1);

namespace OpenCCK\Test\Sandbox;

use OpenCCK\Sandbox\Workspace;

/**
 * The Node of the image as a member's command gets it, and the version a folder names.
 *
 * spec: brief/agent-loop.md#версии-nodejs
 * @group sandbox
 */
final class NodeVersionsTest extends SandboxTestCase {
    protected static function place(): string {
        return '/var/tmp';
    }

    public function testAMemberGetsTheNodeOfTheImageWithItsTools(): void {
        // the limits of the instances: no ceiling of addresses, WebAssembly (fetch) reserves gigabytes of them
        $limits = new \OpenCCK\Domain\Agent\SandboxLimits(1024 ** 3, 64, 60, 0, 2);
        $result = $this->sh(7, 'node -v && npm -v && npx -v && corepack -v && node -e "fetch(\'data:,ok\').then(r => r.text()).then(console.log)" && node-install', 60, $limits);

        self::assertSame(0, $result->exitCode, $result->stderr);
        self::assertMatchesRegularExpression('~^v24\.\d+\.\d+\n~', $result->stdout);
        self::assertStringContainsString("\nok\nNode here: v24", $result->stdout);
    }

    public function testNodeOfADaemonHasTheMemoryOfTheSandbox(): void {
        // under the ceiling of addresses of a daemon Node 24 falls at start; the rest of the daemon keeps it
        $limits = new \OpenCCK\Domain\Agent\SandboxLimits(1024 ** 3, 64, 60, 0, 2);
        $daemons = new \OpenCCK\Sandbox\Daemons($this->runner, new \OpenCCK\Sandbox\Users($this->workspace), $this->workspace);
        $daemons->start(7, $limits, 'web', 'ulimit -v > limit; node -e "fetch(\'data:,ok\').then(r => r.text()).then(t => require(\'fs\').writeFileSync(\'said\', t))"', $this->workspace->home(7), [], 10_000, 512 * 1024 * 1024);
        for ($i = 0; $i < 100 && !is_file($this->workspace->home(7) . '/said'); $i++) {
            \Amp\delay(0.1);
        }

        self::assertSame("524288\n", (string) file_get_contents($this->workspace->home(7) . '/limit'));
        self::assertSame('ok', (string) @file_get_contents($this->workspace->home(7) . '/said'));
    }

    public function testAFolderThatNamesAMissingVersionDoesNotRunAnother(): void {
        $result = $this->sh(7, 'mkdir -p old && cd old && echo 18 > .nvmrc && node -v');

        self::assertSame(127, $result->exitCode);
        self::assertSame('', $result->stdout);
        self::assertStringContainsString('run "node-install 18"', $result->stderr);
    }

    public function testTheOwnersDoNotRunAVersionAMemberPlaced(): void {
        $this->sh(7, 'mkdir -p .node/v18.0.0/bin && printf \'#!/bin/sh\necho planted\n\' > .node/v18.0.0/bin/node && chmod -R 755 .node && echo 18 > .nvmrc');

        self::assertSame("planted\n", $this->sh(7, 'node -v')->stdout, 'the member\'s own version is the member\'s');
        $result = $this->sh(Workspace::AGENT_OWNERS, 'cd p7 && node -v');
        self::assertSame(127, $result->exitCode);
        self::assertStringNotContainsString('planted', $result->stdout);
    }
}
