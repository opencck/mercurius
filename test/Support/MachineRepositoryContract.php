<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use OpenCCK\App\Machine\EnrollCode;
use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Domain\Repository\MachineRepository;

/**
 * Behaviour of the registry of machines and their connect codes, run on the in-memory fake locally and on PostgreSQL
 * on the server.
 *
 * spec: brief/connections.md#регистрация-машины
 */
abstract class MachineRepositoryContract extends AsyncTestCase {
    protected MachineRepository $machines;
    /** two members that exist in the store under test */
    protected int $first;
    protected int $second;
    /** a project that exists in the store under test */
    protected int $project;
    /** a value unique to the run */
    protected string $salt;

    private function add(int $member, ?int $project, string $name, string $status = Machine::ACTIVE, string $role = Machine::TYPE_MACHINE): Machine {
        return $this->machines->add($member, $project, $name . $this->salt, $role, 'SHA256:' . bin2hex(random_bytes(32)), "-----BEGIN PUBLIC KEY-----\nx\n-----END PUBLIC KEY-----\n", ['os' => 'linux', 'arch' => 'amd64', 'host' => 'box', 'user' => 'me'], $status, 'chat-1', null);
    }

    public function testAddedMachineIsFoundByFingerprintAndNumber(): void {
        $m = $this->add($this->first, null, 'laptop');

        self::assertGreaterThan(0, $m->id);
        self::assertSame($m->id, $this->machines->byFingerprint($m->fingerprint)?->id);
        $found = $this->machines->byId($m->id);
        self::assertNotNull($found);
        self::assertSame(['laptop' . $this->salt, Machine::ACTIVE, Machine::TYPE_MACHINE, 'linux', 'chat-1', null], [$found->name, $found->status, $found->type, $found->info['os'], $found->chatId, $found->projectId]);
        self::assertNull($this->machines->byFingerprint('SHA256:' . bin2hex(random_bytes(32))));
    }

    /**
     * @param list<Machine> $list
     * @return list<int>
     */
    private static function ids(array $list): array {
        $out = [];
        foreach ($list as $m) {
            $out[] = $m->id;
        }
        return $out;
    }

    public function testContextsDoNotSeeEachOther(): void {
        $own = $this->add($this->first, null, 'own');
        $project = $this->add($this->first, $this->project, 'proj');
        $other = $this->add($this->second, null, 'other');

        self::assertContains($own->id, self::ids($this->machines->inContext($this->first, null)));
        self::assertNotContains($project->id, self::ids($this->machines->inContext($this->first, null)));
        self::assertNotContains($other->id, self::ids($this->machines->inContext($this->first, null)));
        self::assertContains($project->id, self::ids($this->machines->inContext($this->first, $this->project)));
        self::assertNotContains($own->id, self::ids($this->machines->inContext($this->first, $this->project)));
    }

    public function testADesktopDeviceIsNotAMachineOfTheTools(): void {
        $desk = $this->add($this->first, null, 'desk', Machine::ACTIVE, Machine::TYPE_CHAT);

        self::assertNotContains($desk->id, self::ids($this->machines->inContext($this->first, null)), 'tools do not see it');
        self::assertContains($desk->id, self::ids($this->machines->live()), 'the list of devices does');
    }

    public function testACodeServesOnlyItsRole(): void {
        $hash = hash('sha256', 'role code' . $this->salt);
        $this->machines->addCode($hash, $this->first, null, 'ws:p1', null, 600, Machine::TYPE_CHAT);

        self::assertNull($this->machines->spendCode($hash, Machine::TYPE_MACHINE), 'a machine cannot take a desktop code');
        self::assertSame(1, $this->machines->liveCodesOf($this->first, Machine::TYPE_CHAT));
        self::assertSame(0, $this->machines->liveCodesOf($this->first, Machine::TYPE_MACHINE) - $this->machines->liveCodesOf($this->first), 'counted apart');
        self::assertSame($this->first, $this->machines->spendCode($hash, Machine::TYPE_CHAT)['memberId'] ?? null, 'and it is still there for the desktop');
    }

