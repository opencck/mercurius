<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent\Tool;

use Amp\NullCancellation;
use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\App\Agent\Tool\Agents\MembersTool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Service\PolicyService;
use OpenCCK\Domain\Agent\RunLimits;
use OpenCCK\Domain\Entity\Permission;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Test\Support\InMemoryPolicyRepository;
use OpenCCK\Test\Support\InMemoryMemberRepository;

final class MembersToolTest extends AsyncTestCase {
    public function testTheAgentOwnerDecidesTheRoleOfAMemberWithoutACard(): void {
        $members = new InMemoryMemberRepository();
        $agentOwner = $members->ensureAgentOwner('telegram', '42', 'Сергей Иванов');
        $roman = $members->createVisitor('telegram', '529769761', 'Roman');
        $policies = new PolicyService(new InMemoryPolicyRepository(), new RunLimits(30, 100_000, 900, 120));
        $tool = new MembersTool($members, $policies);
        $context = new ToolContext(1, 1, $agentOwner, new NullCancellation());

        self::assertSame(\OpenCCK\Domain\Agent\DangerClass::Read, $tool->danger([]));
        // spec: brief/members.md#выдача-прав-и-владение — granting rights is always a card, in the owner's private chat
        self::assertSame(\OpenCCK\Domain\Agent\DangerClass::Irreversible, $tool->danger(['action' => 'decide']));
        $inGroup = new MembersTool($members, $policies, privateChat: static fn(int $conversation): bool => false);
        self::assertTrue($inGroup->execute(['action' => 'decide', 'id' => $roman->id, 'role' => 'user'], $context)->isError, 'only in the private chat of the owner');
        self::assertFalse($tool->execute(['action' => 'decide', 'id' => $roman->id, 'role' => 'user'], $context)->isError);
        self::assertSame([Role::user(), MemberStatus::Active], [$members->find($roman->id)?->role, $members->find($roman->id)?->status]);

        $tool->execute(['action' => 'decide', 'id' => $roman->id, 'role' => 'rejected'], $context);
        self::assertSame(MemberStatus::Rejected, $members->find($roman->id)?->status, 'a decision can be changed');
        self::assertTrue($tool->execute(['action' => 'decide', 'id' => $agentOwner->id, 'role' => 'user'], $context)->isError, 'the owner stays the owner');
        self::assertTrue($tool->execute(['action' => 'decide', 'id' => $roman->id, 'role' => 'admin'], new ToolContext(1, 2, $roman, new NullCancellation()))->isError, 'only the owner decides');
    }

    public function testAMemberWhoIsNoLongerActiveIsCutOff(): void {
        $members = new InMemoryMemberRepository();
        $agentOwner = $members->ensureAgentOwner('telegram', '42', 'Сергей Иванов');
        $roman = $members->createVisitor('telegram', '529769761', 'Roman');
        /** @var \ArrayObject<int, int> $left */
        $left = new \ArrayObject();
        $tool = new MembersTool($members, new PolicyService(new InMemoryPolicyRepository(), new RunLimits(30, 100_000, 900, 120)), left: static function (int $id) use ($left): void {
            $left->append($id);
        });
        $context = new ToolContext(1, 1, $agentOwner, new NullCancellation());
        $tool->execute(['action' => 'decide', 'id' => $roman->id, 'role' => 'user'], $context);
        self::assertSame([], $left->getArrayCopy(), 'an active member keeps the connections');
        $tool->execute(['action' => 'decide', 'id' => $roman->id, 'role' => 'rejected'], $context);
        self::assertSame([$roman->id], $left->getArrayCopy(), 'the open connections of a rejected member end');
    }

