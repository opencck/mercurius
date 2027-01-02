<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Api;

use Amp\Cancellation;
use Amp\NullCancellation;
use OpenCCK\App\Agent\Sandbox\CommandOutcome;
use OpenCCK\App\Agent\Sandbox\Sandbox;
use OpenCCK\App\Agent\Sandbox\SandboxFailure;
use OpenCCK\App\Api\AppChatError;
use OpenCCK\App\Api\AppProjects;
use OpenCCK\Domain\Agent\SandboxLimits;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Domain\Project\Project;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use OpenCCK\Test\Support\InMemoryProjectRepository;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/** spec: brief/client-app.md#страница-проекта */
final class AppProjectsTest extends TestCase {
    private const HOLDER = 900;

    private InMemoryMemberRepository $members;
    private InMemoryProjectRepository $projects;
    private Member $agentOwner;
    private Member $roman;
    private Member $vera;
    private Member $oleg;
    private Project $project;
    /** @var \ArrayObject<int, string> */
    private \ArrayObject $calls;
    /** @var list<array{path: string, type: string, size: int, modified?: int}> */
    private array $entries = [];
    /** what the check of a path prints: inside — the folder is in the project's */
    private string $resolved = '--inside--';
    private bool $missing = false;

    protected function setUp(): void {
        parent::setUp();
        $this->members = new InMemoryMemberRepository();
        $this->agentOwner = $this->members->ensureAgentOwner('telegram', '42', 'Owner');
        $this->roman = $this->person('77', 'Roman');
        $this->vera = $this->person('78', 'Vera');
        $this->oleg = $this->person('79', 'Oleg');
        $this->projects = new InMemoryProjectRepository();
        $this->project = $this->projects->create('Work', 'the goal', $this->roman->id);
        $this->projects->share($this->project->id, $this->vera->id, 'read', $this->roman->id);
        $this->calls = new \ArrayObject();
    }

    private function person(string $id, string $name): Member {
        $m = $this->members->createVisitor('telegram', $id, $name);
        return $this->members->decideVisitor($m->id, Role::user(), MemberStatus::Active) ?? $m;
    }

    private function service(bool $sandbox = true): AppProjects {
        $self = $this;
        $box = new class($self) implements Sandbox {
            public function __construct(private readonly AppProjectsTest $test) {}

            public function exec(int $memberId, SandboxLimits $limits, string $callId, string $command, string $cwd, int $timeoutSeconds, Cancellation $cancellation): CommandOutcome {
                return new CommandOutcome(0, $this->test->sandboxCall('exec ' . $memberId . ' ' . $command), '', false, false, 1);
            }

            public function list(int $memberId, SandboxLimits $limits, string $path, int $depth, Cancellation $cancellation): array {
                $this->test->sandboxCall('list ' . $memberId . ' ' . $path . ' ' . $depth);
                return $this->test->listed();
            }

            public function read(int $memberId, SandboxLimits $limits, string $path, int $startLine, int $maxLines, Cancellation $cancellation): array {
                throw new \RuntimeException('not used');
            }

            public function write(int $memberId, SandboxLimits $limits, string $path, string $content, Cancellation $cancellation): void {}

            public function edit(int $memberId, SandboxLimits $limits, string $path, array $edits, Cancellation $cancellation): array {
                throw new \LogicException('not used');
            }

            public function replace(int $memberId, SandboxLimits $limits, string $path, string $old, string $new, Cancellation $cancellation): void {}

            public function put(int $memberId, SandboxLimits $limits, string $path, string $bytes, Cancellation $cancellation): void {}

            public function fetch(int $memberId, SandboxLimits $limits, string $path, int $maxBytes, Cancellation $cancellation): string {
                throw new \RuntimeException('the content of a file is never read');
            }
        };
        return new AppProjects(
            $this->projects,
            $this->members,
            new NullLogger(),
            $sandbox ? $box : null,
            static fn(Project $p): int => self::HOLDER,
            static fn(Project $p): SandboxLimits => new SandboxLimits(100_000_000, 64, 60, 1_000_000_000, 4),
        );
    }

    /** @internal the fake sandbox reports a call; the answer of a check of a path */
    public function sandboxCall(string $call): string {
        $this->calls->append($call);
        return $this->resolved . "\n";
    }

    /**
     * @internal what the fake sandbox lists
     * @return list<array{path: string, type: string, size: int, modified?: int}>
     */
    public function listed(): array {
        if ($this->missing) {
            throw new SandboxFailure('no such folder');
        }
        return $this->entries;
    }

