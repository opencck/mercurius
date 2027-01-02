<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent;

use OpenCCK\App\Agent\GrantKeys;
use OpenCCK\App\Agent\Tool\Self\SetModelRoleTool;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Test\Support\FakeKeyedTool;
use OpenCCK\Test\Support\FakeTool;
use PHPUnit\Framework\TestCase;

/**
 * Which saved grants let a call run.
 *
 * spec: brief/agent-loop.md#разрешения-навсегда
 */
final class GrantKeysTest extends TestCase {
    public function testEveryCallHasAKeyItsOwnOrOfTheToolAsAWhole(): void {
        $own = GrantKeys::of(new FakeKeyedTool('send', 'send:x'), [], 'send');
        self::assertSame('send:x', $own->exact);
        self::assertSame(['send:x', 'tool:send', 'scope:job:5', 'job:5|send:x'], $own->candidates('send', ['job:5']));

        $none = GrantKeys::of(new FakeTool('wipe', DangerClass::Irreversible), [], 'wipe');
        self::assertSame('tool:wipe', $none->exact);
        self::assertSame(['tool:wipe'], $none->candidates('wipe', []));
    }

    public function testWhatStaysApartIsCoveredOnlyByItsOwnKey(): void {
        $never = GrantKeys::of(new FakeKeyedTool('ssh_run', 'ssh-hardline:v2:base:abc'), [], 'ssh_run');

        self::assertTrue($never->strict);
        self::assertSame(['ssh-hardline:v2:base:abc', 'job:5|ssh-hardline:v2:base:abc'], $never->candidates('ssh_run', ['job:5']), 'no grant of the tool or of a scope covers it');
    }

    /** spec: brief/connections.md#команды-на-машине — no scope or tool grant reaches raised rights, "never" or someone else's machine */
    public function testMachineKeysThatStayApart(): void {
        foreach (['machine-hardline:v1:cmd:3:abc', 'machine-sudo:v1:cmd:3:abc', 'machine-held:machine:v1:cmd:3:abc'] as $key) {
            $keys = GrantKeys::of(new FakeKeyedTool('machine_run', $key), [], 'machine_run');
            self::assertTrue($keys->strict, $key);
            self::assertNotContains('tool:machine_run', $keys->candidates('machine_run', ['project:8']));
            self::assertNotContains('scope:project:8', $keys->candidates('machine_run', ['project:8']));
        }
    }

    public function testAWiderGrantOfTheToolStandsNextToTheExactOne(): void {
        $stores = new \OpenCCK\Test\Support\InMemoryModelStores();
        $keys = GrantKeys::of(new SetModelRoleTool(new \OpenCCK\App\Agent\Model\ModelRoles($stores, $stores)), ['role' => 'cheap', 'model' => 'a/b'], 'set_model_role');

        self::assertSame('model-role:cheap:a/b', $keys->exact);
        self::assertSame('model-role-any:cheap', $keys->wide[0] ?? null);
        self::assertContains('model-role-any:cheap', $keys->candidates('set_model_role', []));
    }

    /**
     * A ban saved before the prefixes were renamed, and not moved, still meets the call: the key of the call is also
     * given in its old form. A strict key in the old form stays strict.
     *
     * spec: brief/agent-loop.md#запреты
     */
    public function testAnOldFormOfAKeyStillMeetsItsBan(): void {
        self::assertSame(
            ['ssh-never:v2:base:abc', 'job:5|machine-never:v1:x', 'area:job:5', 'owners-area:tool:read_file', 'file-write-never:db:/etc/cron:write:1', 'machine-held:machine-never:v1:3:x'], // glossary: old name
            GrantKeys::oldForms(['ssh-hardline:v2:base:abc', 'job:5|machine-hardline:v1:x', 'scope:job:5', 'agent-owners-scope:tool:read_file', 'file-write-hardline:db:/etc/cron:write:1', 'machine-held:machine-hardline:v1:3:x', 'tool:send', 'ssh:v2:base:abc']),
        );
        foreach (['ssh-hardline:', 'ssh-never:', 'machine-hardline:', 'machine-never:', 'file-write-hardline:', 'file-write-never:', 'agent-owners-scope:', 'owners-area:'] as $prefix) { // glossary: old name
            self::assertTrue(GrantKeys::strict($prefix . 'x'), $prefix);
            $keys = GrantKeys::of(new FakeKeyedTool('ssh_run', $prefix . 'x'), [], 'ssh_run');
            $candidates = $keys->candidates('ssh_run', ['job:5']);
            self::assertNotContains('tool:ssh_run', $candidates, $prefix . ': a grant of the tool does not cover it');
            self::assertNotContains('scope:job:5', $candidates, $prefix . ': a grant of the scope does not cover it');
        }

        $ban = new \OpenCCK\Domain\Agent\Ban(1, null, '', 'ssh-n*');
        self::assertFalse($ban->covers(['ssh-hardline:v2:base:abc']), 'the pattern cuts the old prefix');
        self::assertTrue($ban->covers([...['ssh-hardline:v2:base:abc'], ...GrantKeys::oldForms(['ssh-hardline:v2:base:abc'])]), 'the old form meets it');
    }

    public function testLabelsSayWhatAKeyAllows(): void {
        self::assertSame('любой вызов wipe', GrantKeys::label('tool:wipe'));
        self::assertSame('всё в охвате job:5', GrantKeys::label('scope:job:5'));
        self::assertSame('POST на a.example.com', GrantKeys::label('http:POST a.example.com'));
        self::assertSame('git-push:origin', GrantKeys::label('git-push:origin'), 'a key with no words of its own is shown as it is');
    }

    /** spec: brief/agent-loop.md#все-в-проекте — a list of what is covered: any other key stays outside */
    public function testTheGrantOfAProjectCoversOnlyItsWork(): void {
        foreach (['cmd:abc', 'exec-outward:git', 'git-push:host/x', 'upload:host', 'http:POST host', 'http-any:host', 'folder:x', 'browser-script:site', 'machine-folder:3:D:\\game'] as $key) {
            self::assertContains('scope:project:5', GrantKeys::of(new FakeKeyedTool('t', $key), [], 't')->candidates('t', ['project:5']), $key);
        }
        foreach (['settings-any', 'settings:set:X', 'member-policy:3', 'member-role:3', 'message:telegram:1', 'ssh-any:prod', 'ssh-key:x', 'sql-write:a:b:c', 'cmd-secret:x', 'http-secret:x', 'git-secret:x', 'addr:10.0.0.1', 'machine-file:3:C:\\x', 'machine-any:3', 'machine-connect:project:5', 'tool-grant:x', 'mail:a:b', 'project:edit:5', 'mcp:a:b', 'daemon:x', 'something-new:x'] as $key) {
            self::assertNotContains('scope:project:5', GrantKeys::of(new FakeKeyedTool('t', $key), [], 't')->candidates('t', ['project:5']), $key);
        }
        self::assertContains('scope:job:7', GrantKeys::of(new FakeKeyedTool('t', 'mcp:a:b'), [], 't')->candidates('t', ['job:7']), 'the grant of a job is as it was');
    }
}
