<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent\Tool;

use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\App\Agent\Tool\ResultCleaner;
use OpenCCK\App\Service\PolicyService;
use OpenCCK\Domain\Agent\RunLimits;
use OpenCCK\Domain\Agent\SandboxLimits;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Test\Support\FakeSandbox;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use OpenCCK\Test\Support\InMemoryPolicyRepository;
use OpenCCK\Test\Support\InMemoryResultFileRepository;

/** spec: brief/agent-loop.md#файлы-результатов */
final class ResultCleanerTest extends AsyncTestCase {
    public function testEveryHomeIsCleanedByOneConstantCommand(): void {
        $members = new InMemoryMemberRepository();
        $agentOwner = $members->ensureAgentOwner('telegram', '42', 'Owner');
        $user = $members->decideVisitor($members->createVisitor('telegram', '56', 'Костя')->id, Role::user(), MemberStatus::Active);
        self::assertNotNull($user);
        $sandbox = new FakeSandbox();
        $policies = new PolicyService(new InMemoryPolicyRepository(), new RunLimits(30, 1000, 900, 120), new SandboxLimits(100_000_000, 64, 60, 1_000_000_000, 4));

        $cleaned = (new ResultCleaner($members, $policies, $sandbox, new InMemoryResultFileRepository()))->run();

        self::assertSame(3, $cleaned, 'the owner, the shared folder of the owners and the user');
        self::assertSame(array_map(static fn(int $holder): string => 'exec ' . $holder . ' ' . ResultCleaner::command() . ' @. t60', [$agentOwner->id, 0, $user->id]), $sandbox->calls);
        self::assertStringContainsString('-mtime +13 -delete', ResultCleaner::command());
    }
}