    private function refusal(callable $call): string {
        try {
            $call();
        } catch (AppChatError $e) {
            return $e->reason;
        }
        self::fail('No refusal');
    }

    public function testTheCardOfAProjectNamesItsPeople(): void {
        $card = $this->service()->get($this->vera, $this->project->id);

        self::assertSame([
            'id' => $this->project->id,
            'name' => 'Work',
            'goal' => 'the goal',
            'status' => 'active',
            'access' => 'read',
            'owner' => ['id' => $this->roman->id, 'name' => 'Roman'],
            'members' => [['id' => $this->vera->id, 'name' => 'Vera', 'level' => 'read']],
        ], $card);
        self::assertSame('own', $this->service()->get($this->roman, $this->project->id)['access']);
        self::assertSame('full', $this->service()->get($this->agentOwner, $this->project->id)['access']);
    }

    public function testAProjectWithoutAccessLooksMissing(): void {
        self::assertSame('not_found', $this->refusal(fn() => $this->service()->get($this->oleg, $this->project->id)));
        self::assertSame('not_found', $this->refusal(fn() => $this->service()->get($this->vera, 999)));
        self::assertSame('not_found', $this->refusal(fn() => $this->service()->files($this->oleg, $this->project->id, '', new NullCancellation())));
        self::assertSame([], $this->calls->getArrayCopy(), 'the folder of a project one may not read is not touched');
        $blocked = $this->members->setRole($this->vera->id, Role::user(), MemberStatus::Rejected);
        self::assertNotNull($blocked);
        self::assertSame('not_found', $this->refusal(fn() => $this->service()->get($blocked, $this->project->id)));
    }

    public function testOneLevelOfTheFolderNamesAndSizesFoldersFirst(): void {
        $this->entries = [
            ['path' => 'notes.md', 'type' => 'file', 'size' => 12, 'modified' => 1_765_000_000],
            ['path' => 'src', 'type' => 'dir', 'size' => 4096, 'modified' => 1_765_000_100],
            ['path' => 'a.txt', 'type' => 'file', 'size' => 3],
            ['path' => "bad\nname", 'type' => 'file', 'size' => 1],
            ['path' => "bad\xFF", 'type' => 'file', 'size' => 1],
            ['path' => 'back\\slash', 'type' => 'file', 'size' => 1],
        ];

        $root = $this->service()->files($this->vera, $this->project->id, '', new NullCancellation());

        self::assertSame(['path' => '', 'items' => [
            ['name' => 'src', 'dir' => true, 'size' => 4096, 'modified' => '2025-12-06T05:48:20+00:00'],
            ['name' => 'a.txt', 'dir' => false, 'size' => 3, 'modified' => null],
            ['name' => 'notes.md', 'dir' => false, 'size' => 12, 'modified' => '2025-12-06T05:46:40+00:00'],
        ]], $root);
        self::assertSame(['list 900 . 1'], $this->calls->getArrayCopy(), 'the root needs no check of links');

        $this->service()->files($this->vera, $this->project->id, 'src/lib', new NullCancellation());
        self::assertStringStartsWith('exec 900 ', $this->calls[1] ?? '');
        self::assertStringContainsString('src/lib', $this->calls[1] ?? '');
        self::assertSame('list 900 src/lib 1', $this->calls[2] ?? null);
    }

    public function testAPathOutOfTheFolderLooksMissing(): void {
        foreach (['/etc', '../x', 'a/../b', 'a//b', 'a/', './a', "a\nb", 'a\\b', str_repeat('a/', 20) . 'a', str_repeat('x', 1100)] as $bad) {
            self::assertSame('path', $this->refusal(fn() => $this->service()->files($this->vera, $this->project->id, $bad, new NullCancellation())), $bad);
        }
        self::assertSame([], $this->calls->getArrayCopy());

        // a link that leads out of the folder of the project
        $this->resolved = '';
        self::assertSame('folder', $this->refusal(fn() => $this->service()->files($this->vera, $this->project->id, 'link', new NullCancellation())));
        self::assertCount(1, $this->calls, 'not listed');
    }

    public function testAFolderNotMadeYetIsEmptyAndAMissingOneLooksMissing(): void {
        $this->missing = true;
        self::assertSame(['path' => '', 'items' => []], $this->service()->files($this->vera, $this->project->id, '', new NullCancellation()));
        self::assertSame('folder', $this->refusal(fn() => $this->service()->files($this->vera, $this->project->id, 'gone', new NullCancellation())));
        self::assertSame('folder', $this->refusal(fn() => $this->service(false)->files($this->vera, $this->project->id, '', new NullCancellation())), 'no sandbox');
    }
}