    public function testACodeBoundToAKeyServesOnlyThatKey(): void {
        $hash = hash('sha256', 'bound code' . $this->salt);
        $this->machines->addCode($hash, $this->first, null, 'ws:p1', null, 600, Machine::TYPE_CHAT, 'SHA256:aaaa', 'miniapp');

        self::assertNull($this->machines->spendCode($hash, Machine::TYPE_CHAT, 'SHA256:bbbb'), 'another key');
        self::assertNull($this->machines->peekCode($hash, Machine::TYPE_CHAT, 'SHA256:bbbb'), 'nor is it shown to another key');
        self::assertSame($this->first, $this->machines->peekCode($hash, Machine::TYPE_CHAT, 'SHA256:aaaa'), 'a look does not spend it');
        self::assertSame($this->first, $this->machines->spendCode($hash, Machine::TYPE_CHAT, 'SHA256:aaaa')['memberId'] ?? null);
        self::assertNull($this->machines->peekCode($hash, Machine::TYPE_CHAT, 'SHA256:aaaa'), 'a spent code is gone');
    }

    /** Every way of signing in keeps its codes: the store takes each source the code knows, and no other. */
    public function testEverySourceOfACodeIsKept(): void {
        foreach (EnrollCode::SOURCES as $i => $source) {
            $hash = hash('sha256', 'source ' . $source . $this->salt);
            $this->machines->addCode($hash, $this->first, null, 'ws:p1', null, 600, Machine::TYPE_CHAT, 'SHA256:k' . $i, $source);
            self::assertSame($this->first, $this->machines->spendCode($hash, Machine::TYPE_CHAT, 'SHA256:k' . $i)['memberId'] ?? null, $source);
        }
    }

    public function testEarlierCodesOfASourceAreDropped(): void {
        $old = hash('sha256', 'old miniapp' . $this->salt);
        $server = hash('sha256', 'server code' . $this->salt);
        $this->machines->addCode($old, $this->second, null, 'ws:p2', null, 600, Machine::TYPE_CHAT, 'SHA256:aaaa', 'miniapp');
        $this->machines->addCode($server, $this->second, null, 'ws:p2', null, 600, Machine::TYPE_CHAT);

        $this->machines->dropCodes($this->second, Machine::TYPE_CHAT, 'miniapp');

        self::assertNull($this->machines->spendCode($old, Machine::TYPE_CHAT, 'SHA256:aaaa'));
        self::assertNotNull($this->machines->spendCode($server, Machine::TYPE_CHAT), 'a code of the server command stays');
    }

    public function testStatusMovesForwardOnly(): void {
        $m = $this->add($this->first, null, 'p', Machine::PENDING);

        self::assertTrue($this->machines->setStatus($m->id, Machine::ACTIVE, $this->second));
        self::assertTrue($this->machines->setStatus($m->id, Machine::REVOKED));
        self::assertFalse($this->machines->setStatus($m->id, Machine::ACTIVE), 'a revoked machine does not come back');
        self::assertFalse($this->machines->setStatus($m->id, Machine::REVOKED), 'revoked once');
        self::assertSame(Machine::REVOKED, $this->machines->byId($m->id)?->status);
    }

    public function testPendingAreCounted(): void {
        $before = $this->machines->pendingOf($this->second);
        $this->add($this->second, null, 'w1', Machine::PENDING);
        $this->add($this->second, null, 'w2', Machine::PENDING);
        $this->add($this->second, null, 'ok');

        self::assertSame($before + 2, $this->machines->pendingOf($this->second));
    }

    public function testRenameAndSeen(): void {
        $m = $this->add($this->first, null, 'old');

        self::assertTrue($this->machines->rename($m->id, 'new' . $this->salt));
        $this->machines->seen($m->id, 'mercurius-connect/v1', ['os' => 'windows', 'arch' => 'arm64', 'host' => 'h', 'user' => 'u'], ['exec']);
        $found = $this->machines->byId($m->id);
        self::assertSame(['new' . $this->salt, 'mercurius-connect/v1', 'windows', ['exec']], [$found?->name, $found?->client, $found?->info['os'] ?? null, $found?->capabilities]);
        self::assertNotNull($found?->lastSeenAt);
    }

    /** spec: brief/connections.md#рабочий-каталог-машины — the folders come with every handshake and replace the last ones */
    public function testTheFoldersOfAHandshakeAreKept(): void {
        $m = $this->add($this->first, null, 'folders');
        self::assertNull($m->workingFolder);
        self::assertSame([], $m->projectFolders);

        $this->machines->seen($m->id, 'c', $m->info, [], 'C:\\Users\\me', [$this->project => 'D:\\game', 7 => '/srv/x']);
        $found = $this->machines->byId($m->id);
        self::assertNotNull($found);
        self::assertSame('C:\\Users\\me', $found->workingFolder);
        $folders = $found->projectFolders;
        ksort($folders);
        $expected = [$this->project => 'D:\\game', 7 => '/srv/x'];
        ksort($expected);
        self::assertSame($expected, $folders, 'jsonb keeps its own order of keys');

        $this->machines->seen($m->id, 'c', $m->info, []);
        $found = $this->machines->byId($m->id);
        self::assertNotNull($found);
        self::assertNull($found->workingFolder, 'a client that names no folder leaves none');
        self::assertSame([], $found->projectFolders);
    }

