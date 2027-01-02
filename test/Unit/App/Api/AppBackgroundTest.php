<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Api;

use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\App\Agent\Sandbox\BackgroundCommands;
use OpenCCK\App\Agent\Sandbox\CommandOutcome;
use OpenCCK\App\Agent\Tool\Sandbox\BackgroundCommandTool;
use OpenCCK\App\Api\AppBackground;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Test\Support\AgentStack;
use OpenCCK\Test\Support\FakeSandbox;
use OpenCCK\Test\Support\InMemoryBackgroundCommandRepository;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use OpenCCK\Test\Support\InMemoryProjectRepository;
use OpenCCK\Test\Support\ScriptedLlm;
use Psr\Log\NullLogger;

/** spec: brief/client-app.md#задания-и-службы-в-приложении */
final class AppBackgroundTest extends AsyncTestCase {
    private InMemoryBackgroundCommandRepository $rows;
    private AppBackground $panel;
    private Member $author;
    private Member $writer;
    private Member $reader;
    private Member $stranger;
    private string $context;

    protected function setUp(): void {
        parent::setUp();
        $members = new InMemoryMemberRepository();
        $this->author = $members->ensureAgentOwner('telegram', '1', 'A');
        [$this->writer, $this->reader, $this->stranger] = array_map(static fn(string $id): Member => $members->createVisitor('telegram', $id, 'M' . $id), ['2', '3', '4']);
        $projects = new InMemoryProjectRepository();
        $project = $projects->create('Work', 'goal', $this->author->id);
        $projects->share($project->id, $this->writer->id, 'write', null);
        $projects->share($project->id, $this->reader->id, 'read', null);
        $this->context = 'project:' . $project->id;
        $this->rows = new InMemoryBackgroundCommandRepository();
        $stack = new AgentStack(new ScriptedLlm());
        $commands = new BackgroundCommands(new FakeSandbox(), $this->rows, $stack->runs, $stack->transcript, $stack->conversations, $members, new NullLogger());
        $seen = [$this->author->id, $this->writer->id, $this->reader->id];
        $this->panel = new AppBackground($commands, fn(Member $m, string $context): bool => $context === $this->context && in_array($m->id, $seen, true), (new BackgroundCommandTool($commands, $projects))->stops(...));
        $this->rows->add($this->context, 9, $this->author->id, 1, 1, 'c', 'k1', 'h', true, 0, 3600, 60);
        $this->rows->add($this->context, 9, $this->author->id, 1, 1, 'd', 'k2', 'h', true, 0, 3600, 90);
        $this->rows->end(2, 'ended', 'exited', 0, null);
    }

    public function testOnlyWhatRunsIsListedAndTheTextIsForItsAuthor(): void {
        $told = fn(Member $m): array => array_map(static fn(array $r): array => [$r['id'], $r['text'], $r['stop'], $r['machine'], $r['life']], $this->panel->rows($m, $this->context) ?? [['id' => 0, 'text' => null, 'stop' => null, 'machine' => null, 'life' => null]]);
        self::assertSame([[1, true, true, null, 3600]], $told($this->author));
        self::assertSame([[1, false, true, null, 3600]], $told($this->writer), 'who may change the files may stop it');
        self::assertSame([[1, false, false, null, 3600]], $told($this->reader));
        self::assertNull($this->panel->rows($this->stranger, $this->context));
        self::assertNull($this->panel->rows($this->author, 'project:99'));
    }

    public function testAForeignNumberIsNotToldFromAnUnknownOne(): void {
        foreach ([[$this->stranger, 1], [$this->author, 77]] as [$member, $id]) {
            self::assertNull($this->panel->stop($member, $id));
            self::assertNull($this->panel->output($member, $id));
        }
        self::assertNull($this->panel->stop($this->reader, 1));
        self::assertNull($this->panel->output($this->writer, 1), 'the output is its author\'s');
        self::assertSame('running', $this->rows->rows[1]->state);
        self::assertNotNull($this->panel->output($this->author, 1));
        self::assertNotNull($this->panel->stop($this->writer, 1));
    }
}
