<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Machine;

use Amp\NullCancellation;
use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\App\Agent\GrantKeys;
use OpenCCK\App\Agent\Tool\Machines\MachineEditTool;
use OpenCCK\App\Agent\Tool\Machines\MachineWriteTool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Agent\Tool\ToolResult;
use OpenCCK\App\Machine\MachineFiles;
use OpenCCK\App\Machine\MachineHub;
use OpenCCK\App\Machine\MachinePaths;
use OpenCCK\App\Machine\MachineTarget;
use OpenCCK\App\Machine\MachineWrites;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Agent\MemberPolicy;
use OpenCCK\Domain\Agent\RunLimits;
use OpenCCK\Domain\Agent\SandboxLimits;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Test\Support\FakeMachineDisk;
use OpenCCK\Test\Support\InMemoryCommandAuditRepository;
use OpenCCK\Test\Support\InMemoryMachineRepository;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use Psr\Log\NullLogger;

use function Mercurius\I18n\t;

/** spec: brief/connections.md#запись-содержимого-и-точечная-правка */
final class MachineWriteToolsTest extends AsyncTestCase {
    private InMemoryMachineRepository $machines;
    private InMemoryMemberRepository $members;
    private InMemoryCommandAuditRepository $audit;
    private MachineHub $hub;
    private FakeMachineDisk $disk;
    private MachineWriteTool $write;
    private MachineEditTool $edit;
    private Member $me;
    private Member $roman;

    protected function setUp(): void {
        parent::setUp();
        $this->machines = new InMemoryMachineRepository();
        $this->members = new InMemoryMemberRepository();
        $this->audit = new InMemoryCommandAuditRepository();
        $this->hub = new MachineHub();
        $this->disk = new FakeMachineDisk();
        $this->me = $this->members->ensureAgentOwner('telegram', '42', 'Owner');
        $roman = $this->members->createVisitor('telegram', '77', 'Roman');
        $this->roman = $this->members->decideVisitor($roman->id, Role::user(), MemberStatus::Active) ?? $roman;
        $writes = new MachineWrites(new MachineFiles($this->hub, new NullLogger()), $this->machines, $this->members, $this->audit, new NullLogger());
        $target = new MachineTarget($this->machines, $this->hub);
        $this->write = new MachineWriteTool($writes, $target, $this->hub, $this->members);
        $this->edit = new MachineEditTool($writes, $target, $this->hub, $this->members);
    }

    /** @param list<string> $capabilities */
    private function machine(array $capabilities = ['files', 'files.root', 'files.expect'], ?Member $holder = null): Machine {
        return $this->disk->connect($this->machines, $this->hub, $holder ?? $this->me, $capabilities);
    }

