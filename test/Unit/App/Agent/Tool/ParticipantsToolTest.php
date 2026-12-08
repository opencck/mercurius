<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent\Tool;

use Amp\NullCancellation;
use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\App\Agent\Tool\Agents\ParticipantsTool;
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

final class ParticipantsToolTest extends AsyncTestCase {
    public function testTheOwnerDecidesTheRoleOfAParticipantWithoutACard(): void {
        $principals = new InMemoryMemberRepository();
        $owner = $principals->ensureOwner('telegram', '42', 'Сергей Иванов');
        $roman = $principals->createVisitor('telegram', '529769761', 'Roman');
        $policies = new PolicyService(new InMemoryPolicyRepository(), new RunLimits(30, 100_000, 900, 120));
        $tool = new ParticipantsTool($principals, $policies);
        $context = new ToolContext(1, 1, $owner, new NullCancellation());

        self::assertSame(\OpenCCK\Domain\Agent\DangerClass::Read, $tool->danger([]));
        // spec: brief/participants.md#выдача-прав-и-владение — granting rights is always a card, in the owner's private chat
        self::assertSame(\OpenCCK\Domain\Agent\DangerClass::Irreversible, $tool->danger(['action' => 'decide']));
        $inGroup = new ParticipantsTool($principals, $policies, privateChat: static fn(int $conversation): bool => false);
        self::assertTrue($inGroup->execute(['action' => 'decide', 'id' => $roman->id, 'role' => 'user'], $context)->isError, 'only in the private chat of the owner');
        self::assertFalse($tool->execute(['action' => 'decide', 'id' => $roman->id, 'role' => 'user'], $context)->isError);
        self::assertSame([Role::user(), MemberStatus::Active], [$principals->find($roman->id)?->role, $principals->find($roman->id)?->status]);

        $tool->execute(['action' => 'decide', 'id' => $roman->id, 'role' => 'rejected'], $context);
        self::assertSame(MemberStatus::Rejected, $principals->find($roman->id)?->status, 'a decision can be changed');
        self::assertTrue($tool->execute(['action' => 'decide', 'id' => $owner->id, 'role' => 'user'], $context)->isError, 'the owner stays the owner');
        self::assertTrue($tool->execute(['action' => 'decide', 'id' => $roman->id, 'role' => 'admin'], new ToolContext(1, 2, $roman, new NullCancellation()))->isError, 'only the owner decides');
    }

    public function testOwnRolesAreGivenAndAHolderOfThePowerGivesNoMoreThanTheirOwn(): void {
        // spec: brief/participants.md#свои-роли
        Role::define('trader', 'Трейдер', 15, [Permission::Tools]);
        Role::define('steward', 'Распорядитель', 16, [Permission::Tools, Permission::Participants]);
        try {
            $principals = new InMemoryMemberRepository();
            $owner = $principals->ensureOwner('telegram', '42', 'Владелец');
            $steward = new Member(2, MemberType::Human, Role::of('steward'), 'Распорядитель', MemberStatus::Active);
            $principals->put($steward, 'telegram', '2');
            $guest = $principals->createVisitor('telegram', '3', 'Гость');
            $tool = new ParticipantsTool($principals, new PolicyService(new InMemoryPolicyRepository(), new RunLimits(30, 100_000, 900, 120)));
            $byOwner = new ToolContext(1, 1, $owner, new NullCancellation());
            $bySteward = new ToolContext(1, 2, $steward, new NullCancellation());

            self::assertFalse($tool->execute(['action' => 'decide', 'id' => $guest->id, 'role' => 'trader'], $byOwner)->isError);
            self::assertSame(Role::of('trader'), $principals->find($guest->id)?->role);

            self::assertFalse($tool->execute(['action' => 'list'], $bySteward)->isError, 'the holder sees the participants');
            self::assertFalse($tool->execute(['action' => 'decide', 'id' => $guest->id, 'role' => 'reader'], $bySteward)->isError);
            self::assertTrue($tool->execute(['action' => 'decide', 'id' => $guest->id, 'role' => 'admin'], $bySteward)->isError, 'no role above their own');
            self::assertTrue($tool->execute(['action' => 'decide', 'id' => $steward->id, 'role' => 'trader'], $bySteward)->isError, 'not their own role');
            self::assertTrue($tool->execute(['action' => 'decide', 'id' => $owner->id, 'role' => 'trader'], $bySteward)->isError);
        } finally {
            Role::reset();
        }
    }

    public function testTheOwnerFindsAParticipantByNameWithHisRights(): void {
        $principals = new InMemoryMemberRepository();
        $owner = $principals->ensureOwner('telegram', '42', 'Сергей Иванов');
        $visitor = $principals->createVisitor('telegram', '100200300', 'Сергей Петров');
        $principals->decideVisitor($visitor->id, Role::user(), MemberStatus::Active);
        $policies = new PolicyService(new InMemoryPolicyRepository(), new RunLimits(30, 100_000, 900, 120));
        $tool = new ParticipantsTool($principals, $policies);
        $context = new ToolContext(1, 1, $owner, new NullCancellation());

        $found = $tool->execute(['query' => 'петров'], $context)->content;
        self::assertStringStartsWith('#2 Сергей Петров — человек, роль user, active', $found);
        self::assertStringContainsString('инструменты: нет', $found, 'a new user starts without tools');
        self::assertStringContainsString('#1 Сергей Иванов', $tool->execute([], $context)->content);
        self::assertSame('Участника «сидоров» нет.', $tool->execute(['query' => 'Сидоров'], $context)->content);

        $user = $principals->find($visitor->id);
        self::assertNotNull($user);
        self::assertTrue($tool->execute([], new ToolContext(1, 2, $user, new NullCancellation()))->isError, 'only the owner sees the list');
    }

