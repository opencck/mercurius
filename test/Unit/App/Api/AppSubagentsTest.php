<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Api;

use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\App\Agent\Delegation\BackgroundDelegations;
use OpenCCK\App\Agent\Delegation\SubagentRunner;
use OpenCCK\App\Agent\Model\ModelRoles;
use OpenCCK\App\Api\AppChatError;
use OpenCCK\App\Api\AppSubagents;
use OpenCCK\Domain\Agent\RunLimits;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Test\Support\AgentStack;
use OpenCCK\Test\Support\InMemoryDelegationRepository;
use OpenCCK\Test\Support\InMemoryModelStores;
use OpenCCK\Test\Support\ScriptedLlm;
use Psr\Log\NullLogger;

/**
 * spec: brief/client-app.md#задания-и-службы-в-приложении
 */
final class AppSubagentsTest extends AsyncTestCase {
    public function testTheSubagentsOfAContextAreListedAndStoppedByWhoStartedThem(): void {
        $stack = new AgentStack(new ScriptedLlm([]), new RunLimits(30, 1_000_000, 900, 120));
        $stores = new InMemoryModelStores();
        $roles = new ModelRoles($stores, $stores);
        $roles->seed();
        $delegations = new InMemoryDelegationRepository();
        $delegations->contextOf = static fn(int $conversation): ?string => $conversation === 20 ? 'project:3' : null;
        $runner = new SubagentRunner($stack->loop, $stack->runs, $stack->transcript, $stack->conversations, $stack->registry, $roles, 15, 100_000, new NullLogger());
        $background = new BackgroundDelegations($runner, $delegations, $stack->runs, $stack->members, $stack->policies, new NullLogger());
        $own = $delegations->create(10, 1, 7, 'c1', 1000, [['part' => ['goal' => 'Найти вакансии'], 'share' => 500]]);
        $delegations->create(20, 2, 7, 'c2', 1000, [['part' => ['goal' => 'Проверить отклики'], 'share' => 500]]);

        $anya = new Member(7, MemberType::Human, Role::user(), 'Аня');
        $boris = new Member(8, MemberType::Human, Role::user(), 'Борис');
        $sees = static fn(Member $m, string $context): bool => $context === 'member:' . $m->id || $context === 'project:3';
        $panel = new AppSubagents($delegations, $background, $sees);

        $mine = $panel->list($anya, 'member:7');
        self::assertCount(1, $mine);
        self::assertStringContainsString('Найти вакансии', json_encode($mine, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        self::assertSame(['stop'], ($mine[0] ?? [])['actions'] ?? null);
        $project = $panel->list($boris, 'project:3');
        self::assertCount(1, $project);
        self::assertSame([], ($project[0] ?? [])['actions'] ?? null, 'another member sees, but does not act');

        try {
            $panel->list($boris, 'member:7');
            self::fail('another member\'s own context');
        } catch (AppChatError) {
        }
        try {
            $panel->act($boris, $own->id, 'stop', 0, '');
            self::fail('only who started it');
        } catch (AppChatError) {
        }
        self::assertTrue($panel->act($anya, $own->id, 'stop', 0, '')['ok']);
        self::assertSame([], ($panel->list($anya, 'member:7')[0] ?? [])['actions'] ?? null, 'stopped: nothing more to do');
    }

    /** spec: brief/client-app.md#задания-и-службы-в-приложении — the parts a turn waited for stand among the background ones */
    public function testThePartsATurnWaitsForAreListedToo(): void {
        $stack = new AgentStack(new ScriptedLlm([]), new RunLimits(30, 1_000_000, 900, 120));
        $stores = new InMemoryModelStores();
        $roles = new ModelRoles($stores, $stores);
        $roles->seed();
        $delegations = new InMemoryDelegationRepository();
        $runner = new SubagentRunner($stack->loop, $stack->runs, $stack->transcript, $stack->conversations, $stack->registry, $roles, 15, 100_000, new NullLogger());
        $background = new BackgroundDelegations($runner, $delegations, $stack->runs, $stack->members, $stack->policies, new NullLogger());
        $delegations->create(10, 5, 7, 'c1', 1000, [['part' => ['goal' => 'фон'], 'share' => 500]]);
        $panel = new AppSubagents($delegations, $background, static fn(): bool => true);
        $part = static fn(string $state): array => ['run' => 9, 'goal' => 'x', 'state' => $state];
        $panel->useGiven(static fn(): array => [
            ['run' => 8, 'call' => 'a', 'parts' => [$part('done'), $part('running')], 'going' => true],
            // the same call read a moment later, a background one, one a restart cut off
            ['run' => 8, 'call' => 'a', 'parts' => [$part('done')], 'going' => false],
            ['run' => 5, 'call' => 'c1', 'parts' => [$part('running')], 'going' => true],
            ['run' => 4, 'call' => 'b', 'parts' => [$part('waiting')], 'going' => false],
            ['run' => 3, 'call' => 'b', 'parts' => [$part('failed'), $part('done')], 'going' => false],
        ]);

        $rows = $panel->list(new Member(7, MemberType::Human, Role::user(), 'Аня'), 'member:7');
        self::assertSame([[8, 'running'], [5, 'running'], [4, 'stopped'], [3, 'done']], array_map(static fn(array $r): array => [$r['run'], $r['status']], $rows));
        self::assertSame([0, \OpenCCK\App\Agent\Step\StepKey::of(8, 'a'), []], [$rows[0]['id'], $rows[0]['key'], $rows[0]['actions']]);
        self::assertArrayNotHasKey('key', $rows[1]);
    }

    /** spec: brief/client-app.md#события-панелей — a change of a delegation is told with its conversation and member */
    public function testAChangeOfADelegationIsTold(): void {
        $watched = new \OpenCCK\App\Agent\Delegation\WatchedDelegations(new InMemoryDelegationRepository());
        $told = [];
        $watched->watch(static function (int $conversation, int $member) use (&$told): void {
            $told[] = [$conversation, $member];
        });
        $made = $watched->create(10, 1, 7, 'c1', 1000, [['part' => ['goal' => 'x'], 'share' => 500]], 60);
        $watched->finish($made->id, 'done', 'ok');
        self::assertSame([[10, 7], [10, 7]], $told);
    }
}