    public function testOwnRolesAreGivenAndAHolderOfThePowerGivesNoMoreThanTheirOwn(): void {
        // spec: brief/members.md#свои-роли
        Role::define('trader', 'Трейдер', 15, [Permission::Tools]);
        Role::define('steward', 'Распорядитель', 16, [Permission::Tools, Permission::Members]);
        try {
            $members = new InMemoryMemberRepository();
            $agentOwner = $members->ensureAgentOwner('telegram', '42', 'Владелец');
            $steward = new Member(2, MemberType::Human, Role::of('steward'), 'Распорядитель', MemberStatus::Active);
            $members->put($steward, 'telegram', '2');
            $guest = $members->createVisitor('telegram', '3', 'Гость');
            $tool = new MembersTool($members, new PolicyService(new InMemoryPolicyRepository(), new RunLimits(30, 100_000, 900, 120)));
            $byAgentOwner = new ToolContext(1, 1, $agentOwner, new NullCancellation());
            $bySteward = new ToolContext(1, 2, $steward, new NullCancellation());

            self::assertFalse($tool->execute(['action' => 'decide', 'id' => $guest->id, 'role' => 'trader'], $byAgentOwner)->isError);
            self::assertSame(Role::of('trader'), $members->find($guest->id)?->role);

            self::assertFalse($tool->execute(['action' => 'list'], $bySteward)->isError, 'the holder sees the members');
            self::assertFalse($tool->execute(['action' => 'decide', 'id' => $guest->id, 'role' => 'reader'], $bySteward)->isError);
            self::assertTrue($tool->execute(['action' => 'decide', 'id' => $guest->id, 'role' => 'admin'], $bySteward)->isError, 'no role above their own');
            self::assertTrue($tool->execute(['action' => 'decide', 'id' => $steward->id, 'role' => 'trader'], $bySteward)->isError, 'not their own role');
            self::assertTrue($tool->execute(['action' => 'decide', 'id' => $agentOwner->id, 'role' => 'trader'], $bySteward)->isError);
        } finally {
            Role::reset();
        }
    }

    public function testTheAgentOwnerFindsAMemberByNameWithHisRights(): void {
        $members = new InMemoryMemberRepository();
        $agentOwner = $members->ensureAgentOwner('telegram', '42', 'Сергей Иванов');
        $visitor = $members->createVisitor('telegram', '100200300', 'Сергей Петров');
        $members->decideVisitor($visitor->id, Role::user(), MemberStatus::Active);
        $policies = new PolicyService(new InMemoryPolicyRepository(), new RunLimits(30, 100_000, 900, 120));
        $tool = new MembersTool($members, $policies);
        $context = new ToolContext(1, 1, $agentOwner, new NullCancellation());

        $found = $tool->execute(['query' => 'петров'], $context)->content;
        self::assertStringStartsWith('#2 Сергей Петров — человек, роль user, active', $found);
        // spec: brief/models.md#команды-model-и-effort — only the tool of the permission models, which a user has
        self::assertStringContainsString('инструменты: chat_model;', $found, 'a new user starts without other tools');
        self::assertStringContainsString('#1 Сергей Иванов', $tool->execute([], $context)->content);
        self::assertSame('Участника «сидоров» нет.', $tool->execute(['query' => 'Сидоров'], $context)->content);

        $user = $members->find($visitor->id);
        self::assertNotNull($user);
        self::assertTrue($tool->execute([], new ToolContext(1, 2, $user, new NullCancellation()))->isError, 'only the owner sees the list');
    }

    public function testAnAgentIsShownWithItsKeyAndFoundByIt(): void {
        $members = new InMemoryMemberRepository();
        $agentOwner = $members->ensureAgentOwner('telegram', '42', 'Owner');
        $main = $members->createAgent('mercurius', Role::user());
        $orphan = $members->createAgent('mercurius-03b8330c', Role::user());
        $keys = [['name' => 'mercurius', 'fingerprint' => 'SHA256:03b8330cfa3e39768506b215efd119ac68fdadfcbb833e31be3545e84dd0fc0b', 'member' => $main->id, 'revoked' => false]];
        $tool = new MembersTool($members, new PolicyService(new InMemoryPolicyRepository(), new RunLimits(30, 100_000, 900, 120)), static fn(): array => $keys);
        $context = new ToolContext(1, 1, $agentOwner, new NullCancellation());

        $found = $tool->execute(['query' => '03b8330c'], $context)->content;
        self::assertStringContainsString('#' . $main->id . ' mercurius', $found, 'found by its key');
        self::assertStringContainsString('ключ SHA256:03b8330c', $found);
        self::assertStringContainsString('#' . $orphan->id . ' mercurius-03b8330c', $found, 'the name matches too');
        self::assertStringContainsString('без ключа', $found, 'an agent without a key cannot connect: the owner sees it');
    }

