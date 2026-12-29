<?php

declare(strict_types=1);

namespace OpenCCK\Test\Sandbox;

use OpenCCK\Sandbox\Daemons;
use OpenCCK\Sandbox\SandboxError;
use OpenCCK\Sandbox\Users;

use function Amp\delay;

/**
 * Daemons on real processes: as the user of the context, the log written by that user and turned over at its size,
 * the secret in the environment only, SIGTERM to the session and everything it started gone after a stop.
 *
 * spec: brief/agent-loop.md#службы-песочницы
 * @group sandbox
 */
final class DaemonsTest extends SandboxTestCase {
    private Daemons $daemons;

    protected function setUp(): void {
        parent::setUp();
        $this->daemons = new Daemons($this->runner, new Users($this->workspace), $this->workspace);
    }

    protected function tearDown(): void {
        $this->daemons->stopAll();
        parent::tearDown();
    }

    public function testADaemonRunsAsTheUserAndWritesItsLog(): void {
        $this->daemons->start(911, self::limits(), 'echoer', 'while true; do echo "tick:$(id -u):$TOKEN_X:$MERCURIUS_DAEMON_SOCKET"; sleep 0.2; done', $this->workspace->home(911), ['TOKEN_X' => 'v1'], 10_000, 0);
        delay(1.5);

        $log = $this->daemons->tail(911, self::limits(), 'echoer', 2000);
        self::assertStringContainsString('tick:' . $this->workspace->uid(911) . ':v1:', $log);
        self::assertStringContainsString('.mercurius/daemons/echoer.sock', $log);
        self::assertTrue($this->daemons->list(911)[0]['running'] ?? false);
        $logOwner = $this->sh(911, 'stat -c %u .mercurius/daemons/echoer.log')->stdout;
        self::assertSame((string) $this->workspace->uid(911), trim($logOwner), 'the log is the user\'s own file');
        self::assertStringNotContainsString('v1', $this->sh(912, 'ps -eo args 2>/dev/null || true')->stdout, 'the secret is not in the arguments');
    }

    public function testTheLogTurnsOverAtItsSize(): void {
        $this->daemons->start(913, self::limits(), 'noisy', 'yes 0123456789 | head -c 50000; sleep 30', $this->workspace->home(913), [], 10_000, 0);
        delay(2.0);

        $size = (int) trim($this->sh(913, 'stat -c %s .mercurius/daemons/noisy.log')->stdout);
        self::assertLessThanOrEqual(10_000 + 65_536, $size);
        self::assertSame('0', trim($this->sh(913, 'test -f .mercurius/daemons/noisy.log.1; echo $?')->stdout), 'one older copy is kept');
    }

    public function testAStopEndsTheDaemonAndWhatItStarted(): void {
        $this->daemons->start(914, self::limits(), 'parent', 'sleep 300 & sleep 300', $this->workspace->home(914), [], 10_000, 0);
        $uid = (string) $this->workspace->uid(914);
        // on a busy machine the start takes longer
        for ($i = 0, $seen = ''; $i < 20 && $seen === ''; $i++) {
            delay(0.4);
            $seen = trim($this->sh(915, "ps -o pid= -u $uid 2>/dev/null || pgrep -u $uid sleep || true")->stdout);
        }
        self::assertNotSame('', $seen);

        self::assertTrue($this->daemons->stop(914, 'parent'));
        delay(0.5);
        self::assertSame(0, self::processesOf((int) $uid), 'nothing of it is left');
        self::assertSame([], $this->daemons->list(914));
    }

    public function testANameWithAPathIsRefused(): void {
        $this->expectException(SandboxError::class);
        $this->daemons->start(916, self::limits(), '../x', 'sleep 1', $this->workspace->home(916), [], 10_000, 0);
    }

    /** spec: brief/agent-loop.md#сеть-служб — a member cannot change the rules: nft needs NET_ADMIN, which commands do not have */
    public function testAMemberCannotRunNft(): void {
        $result = $this->sh(917, 'nft list ruleset 2>&1; echo "exit=$?"');
        self::assertStringNotContainsString('exit=0', $result->stdout);
        self::assertStringNotContainsString('mercurius_daemons', $result->stdout);
    }

    /** spec: brief/agent-loop.md#точка-входа-служб — the socket answers the daemon, not another command of its user */
    public function testTheEntranceAnswersOnlyAProcessOfTheDaemon(): void {
        $entrance = new \OpenCCK\Sandbox\DaemonEntrance($this->daemons->rootOf(...));
        $this->daemons->useEntrance($entrance);
        $ask = 'python3 -c \'import os,socket;s=socket.socket(socket.AF_UNIX);s.connect(os.environ["MERCURIUS_ENTRY"]);s.sendall(b"{\\"method\\":\\"message\\",\\"params\\":{\\"text\\":\\"hi\\"}}\\n");print(s.recv(4096).decode())\'';
        $this->daemons->start(918, self::limits(), 'questioner', $ask . '; sleep 30', $this->workspace->home(918), [], 10_000, 0);
        $calls = $entrance->take(5.0);
        $first = $calls[0] ?? null;
        self::assertNotNull($first);
        self::assertSame(918, $first['holder']);
        $entrance->answer($first['id'], ['ok' => true, 'message' => '42']);
        delay(1.0);
        self::assertStringContainsString('"message":"42"', $this->daemons->tail(918, self::limits(), 'questioner', 2000));

        $path = \OpenCCK\Sandbox\DaemonEntrance::DIR . '/918-questioner.sock';
        $other = $this->sh(918, 'python3 -c \'import socket;s=socket.socket(socket.AF_UNIX);s.connect("' . $path . '");s.sendall(b"{}\\n");print(s.recv(4096).decode())\'');
        self::assertStringContainsString('not this daemon', $other->stdout, 'a command of the same user is not the daemon');
    }

    /** How many processes a uid has, from /proc as root sees it. */
    private static function processesOf(int $uid): int {
        $count = 0;
        $entries = scandir('/proc');
        foreach ($entries === false ? [] : $entries as $entry) {
            if (!ctype_digit($entry)) {
                continue;
            }
            $status = @file_get_contents('/proc/' . $entry . '/status');
            if ($status !== false && preg_match('/^Uid:\s+(\d+)/m', $status, $m) === 1 && (int) $m[1] === $uid) {
                $count++;
            }
        }
        return $count;
    }
}
