<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\Domain\Agent;

use InvalidArgumentException;
use OpenCCK\Domain\Agent\MemberPolicy;
use OpenCCK\Domain\Agent\RunLimits;
use OpenCCK\Domain\Agent\SandboxLimits;
use PHPUnit\Framework\TestCase;

final class MemberPolicyTest extends TestCase {
    private function agentOwner(): MemberPolicy {
        return new MemberPolicy(null, new RunLimits(30, 400_000, 900, 120), new SandboxLimits(5_000, 512, 600, 2_000, 4), true);
    }

    public function testOverridesCannotExceedAgentOwner(): void {
        $base = new MemberPolicy([], new RunLimits(30, 400_000, 900, 120), null, false);
        $policy = MemberPolicy::fromArray(['max_turns' => 999, 'token_budget' => 1000], $base)->capTo($this->agentOwner());

        self::assertSame(30, $policy->run->maxTurns);
        self::assertSame(1000, $policy->run->tokenBudget);
    }

    public function testToolsAreIntersectedWithAgentOwner(): void {
        $agentOwner = new MemberPolicy(['http_request'], new RunLimits(30, 400_000, 900, 120), null, true);
        $policy = (new MemberPolicy(['http_request', 'run_command'], new RunLimits(5, 10, 10, 10), null, true))->capTo($agentOwner);

        self::assertSame(['http_request'], $policy->tools);
        self::assertTrue($policy->allowsTool('http_request'));
        self::assertFalse($policy->allowsTool('run_command'));
    }

    public function testAllToolsWhenNull(): void {
        self::assertTrue($this->agentOwner()->allowsTool('anything'));
    }

    public function testApprovalNeedsBoth(): void {
        $agentOwner = new MemberPolicy(null, new RunLimits(30, 400_000, 900, 120), null, false);
        $policy = (new MemberPolicy(null, new RunLimits(5, 10, 10, 10), null, true))->capTo($agentOwner);

        self::assertFalse($policy->mayRequestApproval);
    }

    public function testTheAgentOwnerInAGroupKeepsTheCardAndTheLimitsButNotTheTools(): void {
        $agentOwner = new MemberPolicy(null, new RunLimits(50, 1000, 100, 100), null, true);
        $weakest = new MemberPolicy(['web_search'], new RunLimits(5, 10, 10, 10), null, false);

        $mine = $agentOwner->narrowedBy($weakest, agentOwnersRun: true);
        $theirs = $agentOwner->narrowedBy($weakest);

        // spec: brief/channels.md#права-запуска-в-группе — the card goes to the owner with the exact call
        self::assertTrue($mine->mayRequestApproval);
        self::assertSame(['web_search'], $mine->tools);
        // spec: brief/channels.md#права-запуска-в-группе — turns, tokens and time of the owner's run are not narrowed
        self::assertSame(50, $mine->run->maxTurns);
        self::assertSame(1000, $mine->run->tokenBudget);
        self::assertSame(100, $mine->run->runTimeout);
        self::assertSame(5, $theirs->run->maxTurns);
        self::assertFalse($theirs->mayRequestApproval);
        self::assertFalse((new MemberPolicy(null, new RunLimits(5, 10, 10, 10), null, false))->narrowedBy($weakest, agentOwnersRun: true)->mayRequestApproval, 'kept, not given');
    }

    public function testSandboxLimitsAreCapped(): void {
        $base = new MemberPolicy([], new RunLimits(30, 400_000, 900, 120), new SandboxLimits(10_000, 10, 10, 10, 10), false);
        $policy = $base->capTo($this->agentOwner());

        self::assertNotNull($policy->sandbox);
        self::assertSame(5_000, $policy->sandbox->diskBytes);
        self::assertSame(10, $policy->sandbox->processes);
    }

    public function testFromArrayRoundTrip(): void {
        $overrides = [
            'tools' => ['http_request'],
            'max_turns' => 5,
            'tool_timeout' => 60,
            'may_request_approval' => true,
            'sandbox' => ['disk_bytes' => 100, 'concurrent_commands' => 1],
        ];
        $base = $this->agentOwner();
        $policy = MemberPolicy::fromArray($overrides, $base);

        self::assertSame(['http_request'], $policy->tools);
        self::assertSame(5, $policy->run->maxTurns);
        self::assertSame(400_000, $policy->run->tokenBudget);
        self::assertNotNull($policy->sandbox);
        self::assertSame(100, $policy->sandbox->diskBytes);
        self::assertSame(512, $policy->sandbox->processes);
        self::assertEquals($policy, MemberPolicy::fromArray($policy->toArray(), $base));
    }

    public function testUnknownKeyIsRejected(): void {
        $this->expectException(InvalidArgumentException::class);
        MemberPolicy::fromArray(['max_turnz' => 5], $this->agentOwner());
    }

    public function testNonPositiveLimitIsRejected(): void {
        $this->expectException(InvalidArgumentException::class);
        MemberPolicy::fromArray(['max_turns' => 0], $this->agentOwner());
    }
}
