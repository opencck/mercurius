<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent\Context;

use Amp\NullCancellation;
use DomainException;
use OpenCCK\App\Agent\Context\ChatCompactionPoints;
use OpenCCK\App\Agent\Context\CompactionPoint;
use OpenCCK\App\Agent\Context\ContextLimits;
use OpenCCK\App\Agent\Context\ContextPoints;
use OpenCCK\App\Agent\Context\LevelPoints;
use OpenCCK\App\Agent\Context\PointInForce;
use OpenCCK\App\Agent\Context\PointReport;
use OpenCCK\App\Agent\Tool\Memory\MyPreferencesTool;
use OpenCCK\App\Agent\Tool\Projects\ProjectEditTool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Job\MemberClock;
use OpenCCK\Domain\Agent\ConversationMeta;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Domain\Repository\ContextLimitRepository;
use OpenCCK\Test\Support\AgentStack;
use OpenCCK\Test\Support\InMemoryChatCompactionPointRepository;
use OpenCCK\Test\Support\InMemoryContextLimitRepository;
use OpenCCK\Test\Support\InMemoryMemberPrefRepository;
use OpenCCK\Test\Support\InMemoryProjectRepository;
use PHPUnit\Framework\TestCase;

use function Mercurius\I18n\t;

/**
 * The compaction point by its levels — the chat, the project, the member, the agent — and who sets and moves it.
 *
 * spec: brief/agent-loop.md#уровни-точки-сжатия
 */
final class ContextPointsTest extends TestCase {
    private AgentStack $stack;
    private InMemoryContextLimitRepository $limits;
    private InMemoryChatCompactionPointRepository $chats;
    private ContextPoints $points;
    private ChatCompactionPoints $compaction;
    private LevelPoints $levels;
    /** @var array{?int, ?int} */
    private array $former = [null, null];
    private ?string $agent = null;
    private int $window = 1_000_000;
    private ?int $project = null;
    /** @var list<string> */
    private array $told = [];
    private Member $agentOwner;

    protected function setUp(): void {
        $this->stack = new AgentStack();
        $this->agentOwner = $this->stack->members->ensureAgentOwner('telegram', '42', 'Owner');
        $this->limits = new InMemoryContextLimitRepository();
        $this->chats = new InMemoryChatCompactionPointRepository();
        $project = fn(ConversationMeta $meta): ?int => $this->project;
        $this->points = new ContextPoints(
            new ContextLimits($this->limits, $this->stack->conversations, $project, fn(): array => $this->former),
            $this->limits,
            $this->stack->conversations,
            $project,
            fn(): array => [$this->agent === null ? null : CompactionPoint::parse($this->agent), 700_000],
            $this->chats,
        );
        $report = new PointReport($this->points, static fn(int $c): string => 'a/big', static fn(string $m): int => 131_072, fn(string $m): int => $this->window, static fn(string $m): bool => true, static fn(int $c): array => ['model' => 'a/big', 'tokens' => 300_000, 'fixed' => 12_000]);
        $this->compaction = new ChatCompactionPoints($this->chats, $report, function (string $messenger, string $chat, string $thread): void {
            $this->told[] = $chat . '/' . $thread;
        });
        $this->levels = new LevelPoints($this->limits, $report, 131_072);
    }

    protected function tearDown(): void {
        Role::reset();
    }

    private function conversation(bool $private = false, string $messenger = 'telegram'): int {
        $id = $this->stack->conversations->openConversation($this->agentOwner->id, $messenger, $private ? '42' : '-100');
        $this->stack->conversations->setPrivateChat($id, $private);
        return $id;
    }

    /** @return array{?string, string} the value and its level */
    private function inForce(int $conversation): array {
        $in = $this->points->of($conversation);
        return [$in->value === null ? null : (string) $in->value, $in->source];
    }

    private function meta(int $conversation): ConversationMeta {
        $meta = $this->stack->conversations->meta($conversation);
        self::assertNotNull($meta);
        return $meta;
    }