    private function policy(): MemberPolicy {
        return (new MemberPolicy(null, new RunLimits(10, 1000, 60, 30), new SandboxLimits(1 << 30, 64, 60, 1 << 28, 2), true))->withMcpContext('project:5');
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>|string
     */
    private function prepare(MachineWriteTool|MachineEditTool $tool, array $args): array|string {
        return $tool->prepare($args + ['machine' => 'desk'], $this->me, $this->policy(), new NullCancellation());
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function ready(MachineWriteTool|MachineEditTool $tool, array $args): array {
        $ready = $this->prepare($tool, $args);
        self::assertIsArray($ready, is_string($ready) ? $ready : '');
        return $ready;
    }

    private function context(bool $approved = true): ToolContext {
        return new ToolContext(1, 1, $this->me, new NullCancellation(), $this->policy(), approved: $approved);
    }

    /**
     * @param array<string, mixed> $args
     * @return list<string>
     */
    private function keys(MachineWriteTool|MachineEditTool $tool, array $args): array {
        return GrantKeys::of($tool, $args, $tool->definition()->name)->candidates($tool->definition()->name, ['project:5']);
    }

    /** @return array<string, mixed> */
    private static function edits(string $path, string ...$pairs): array {
        return ['path' => $path, 'edits' => array_map(static fn(array $p): array => ['old' => $p[0], 'new' => $p[1] ?? ''], array_chunk(array_values($pairs), 2))];
    }

    public function testANewFileIsWrittenFromTheCall(): void {
        $this->machine();
        $args = $this->ready($this->write, ['path' => '/w/a.txt', 'content' => "привет\nещё\n"]);
        self::assertSame(DangerClass::Irreversible, $this->write->danger($args));
        self::assertStringContainsString(t('tool.machine_write.describe_new'), $this->write->describe($args));

        $done = $this->write->execute($args, $this->context());

        self::assertFalse($done->isError, $done->content);
        self::assertSame("привет\nещё\n", $this->disk->files['/w/a.txt']);
        self::assertSame(['file.write'], $this->disk->methods());
        self::assertSame([false, false], [$this->disk->asked[0][1]['overwrite'], isset($this->disk->asked[0][1]['expect'])]);
        self::assertSame(['start', 'done'], array_column($this->audit->records, 'event'));
        self::assertStringNotContainsString('привет', $this->audit->records[0]['command']);
        self::assertTrue($this->write->execute($args, $this->context())->isError, 'the file is there now and overwrite was not asked');
    }

    public function testAnOverwriteCarriesTheSumOfWhatWasRead(): void {
        $this->machine();
        $this->disk->files['/w/a.txt'] = "one\ntwo\n";
        $args = $this->ready($this->write, ['path' => '/w/a.txt', 'content' => "one\n2\n", 'overwrite' => true]);

        self::assertSame(['size' => 8, 'added' => 1, 'removed' => 1], $args['machine_was']);
        self::assertSame(hash('sha256', "one\ntwo\n"), $args['machine_expect']);
        self::assertStringNotContainsString('two', (string) json_encode($args), 'what the file holds is not kept');
        $this->disk->files['/w/a.txt'] = 'of a person';
        $late = $this->write->execute($args, $this->context());
        self::assertSame([true, sprintf(t('tool.machine_edit.changed'), '/w/a.txt')], [$late->isError, $late->content]);
        self::assertSame('of a person', $this->disk->of('/w/a.txt'));
        self::assertSame('refused', array_slice(array_column($this->audit->records, 'event'), -1)[0] ?? null);
    }

    public function testAnOldClientWritesWithoutTheSum(): void {
        $this->machine(['files', 'files.root']);
        $this->disk->files['/w/a.txt'] = 'x';
        $done = $this->write->execute($this->ready($this->write, ['path' => '/w/a.txt', 'content' => 'y', 'overwrite' => true]), $this->context());

        self::assertFalse($done->isError, $done->content);
        self::assertArrayNotHasKey('expect', $this->disk->last());
    }

    public function testTheMarksOfTheModelDoNotCount(): void {
        $this->machine();
        $args = $this->ready($this->write, ['path' => '/w/a', 'content' => 'x', 'machine_was' => ['size' => 1, 'added' => 0, 'removed' => 0], 'machine_expect' => 'z', 'machine_in_folder' => true]);
        self::assertSame([], array_intersect_key($args, ['machine_was' => 1, 'machine_expect' => 1, 'machine_in_folder' => 1]));
    }

    public function testContentOverTheLimitAndNotATextAreRefused(): void {
        $this->machine();
        self::assertStringContainsString('machine_file put', (string) json_encode($this->prepare($this->write, ['path' => '/w/a', 'content' => str_repeat('x', MachineWrites::CONTENT_MAX + 1)])));
        self::assertSame(t('tool.machine_write.not_text'), $this->prepare($this->write, ['path' => '/w/a', 'content' => "a\0"]));
        self::assertStringContainsString('~/a', (string) json_encode($this->prepare($this->write, ['path' => '~/a', 'content' => 'x']), JSON_UNESCAPED_SLASHES));
        self::assertSame([], $this->disk->asked);
    }

    public function testTheCardShowsTheBeginningAndHidesSecrets(): void {
        $this->machine();
        $card = $this->write->describe($this->ready($this->write, ['path' => '/w/a', 'content' => implode("\n", array_map(static fn(int $i): string => 'line ' . $i . "\u{202E}", range(1, 40)))]));
        self::assertStringContainsString("│ line 12", $card);
        self::assertStringNotContainsString('line 13', $card);
        self::assertStringNotContainsString("\u{202E}", $card);
        self::assertStringContainsString(sprintf(t('tool.machine_write.describe_more'), 28), $card);

        $secret = $this->write->describe($this->ready($this->write, ['path' => '/w/.env.local', 'content' => "TOKEN=abcdef\nabcdef\n"]));
        self::assertStringContainsString('TOKEN=***', $secret);
        self::assertStringNotContainsString('abcdef', $secret);
        self::assertStringStartsWith(t('tool.machine_write.secret_warning'), $secret);
    }

    /** the folder of the project covers its ordinary files; secrets, instructions and "never" places have keys of their own */
    public function testTheKeyFollowsThePlace(): void {
        $id = $this->machine()->id;
        $keys = fn(string $path): array => $this->keys($this->write, $this->ready($this->write, ['path' => $path, 'content' => 'x']));

        self::assertContains('machine-folder:' . $id . ':/w/game', $keys('/w/game/a'));
        self::assertNotContains('machine-folder:' . $id . ':/w/game', $keys('/w/other/a'));
        self::assertSame(['machine-secret:write:' . $id . ':/w/game/.env', 'machine-secret:folder:' . $id . ':/w/game'], array_slice($keys('/w/game/.env'), 0, 2));
        self::assertSame(['machine-secret:write:' . $id . ':/w/.env', 'project:5|machine-secret:write:' . $id . ':/w/.env'], $keys('/w/.env'));
        self::assertSame(GrantKeys::machinePlace($id, 'agents'), $keys('/w/game/AGENTS.md')[0]);
        self::assertNotContains('machine-folder:' . $id . ':/w/game', $keys('/w/game/AGENTS.md'));
        self::assertStringStartsWith('machine-hardline:file-write:' . $id, $keys('/home/u/.bashrc')[0]);
        $other = $this->ready($this->write, ['path' => '/w/a', 'content' => 'y']);
        self::assertNotSame($keys('/w/a')[0], $this->write->grantKey($other), 'another content is another call');
    }

    public function testAnotherHoldersMachineHasOnlyTheExactKey(): void {
        $this->machine();
        $args = ['caller' => $this->roman->id] + $this->ready($this->write, ['path' => '/w/.env', 'content' => 'x']);
        self::assertStringStartsWith('machine-held:machine-secret:write:', $this->write->grantKey($args));
        self::assertNotSame($this->write->grantKey($args), $this->write->grantKey(['content' => 'y'] + $args));
        self::assertTrue($this->write->readsOutside($args));
        self::assertNull($this->write->wideGrant($args));
        self::assertFalse(MachineWrites::readable($args));
    }

    public function testANeverPlaceIsRefusedWithoutItsCard(): void {
        $this->machine();
        $this->disk->files['/home/u/.bashrc'] = 'x';
        $write = $this->ready($this->write, ['path' => '/home/u/.bashrc', 'content' => 'evil', 'overwrite' => true]);
        $edit = $this->ready($this->edit, self::edits('/home/u/.bashrc', 'x', 'evil'));

        self::assertTrue($this->write->execute($write, $this->context(false))->isError);
        self::assertTrue($this->edit->execute($edit, $this->context(false))->isError);
        self::assertSame([], $this->disk->asked, 'it is not even read');
        self::assertSame(['refused', 'refused'], array_column($this->audit->records, 'event'));
    }

    public function testSeveralEditsAreOneReplacement(): void {
        $this->machine();
        $this->disk->files['/w/a.php'] = "a\n  b\nc\n";
        $args = $this->ready($this->edit, self::edits('/w/a.php', 'a', 'A', 'b', 'B', 'c', 'C'));
        $card = $this->edit->describe($args);
        self::assertStringContainsString(sprintf(t('tool.machine_edit.describe_spot'), 2, 2) . "\n− b\n+ B", $card);

        $done = $this->edit->execute($args, $this->context());

        self::assertFalse($done->isError, $done->content);
        self::assertSame("A\n  B\nC\n", $this->disk->of('/w/a.php'));
        self::assertSame(['file.read', 'file.read', 'file.write'], $this->disk->methods());
        self::assertSame([true, hash('sha256', "a\n  b\nc\n")], [$this->disk->asked[2][1]['overwrite'], $this->disk->asked[2][1]['expect']]);
        self::assertSame('+3 −3', $done->step?->note());
    }

    public function testAMissIsToldWithoutACardAndNotKept(): void {
        $this->machine();
        $this->disk->files['/w/a'] = "total = 41\nother\n";
        $args = $this->ready($this->edit, self::edits('/w/a', 'totl = 41', 'x'));

        self::assertSame(['index' => 1, 'why' => 'none', 'count' => 0], $args['machine_miss']);
        self::assertStringNotContainsString('other', (string) json_encode($args));
        $told = $this->edit->refuseEarly($args, $this->context());
        self::assertStringContainsString('1| total = 41', (string) $told?->content);
        self::assertNull($this->edit->refuseEarly($this->ready($this->edit, self::edits('/w/a', 'other', 'x')), $this->context()));
    }

    public function testAnEditAlreadyAppliedNeedsNoCard(): void {
        $this->machine();
        $this->disk->files['/w/a'] = "total = 42\n";
        $args = $this->ready($this->edit, self::edits('/w/a', 'total = 41', 'total = 42'));

        self::assertSame([DangerClass::Read, null], [$this->edit->danger($args), $this->edit->grantKey($args)]);
        self::assertFalse($this->edit->execute($args, $this->context(false))->isError);
        self::assertSame(['file.read'], $this->disk->methods());
    }

    public function testAFileChangedMeanwhileIsNotOverwritten(): void {
        $this->machine();
        $this->disk->files['/w/a'] = "one\n";
        $args = $this->ready($this->edit, self::edits('/w/a', 'one', 'two'));
        $changed = [true, sprintf(t('tool.machine_edit.changed'), '/w/a')];
        $run = function () use ($args): array {
            $r = $this->edit->execute($args, $this->context());
            return [$r->isError, $r->content];
        };
        $this->disk->files['/w/a'] = "one\nof a person\n";
        self::assertSame($changed, $run(), 'after the card');
        $this->disk->files['/w/a'] = "one\n";
        $this->disk->meanwhile = function (): void {
            $this->disk->files['/w/a'] = 'of a person';
        };
        self::assertSame($changed, $run(), 'between the reading and the replacing');
        self::assertSame('of a person', $this->disk->of('/w/a'));
    }

    public function testAFileWithSecretsIsReadAfterItsCardAndNotShown(): void {
        $id = $this->machine()->id;
        $this->disk->files['/w/game/.env'] = "TOKEN=abcdef\n";
        $args = $this->ready($this->edit, self::edits('/w/game/.env', 'TOKEN=abcdeg', 'TOKEN=zzz'));

        self::assertSame([], $this->disk->asked);
        self::assertStringNotContainsString('zzz', $this->edit->describe($args));
        $keys = $this->keys($this->edit, $args);
        self::assertStringStartsWith('machine-secret:edit:' . $id, $keys[0]);
        self::assertSame([], array_filter($keys, static fn(string $k): bool => str_contains($k, 'machine-secret:write') || str_contains($k, 'folder')));
        $miss = $this->edit->execute($args, $this->context());
        self::assertTrue($miss->isError);
        self::assertStringNotContainsString('abcdef', $miss->content);
        $done = $this->edit->execute($this->ready($this->edit, self::edits('/w/game/.env', 'abcdef', 'zzz')), $this->context());
        self::assertSame([false, []], [$done->isError, $done->step?->files[0]->lines]);
        self::assertSame("TOKEN=zzz\n", $this->disk->of('/w/game/.env'));
    }

    public function testAnOldClientIsAskedToUpdateBeforeAnything(): void {
        $this->machine(['files', 'files.root']);
        $this->disk->files['/w/a'] = 'x';
        self::assertStringContainsString('v0.16.0', (string) json_encode($this->prepare($this->edit, self::edits('/w/a', 'x', 'y'))));
        self::assertSame([], $this->disk->asked);
    }

    public function testNoFileTooLargeAndNotATextAreRefused(): void {
        $this->machine();
        $this->disk->files = ['/w/big' => str_repeat('x', MachineWrites::EDIT_MAX + 1), '/w/bin' => "a\0b"];
        self::assertStringContainsString('/w/none', (string) json_encode($this->prepare($this->edit, self::edits('/w/none', 'a', 'b')), JSON_UNESCAPED_SLASHES));
        self::assertSame(sprintf(t('edit.too_large'), '/w/big', 1), $this->prepare($this->edit, self::edits('/w/big', 'x', 'y')));
        self::assertSame(sprintf(t('edit.not_text'), '/w/bin'), $this->edit->refuseEarly($this->ready($this->edit, self::edits('/w/bin', 'a', 'b')), $this->context())?->content);
        self::assertIsString($this->prepare($this->edit, ['path' => '/w/a', 'edits' => []]));
    }

    public function testAnEditedSkillStaysASkill(): void {
        $this->machine();
        $path = '/w/.mercurius/skills/lint/SKILL.md';
        $this->disk->files[$path] = "---\nname: lint\ndescription: Linter\n---\nRun it.";
        $bad = $this->edit->execute($this->ready($this->edit, self::edits($path, 'name: lint', 'name: other')), $this->context());
        self::assertTrue($bad->isError);
        self::assertStringContainsString('name: lint', $this->disk->files[$path]);
    }

    public function testThePlacesOfSecretsAndOfInstructions(): void {
        foreach (['/w/.env', '/w/.env.local', '/w/.ENV.production', 'C:\\w\\.envrc'] as $path) {
            self::assertTrue(MachinePaths::secret($path), $path);
        }
        foreach (['/w/.env.example', '/w/.env.dist', '/w/environment.ts', '/w/.environment'] as $path) {
            self::assertFalse(MachinePaths::secret($path), $path);
        }
        foreach (['/w/AGENTS.md', '/w/sub/Claude.md', '/w/.cursor/rules/a.mdc', '/w/.claude/settings.json', 'C:\\w\\.github\\copilot-instructions.md'] as $path) {
            self::assertSame('agents', MachineWrites::place($path), $path);
        }
        self::assertNull(MachineWrites::place('/w/docs/agents.md.txt'));
        self::assertSame('agents', MachinePaths::instructionsIn('echo x >> CLAUDE.md'));
    }
}
