<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent\Model;

use OpenCCK\App\Agent\Model\ReasoningEfforts;
use OpenCCK\Domain\Agent\EffortScope;
use OpenCCK\Test\Support\InMemoryReasoningEffortRepository;
use PHPUnit\Framework\TestCase;

/**
 * spec: brief/models.md#усилие-мышления — the effort of a request: the one of the task, then the role's in the context
 *       of the run, then the role's setting, then the common one
 */
final class ReasoningEffortsTest extends TestCase {
    /** @var array<string, string> */
    private array $settings = ['LLM_REASONING_EFFORT' => 'low'];
    private InMemoryReasoningEffortRepository $overrides;
    private ReasoningEfforts $efforts;

    protected function setUp(): void {
        $this->overrides = new InMemoryReasoningEffortRepository();
        $this->efforts = new ReasoningEfforts(fn(string $key): ?string => $this->settings[$key] ?? null, $this->overrides);
    }

    public function testTheCommonEffortStandsWhenNothingElseIsSet(): void {
        self::assertSame('low', $this->efforts->effective(null, 'main', null));
        self::assertSame(['effort' => 'low', 'source' => 'default'], $this->efforts->explain('main', null));
    }

    public function testTheSettingOfARoleIsAboveTheCommonOneAndReadEveryTime(): void {
        $this->settings['LLM_STRONG_REASONING_EFFORT'] = 'high';

        self::assertSame('high', $this->efforts->effective(null, 'strong', null));
        self::assertSame('low', $this->efforts->effective(null, 'cheap', null), 'another role keeps the common one');
        $this->settings['LLM_STRONG_REASONING_EFFORT'] = '';
        self::assertSame('low', $this->efforts->effective(null, 'strong', null), 'an empty setting is not set');
    }

    public function testTheContextIsAboveTheRoleAndTheTaskAboveAll(): void {
        $this->settings['LLM_MAIN_REASONING_EFFORT'] = 'medium';
        $project = EffortScope::project(3);
        $this->overrides->set($project, 'main', 'max');

        self::assertSame('max', $this->efforts->effective(null, 'main', $project));
        self::assertSame(['effort' => 'max', 'source' => 'context'], $this->efforts->explain('main', $project));
        self::assertSame('medium', $this->efforts->effective(null, 'main', EffortScope::project(4)), 'another project has its own');
        self::assertSame('high', $this->efforts->effective('high', 'main', $project), 'the effort the orchestrator gave a part wins');
    }

    public function testAGroupWithoutAProjectHasNoOverride(): void {
        $this->settings['LLM_MAIN_REASONING_EFFORT'] = 'medium';
        $this->overrides->set(EffortScope::agentOwners(), 'main', 'max');

        self::assertSame('medium', $this->efforts->effective(null, 'main', null));
    }

    public function testARoleWithoutItsOwnSettingIsMain(): void {
        $this->settings['LLM_MAIN_REASONING_EFFORT'] = 'high';

        self::assertSame('high', $this->efforts->effective(null, 'media', null));
        self::assertSame('high', $this->efforts->effective(null, '', null));
    }

    public function testNoneIsSentAndAnUnsetCommonEffortSendsNothing(): void {
        $this->settings['LLM_CHEAP_REASONING_EFFORT'] = 'none';
        self::assertSame('none', $this->efforts->effective(null, 'cheap', null), 'thinking off where the provider allows');
        $this->settings = [];
        self::assertNull($this->efforts->effective(null, 'main', null), 'nothing set — no field, as before');
    }

    public function testTheEffortSettingsWorkWithoutARestart(): void {
        // read at every request: /set must not ask for a restart
        foreach ([ReasoningEfforts::COMMON, 'LLM_CHEAP_REASONING_EFFORT', 'LLM_MAIN_REASONING_EFFORT', 'LLM_STRONG_REASONING_EFFORT'] as $key) {
            self::assertContains($key, \OpenCCK\App\Settings\SettingsCatalog::LIVE, $key);
        }
    }

    public function testACommonNoneSendsNothingAsBeforeAndARolesNoneTurnsThinkingOff(): void {
        // the common LLM_REASONING_EFFORT=none of an upgraded instance keeps meaning "no field"
        $this->settings = ['LLM_REASONING_EFFORT' => 'none', 'LLM_CHEAP_REASONING_EFFORT' => 'none'];

        self::assertNull($this->efforts->effective(null, 'main', null));
        self::assertSame('none', $this->efforts->effective(null, 'cheap', null));
    }

    public function testAScopeIsWrittenAndReadBack(): void {
        foreach ([EffortScope::agentOwners(), EffortScope::project(12), EffortScope::member(7)] as $scope) {
            self::assertEquals($scope, EffortScope::parse($scope->toString()));
        }
        self::assertSame('project:12', EffortScope::project(12)->toString());
        self::assertNull(EffortScope::parse(null));
        self::assertNull(EffortScope::parse('nonsense'));
    }
}