    public function testTheNearestLevelWinsWhole(): void {
        $private = $this->conversation(true);
        $group = $this->conversation();
        self::assertSame([null, PointInForce::BUILT_IN], $this->inForce($private), 'nothing is set: the former count');

        $this->agent = '400000';
        $this->limits->setPoint(ContextLimitRepository::MEMBER, $this->agentOwner->id, 'auto');
        self::assertSame(['auto', PointInForce::MEMBER], $this->inForce($private));
        self::assertSame(['400000', PointInForce::AGENT], $this->inForce($group), 'a group is nobody\'s private chat');
        $this->project = 7;
        $this->limits->setPoint(ContextLimitRepository::PROJECT, 7, '40%');
        self::assertSame(['40%', PointInForce::PROJECT], $this->inForce($private));
        $this->chats->set('telegram', '-100', '', '55%', 1);
        self::assertSame(['55%', PointInForce::CHAT], $this->inForce($group));
    }

    public function testAFormerPairOfAProjectStaysAheadOfANewValueOfTheAgent(): void {
        $group = $this->conversation();
        $this->project = 7;
        $this->agent = 'auto';
        $this->limits->former(ContextLimitRepository::PROJECT, 7, 16_000, null);
        $this->former = [null, 60];

        $in = $this->points->of($group);
        self::assertSame([null, PointInForce::PROJECT, 16_000, 60], [$in->value, $in->source, $in->tokens, $in->percent], 'the missing half is the agent\'s former one');

        $this->limits->setPoint(ContextLimitRepository::PROJECT, 7, null);
        self::assertSame(['auto', PointInForce::AGENT], $this->inForce($group), 'a reset takes the pair away too');
    }

    public function testTheCeilingIsNotOfTheChat(): void {
        $group = $this->conversation();
        $this->agent = '90%';
        self::assertSame(700_000, $this->compaction->now($group)->point);
        $this->chats->set('telegram', '-100', '', '90%', 1);
        self::assertSame(900_000, $this->compaction->now($group)->point);
    }

    public function testTheCommandShowsSetsAndResets(): void {
        $group = $this->conversation();
        $meta = $this->meta($group);
        self::assertStringContainsString(t('chat_choice.compaction.hint'), $this->compaction->command($this->agentOwner, $meta, ''));

        $set = $this->compaction->command($this->agentOwner, $meta, ' 25% ');
        self::assertStringContainsString('250 000', $set);
        self::assertStringContainsString(t('agent.context_point.source.chat'), $set);
        self::assertStringContainsString(t('chat_choice.compaction.below'), $set, 'the conversation has 300 000 already');
        self::assertSame(['-100/'], $this->told);
        self::assertSame(t('agent.context_point.bad'), $this->compaction->command($this->agentOwner, $meta, 'много'));
        self::assertSame(['25%', PointInForce::CHAT], $this->inForce($group), 'a wrong value changes nothing');
        $this->compaction->command($this->agentOwner, $meta, 'reset');
        self::assertSame([null, PointInForce::BUILT_IN], $this->inForce($group));
    }

    public function testWithoutTheRightNothingIsShownOrSet(): void {
        $plain = $this->stack->members->createAgent('helper', Role::define('plain', '', 30, [\OpenCCK\Domain\Entity\Permission::Tools]));
        $meta = $this->meta($this->conversation());

        self::assertSame(t('chat_choice.no_right'), $this->compaction->command($plain, $meta, ''));
        self::assertSame(t('chat_choice.no_right'), $this->compaction->command($plain, $meta, '70%'));
        self::assertSame([], $this->chats->points);
    }

    private function refused(Member $sender, int $conversation, int $percent, int $run = 1, bool $subagent = false): ?string {
        try {
            $this->compaction->adjust($sender, $run, $subagent, $this->meta($conversation), $percent, 'долгая работа с файлами');
            return null;
        } catch (DomainException $e) {
            return $e->getMessage();
        }
    }