    public function testAnAgentIsShownWithItsKeyAndFoundByIt(): void {
        $principals = new InMemoryMemberRepository();
        $owner = $principals->ensureOwner('telegram', '42', 'Owner');
        $main = $principals->createAgent('mercurius', Role::user());
        $orphan = $principals->createAgent('mercurius-03b8330c', Role::user());
        $keys = [['name' => 'mercurius', 'fingerprint' => 'SHA256:03b8330cfa3e39768506b215efd119ac68fdadfcbb833e31be3545e84dd0fc0b', 'principal' => $main->id, 'revoked' => false]];
        $tool = new ParticipantsTool($principals, new PolicyService(new InMemoryPolicyRepository(), new RunLimits(30, 100_000, 900, 120)), static fn(): array => $keys);
        $context = new ToolContext(1, 1, $owner, new NullCancellation());

        $found = $tool->execute(['query' => '03b8330c'], $context)->content;
        self::assertStringContainsString('#' . $main->id . ' mercurius', $found, 'found by its key');
        self::assertStringContainsString('ключ SHA256:03b8330c', $found);
        self::assertStringContainsString('#' . $orphan->id . ' mercurius-03b8330c', $found, 'the name matches too');
        self::assertStringContainsString('без ключа', $found, 'an agent without a key cannot connect: the owner sees it');
    }

    public function testAnAgentsToolsAreSaidToServeItsRequestsNotToBeItsOwn(): void {
        // spec: brief/agent-loop.md#права-участника — an agent's tools are what this agent uses on its requests; the
        //       agent itself gets the fixed set of A2A and /mcp, so the owner is not told it can now call send_message
        $principals = new InMemoryMemberRepository();
        $owner = $principals->ensureOwner('telegram', '42', 'Owner');
        $principals->createAgent('claude', Role::user());
        $principals->createVisitor('telegram', '7', 'Roman');
        $tool = new ParticipantsTool($principals, new PolicyService(new InMemoryPolicyRepository(), new RunLimits(30, 100_000, 900, 120)));
        $context = new ToolContext(1, 1, $owner, new NullCancellation());

        $agent = $tool->execute(['query' => 'claude'], $context)->content;
        self::assertStringContainsString('message_send', $agent, 'how the agent asks for them');
        self::assertStringContainsString('/mcp', $agent);
        $person = $tool->execute(['query' => 'Roman'], $context)->content;
        self::assertStringNotContainsString('/mcp', $person);
    }

    public function testOwnersAreAddedByOwnerAndTakenAwayByDecide(): void {
        // spec: brief/participants.md#свои-роли — /owner adds an owner; another owner takes the role away, never the last
        $principals = new InMemoryMemberRepository();
        $owner = $principals->ensureOwner('telegram', '42', 'Сергей');
        $roman = $principals->createVisitor('telegram', '7', 'Roman');
        $principals->decideVisitor($roman->id, Role::user(), MemberStatus::Active);
        $tool = new ParticipantsTool($principals, new PolicyService(new InMemoryPolicyRepository(), new RunLimits(30, 100_000, 900, 120)));
        $context = new ToolContext(1, 1, $owner, new NullCancellation());

        self::assertTrue($tool->execute(['action' => 'decide', 'id' => $roman->id, 'role' => 'admin'], $context)->isError, 'an owner role is given by /owner only');
        self::assertFalse($principals->find($roman->id)?->isOwner());

        $principals->addOwner($roman->id);
        self::assertFalse($tool->execute(['action' => 'decide', 'id' => $roman->id, 'role' => 'user'], $context)->isError);
        self::assertSame(['user'], array_values(array_map(static fn(Member $m): string => $m->role->value, array_filter($principals->all(), static fn(Member $m): bool => $m->id === $roman->id))));
        self::assertTrue($tool->execute(['action' => 'decide', 'id' => $owner->id, 'role' => 'user'], $context)->isError, 'not oneself, and never the last');
    }

    public function testDecideOffersNoOwnerRoleAndSaysHowToGiveRights(): void {
        // spec: brief/participants.md#свои-роли — an owner is added by /owner only, so decide does not offer that role
        $principals = new InMemoryMemberRepository();
        $owner = $principals->ensureOwner('telegram', '42', 'Сергей');
        $tool = new ParticipantsTool($principals, new PolicyService(new InMemoryPolicyRepository(), new RunLimits(30, 100_000, 900, 120)));

        $schema = (string) json_encode($tool->definition()->parameters);
        self::assertStringNotContainsString('"admin"', $schema);
        self::assertStringContainsString('"user"', $schema);
        $refused = $tool->execute(['action' => 'decide', 'id' => $owner->id, 'role' => 'admin'], new ToolContext(1, 1, $owner, new NullCancellation()));
        self::assertTrue($refused->isError);
        self::assertStringContainsString('set_participant_policy', $refused->content, 'the refusal says how an agent gets its rights');
    }

    public function testAnAlwaysGrantCoversOnlyThisParticipantAndRole(): void {
        // spec: brief/agent-loop.md#разрешения-навсегда — the key of a role decision names the participant and the role
        $tool = new ParticipantsTool(new InMemoryMemberRepository(), new PolicyService(new InMemoryPolicyRepository(), new RunLimits(30, 100_000, 900, 120)));

        self::assertSame('participant-role:32:user', $tool->grantKey(['action' => 'decide', 'id' => 32, 'role' => 'user']));
        self::assertNotSame($tool->grantKey(['action' => 'decide', 'id' => 32, 'role' => 'user']), $tool->grantKey(['action' => 'decide', 'id' => 33, 'role' => 'user']));
        self::assertNull($tool->grantKey(['action' => 'list']));
    }
}