    public function testAnAgentsToolsAreSaidToServeItsRequestsNotToBeItsOwn(): void {
        // spec: brief/agent-loop.md#политика-участника — an agent's tools are what this agent uses on its requests; the
        //       agent itself gets the fixed set of A2A and /mcp, so the owner is not told it can now call send_message
        $members = new InMemoryMemberRepository();
        $agentOwner = $members->ensureAgentOwner('telegram', '42', 'Owner');
        $members->createAgent('claude', Role::user());
        $members->createVisitor('telegram', '7', 'Roman');
        $tool = new MembersTool($members, new PolicyService(new InMemoryPolicyRepository(), new RunLimits(30, 100_000, 900, 120)));
        $context = new ToolContext(1, 1, $agentOwner, new NullCancellation());

        $agent = $tool->execute(['query' => 'claude'], $context)->content;
        self::assertStringContainsString('message_send', $agent, 'how the agent asks for them');
        self::assertStringContainsString('/mcp', $agent);
        $person = $tool->execute(['query' => 'Roman'], $context)->content;
        self::assertStringNotContainsString('/mcp', $person);
    }

    public function testAgentOwnersAreAddedByAgentOwnerAndTakenAwayByDecide(): void {
        // spec: brief/members.md#свои-роли — /owner adds an owner; another owner takes the role away, never the last
        $members = new InMemoryMemberRepository();
        $agentOwner = $members->ensureAgentOwner('telegram', '42', 'Сергей');
        $roman = $members->createVisitor('telegram', '7', 'Roman');
        $members->decideVisitor($roman->id, Role::user(), MemberStatus::Active);
        $tool = new MembersTool($members, new PolicyService(new InMemoryPolicyRepository(), new RunLimits(30, 100_000, 900, 120)));
        $context = new ToolContext(1, 1, $agentOwner, new NullCancellation());

        self::assertTrue($tool->execute(['action' => 'decide', 'id' => $roman->id, 'role' => 'admin'], $context)->isError, 'an owner role is given by /owner only');
        self::assertFalse($members->find($roman->id)?->isAgentOwner());

        $members->addAgentOwner($roman->id);
        self::assertFalse($tool->execute(['action' => 'decide', 'id' => $roman->id, 'role' => 'user'], $context)->isError);
        self::assertSame(['user'], array_values(array_map(static fn(Member $m): string => $m->role->value, array_filter($members->all(), static fn(Member $m): bool => $m->id === $roman->id))));
        self::assertTrue($tool->execute(['action' => 'decide', 'id' => $agentOwner->id, 'role' => 'user'], $context)->isError, 'not oneself, and never the last');
    }

    public function testDecideOffersNoAgentOwnerRoleAndSaysHowToGiveRights(): void {
        // spec: brief/members.md#свои-роли — an owner is added by /owner only, so decide does not offer that role
        $members = new InMemoryMemberRepository();
        $agentOwner = $members->ensureAgentOwner('telegram', '42', 'Сергей');
        $tool = new MembersTool($members, new PolicyService(new InMemoryPolicyRepository(), new RunLimits(30, 100_000, 900, 120)));

        $schema = (string) json_encode($tool->definition()->parameters);
        self::assertStringNotContainsString('"admin"', $schema);
        self::assertStringContainsString('"user"', $schema);
        $refused = $tool->execute(['action' => 'decide', 'id' => $agentOwner->id, 'role' => 'admin'], new ToolContext(1, 1, $agentOwner, new NullCancellation()));
        self::assertTrue($refused->isError);
        self::assertStringContainsString('set_member_policy', $refused->content, 'the refusal says how an agent gets its rights');
    }

    public function testAnAlwaysGrantCoversOnlyThisMemberAndRole(): void {
        // spec: brief/agent-loop.md#разрешения-навсегда — the key of a role decision names the member and the role
        $tool = new MembersTool(new InMemoryMemberRepository(), new PolicyService(new InMemoryPolicyRepository(), new RunLimits(30, 100_000, 900, 120)));

        self::assertSame('member-role:32:user', $tool->grantKey(['action' => 'decide', 'id' => 32, 'role' => 'user']));
        self::assertNotSame($tool->grantKey(['action' => 'decide', 'id' => 32, 'role' => 'user']), $tool->grantKey(['action' => 'decide', 'id' => 33, 'role' => 'user']));
        self::assertNull($tool->grantKey(['action' => 'list']));
    }
}