    /** spec: brief/agent-loop.md#сдвиг-точки-агентом */
    public function testTheAgentMovesAutoWithinBoundsOnceARun(): void {
        $group = $this->conversation();
        self::assertNotNull($this->refused($this->agentOwner, $group, 60), 'not auto: nothing to move');
        $this->agent = 'auto';

        self::assertNull($this->refused($this->agentOwner, $group, 60));
        self::assertSame(600_000, $this->compaction->now($group)->point);
        self::assertSame(t('tool.chat_model.adjust.once'), $this->refused($this->agentOwner, $group, 50));
        self::assertNull($this->refused($this->agentOwner, $group, 50, 2), 'the next run may');
        self::assertNotNull($this->refused($this->agentOwner, $group, 24, 3));
        self::assertNotNull($this->refused($this->agentOwner, $group, 71, 3));
        self::assertSame(t('tool.chat_model.adjust.not_here'), $this->refused($this->agentOwner, $group, 50, 3, true));
        self::assertSame(t('tool.chat_model.adjust.not_here'), $this->refused($this->agentOwner, $this->conversation(messenger: 'job'), 50, 3));

        $this->compaction->renewed('telegram', '-100', '');
        self::assertSame(400_000, $this->compaction->now($group)->point, '/new begins where auto begins');
        $this->window = 200_000;
        self::assertSame(t('tool.chat_model.adjust.small'), $this->refused($this->agentOwner, $group, 50, 4));
    }

    public function testAMoveUpNeedsTheRightOfWhoTheAgentWorksFor(): void {
        $this->agent = 'auto';
        $plain = $this->stack->members->createAgent('helper', Role::define('plain', '', 30, [\OpenCCK\Domain\Entity\Permission::Tools]));
        $group = $this->conversation();

        self::assertNotNull($this->refused($plain, $group, 41));
        self::assertNull($this->refused($plain, $group, 30), 'down it goes for anyone');
    }

    public function testAValueOfAPersonStopsTheAgentAndOutlivesANewConversation(): void {
        $this->agent = 'auto';
        $group = $this->conversation();
        $this->compaction->command($this->agentOwner, $this->meta($group), '40%');

        self::assertSame(sprintf(t('tool.chat_model.adjust.fixed'), '40%'), $this->refused($this->agentOwner, $group, 60));
        $this->compaction->renewed('telegram', '-100', '');
        self::assertSame(['40%', PointInForce::CHAT], $this->inForce($group));
    }

    public function testTheOwnerOfAProjectSetsItsPointAndAWriterOnlySeesIt(): void {
        $writer = $this->stack->members->createAgent('helper', Role::user());
        $projects = new InMemoryProjectRepository();
        $project = $projects->create('Новости', '');
        $projects->share($project->id, $writer->id, 'write', null);
        $edit = new ProjectEditTool($projects, $this->stack->conversations);
        $edit->usePoints($this->levels);
        $as = fn(Member $m): ToolContext => new ToolContext(1, $this->conversation(), $m, new NullCancellation());
        $call = ['action' => 'context', 'project' => 'Новости'];

        self::assertStringContainsString(t('agent.context_point.unset'), $edit->execute($call, $as($this->agentOwner))->content);
        self::assertFalse($edit->execute($call + ['point' => '40%'], $as($this->agentOwner))->isError);
        self::assertSame('40%', $this->limits->point(ContextLimitRepository::PROJECT, $project->id));
        self::assertTrue($edit->execute($call + ['point' => 'auto'], $as($writer))->isError);
        self::assertTrue($edit->execute($call + ['point' => '99%'], $as($this->agentOwner))->isError);
        $edit->execute($call + ['point' => 'reset'], $as($this->agentOwner));
        self::assertNull($this->limits->point(ContextLimitRepository::PROJECT, $project->id));
    }

    public function testWithoutTheRightAMemberDoesNotRaiseWhatTheirChatsCost(): void {
        $plain = $this->stack->members->createAgent('helper', Role::define('plain', '', 30, [\OpenCCK\Domain\Entity\Permission::Tools]));
        $prefs = new InMemoryMemberPrefRepository();
        $tool = new MyPreferencesTool($prefs, new MemberClock($prefs, new \DateTimeZone('UTC'), null), $this->levels);
        $context = new ToolContext(1, $this->conversation(true), $plain, new NullCancellation());

        foreach (['40%', '400k'] as $high) {
            self::assertTrue($tool->execute(['point' => $high], $context)->isError, $high);
        }
        self::assertFalse($tool->execute(['point' => '60k'], $context)->isError);
        self::assertSame('60000', $this->limits->point(ContextLimitRepository::MEMBER, $plain->id));
    }
}