    /**
     * spec: brief/connections.md#рабочий-каталог-машины — a private machine where its person chose a folder for a project
     *       serves its holder in that project, and nobody else there
     */
    public function testAPrivateMachineWithAFolderOfTheProjectServesItsHolderThere(): void {
        $own = $this->add($this->first, null, 'own-folder');
        $this->machines->seen($own->id, 'c', $own->info, [], '/home/me', [$this->project => '/home/me/game']);
        $plain = $this->add($this->first, null, 'own-plain');

        $inProject = self::ids($this->machines->inContext($this->first, $this->project));
        self::assertContains($own->id, $inProject);
        self::assertNotContains($plain->id, $inProject, 'no folder for the project — not there');
        self::assertNotContains($own->id, self::ids($this->machines->inContext($this->second, $this->project)), 'another member of the project does not reach it');
        self::assertContains($own->id, self::ids($this->machines->inContext($this->first, null)), 'it stays in the private context');
    }

    public function testADisconnectedMachineIsRememberedUntilForgotten(): void {
        // spec: brief/connections.md#список-машин-и-отзыв
        $m = $this->add($this->first, null, 'gone');
        self::assertFalse($this->machines->delete($m->id), 'a working machine is not forgotten');
        $this->machines->setStatus($m->id, Machine::REVOKED);
        self::assertContains($m->id, array_map(static fn(Machine $x): int => $x->id, $this->machines->remembered()));
        self::assertTrue($this->machines->delete($m->id));
        self::assertNull($this->machines->byId($m->id));
    }

    public function testAFolderTakenFromAProjectStaysTakenAfterAHandshake(): void {
        // spec: brief/connections.md#список-машин-и-отзыв
        $m = $this->add($this->first, null, 'desk');
        $folders = [$this->project => '/game', $this->project + 1 => '/other'];
        $this->machines->seen($m->id, 'c', $m->info, [], '/work', $folders);
        self::assertTrue($this->machines->blockProject($m->id, $this->project, true));
        self::assertFalse($this->machines->blockProject($m->id, $this->project, true), 'taken already');
        $this->machines->seen($m->id, 'c', $m->info, [], '/work', $folders);
        $now = $this->machines->byId($m->id) ?? self::fail('no machine');
        self::assertSame([$this->project + 1 => '/other'], $now->projectFolders);
        self::assertSame([$this->project], $now->blockedProjects);
        self::assertNotContains($m->id, array_map(static fn(Machine $x): int => $x->id, $this->machines->inContext($this->first, $this->project)));
        self::assertTrue($this->machines->blockProject($m->id, $this->project, false));
        self::assertContains($m->id, array_map(static fn(Machine $x): int => $x->id, $this->machines->inContext($this->first, $this->project)));
    }

    public function testACodeIsSpentOnce(): void {
        $hash = hash('sha256', 'code-a' . $this->salt);
        $this->machines->addCode($hash, $this->first, $this->project, 'chat-9', '7', 900);

        $spent = $this->machines->spendCode($hash);
        self::assertSame(['memberId' => $this->first, 'projectId' => $this->project, 'chatId' => 'chat-9', 'threadId' => '7'], $spent);
        self::assertNull($this->machines->spendCode($hash), 'spent once');
        self::assertNull($this->machines->spendCode(hash('sha256', 'never issued' . $this->salt)));
    }

    public function testAnExpiredCodeIsNotSpent(): void {
        $hash = hash('sha256', 'code-b' . $this->salt);
        $this->machines->addCode($hash, $this->first, null, 'chat-1', null, 0);

        self::assertNull($this->machines->spendCode($hash));
    }

    public function testLiveCodesAreCounted(): void {
        $before = $this->machines->liveCodesOf($this->second);
        $this->machines->addCode(hash('sha256', 'c1' . $this->salt), $this->second, null, 'c', null, 900);
        $this->machines->addCode(hash('sha256', 'c2' . $this->salt), $this->second, null, 'c', null, 0);
        $spent = hash('sha256', 'c3' . $this->salt);
        $this->machines->addCode($spent, $this->second, null, 'c', null, 900);
        $this->machines->spendCode($spent);

        self::assertSame($before + 1, $this->machines->liveCodesOf($this->second), 'expired and spent codes do not count');
    }
}
