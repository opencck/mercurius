<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Machine;

use Amp\NullCancellation;
use OpenCCK\App\Agent\Tool\Machines\MachineConnectTool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Machine\ConnectRelease;
use OpenCCK\App\Machine\EnrollCode;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Agent\MemberPolicy;
use OpenCCK\Domain\Agent\RunLimits;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Entity\Permission;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Test\Support\FakeMessenger;
use OpenCCK\Test\Support\InMemoryConversationRepository;
use OpenCCK\Test\Support\InMemoryMachineRepository;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use PHPUnit\Framework\TestCase;

/**
 * spec: brief/connections.md#регистрация-машины — the command goes to the private chat past the model; the model gets
 *       only that it was sent and until when
 */
final class MachineConnectToolTest extends TestCase {
    private const KEY = 'SHA256:0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';

    private InMemoryMachineRepository $machines;
    private InMemoryMemberRepository $members;
    private InMemoryConversationRepository $conversations;
    private FakeMessenger $messenger;
    private Member $agentOwner;
    private Member $roman;

    protected function setUp(): void {
        $this->machines = new InMemoryMachineRepository();
        $this->members = new InMemoryMemberRepository();
        $this->conversations = new InMemoryConversationRepository();
        $this->messenger = new FakeMessenger();
        $this->agentOwner = $this->members->ensureAgentOwner('telegram', '42', 'Owner');
        $roman = $this->members->createVisitor('telegram', '77', 'Roman');
        // spec: brief/connections.md#права-и-принадлежность — a member connects machines with the permission machines
        $role = Role::define('maker', 'Maker', 25, [Permission::Tools, Permission::Machines]);
        $this->roman = $this->members->decideVisitor($roman->id, $role, MemberStatus::Active) ?? $roman;
    }

    protected function tearDown(): void {
        Role::reset();
    }

    private function tool(?string $server = 'https://agent.example', ?string $key = self::KEY): MachineConnectTool {
        return new MachineConnectTool(new EnrollCode($this->machines), $this->conversations, $this->members, $this->messenger, 'telegram', $server, $key, new ConnectRelease('84e5892', null, []));
    }

    private function context(Member $sender, int $conversation): ToolContext {
        return new ToolContext(1, $conversation, $sender, new NullCancellation(), approved: true);
    }

    /** @return list<array{string, string, string}> */
    private function sends(): array {
        return array_values(array_filter($this->messenger->log, static fn(array $e): bool => $e[0] === 'send'));
    }

    public function testTheCommandGoesToThePrivateChatAndTheModelDoesNotSeeTheCode(): void {
        $conversation = $this->conversations->openConversation($this->agentOwner->id, 'telegram', '42');
        $tool = $this->tool();
        $args = $tool->prepare(['os' => 'linux', 'arch' => 'amd64'], $this->agentOwner, $this->policy('member:' . $this->agentOwner->id), new NullCancellation());

        $result = $tool->execute($args, $this->context($this->agentOwner, $conversation));

        self::assertFalse($result->isError, $result->content);
        $sends = $this->sends();
        self::assertCount(1, $sends);
        self::assertSame('42', $sends[0][1]);
        self::assertSame(1, preg_match('/--code \'([A-Z2-7]{32})\'/', $sends[0][2], $m));
        self::assertStringContainsString('https://agent.example', $sends[0][2], 'the person checks the address (Б2)');
        self::assertStringNotContainsString($m[1] ?? '?', $result->content, 'the code never reaches the model (Б1)');
        self::assertMatchesRegularExpression('/\d\d:\d\d UTC/', $result->content, 'the model knows until when');
        self::assertSame(1, $this->machines->liveCodesOf($this->agentOwner->id));
    }

    public function testAskedInAProjectGroupTheCommandStillGoesToThePrivateChat(): void {
        $conversation = $this->conversations->openConversation($this->roman->id, 'telegram', '-100', '7');
        $tool = $this->tool();
        $args = $tool->prepare(['os' => 'windows', 'arch' => 'amd64'], $this->roman, $this->policy('project:5'), new NullCancellation());

        $result = $tool->execute($args, $this->context($this->roman, $conversation));

        self::assertFalse($result->isError, $result->content);
        $sends = $this->sends();
        self::assertCount(2, $sends);
        self::assertSame('77', $sends[0][1], 'the command — to the private chat of who asked (Б13)');
        self::assertStringContainsString('--code', $sends[0][2]);
        self::assertSame('-100', $sends[1][1]);
        self::assertStringNotContainsString('--code', $sends[1][2], 'the group gets only a notice');
        // the code is bound to the project and to the chat where it was asked
        $code = $this->codeIn($sends[0][2]);
        self::assertSame(['memberId' => $this->roman->id, 'projectId' => 5, 'chatId' => '-100', 'threadId' => '7'], (new EnrollCode($this->machines))->spend($code));
    }

    /** spec: brief/connections.md#полный-доступ-по-умолчанию — everything unless the person asks for less; the card names it */
    public function testTheCommandGivesFullAccessUnlessLessIsAsked(): void {
        $conversation = $this->conversations->openConversation($this->agentOwner->id, 'telegram', '42');
        $tool = $this->tool();
        $args = $tool->prepare(['os' => 'windows', 'arch' => 'amd64'], $this->agentOwner, $this->policy('member:' . $this->agentOwner->id), new NullCancellation());
        self::assertStringContainsString('--admin --screen --watch --audio --listen --audio-system', $tool->describe($args));

        self::assertFalse($tool->execute($args, $this->context($this->agentOwner, $conversation))->isError);
        $plain = $tool->prepare(['os' => 'windows', 'arch' => 'amd64', 'screen' => false, 'audio' => false, 'admin' => false], $this->agentOwner, $this->policy('member:' . $this->agentOwner->id), new NullCancellation());
        self::assertFalse($tool->execute($plain, $this->context($this->agentOwner, $conversation))->isError);

        $sends = $this->sends();
        self::assertMatchesRegularExpression("/--code '[A-Z2-7]{32}' --admin --screen --watch --audio --listen --audio-system/", $sends[0][2]);
        self::assertMatchesRegularExpression("/--code '[A-Z2-7]{32}' }?\n/", $sends[1][2], 'less was asked: no flags');
    }

    public function testGivingACodeIsIrreversibleAndGrantedPerContext(): void {
        $tool = $this->tool();
        $args = $tool->prepare(['os' => 'linux', 'arch' => 'amd64'], $this->roman, $this->policy('project:5'), new NullCancellation());

        self::assertSame(DangerClass::Irreversible, $tool->danger($args));
        self::assertSame('machine-connect:project:5', $tool->grantKey($args));
        self::assertFalse($tool->untrusted());
    }

    public function testWithoutTheEntranceTheToolSaysWhy(): void {
        $conversation = $this->conversations->openConversation($this->agentOwner->id, 'telegram', '42');

        $noUrl = $this->tool(null)->execute(['os' => 'linux', 'arch' => 'amd64', 'context' => 'member:1'], $this->context($this->agentOwner, $conversation));
        $noVault = $this->tool('https://agent.example', null)->execute(['os' => 'linux', 'arch' => 'amd64', 'context' => 'member:1'], $this->context($this->agentOwner, $conversation));

        self::assertTrue($noUrl->isError);
        self::assertStringContainsString('APP_URL', $noUrl->content);
        self::assertTrue($noVault->isError);
        self::assertStringContainsString('SECRETS_MASTER_KEY', $noVault->content);
        self::assertSame([], $this->sends());
    }

    public function testASixthLiveCodeIsRefused(): void {
        $conversation = $this->conversations->openConversation($this->agentOwner->id, 'telegram', '42');
        $tool = $this->tool();
        for ($i = 0; $i < EnrollCode::MAX_LIVE; $i++) {
            self::assertFalse($tool->execute(['os' => 'linux', 'arch' => 'amd64', 'context' => 'member:1'], $this->context($this->agentOwner, $conversation))->isError);
        }

        $sixth = $tool->execute(['os' => 'linux', 'arch' => 'amd64', 'context' => 'member:1'], $this->context($this->agentOwner, $conversation));

        self::assertTrue($sixth->isError);
        self::assertCount(EnrollCode::MAX_LIVE, $this->sends());
    }

    public function testWithoutThePermissionTheCodeIsNotGiven(): void {
        $conversation = $this->conversations->openConversation($this->roman->id, 'telegram', '77');
        $plain = $this->members->setRole($this->roman->id, Role::user(), MemberStatus::Active);
        self::assertNotNull($plain);

        $result = $this->tool()->execute(['os' => 'linux', 'arch' => 'amd64', 'context' => 'member:' . $plain->id], $this->context($plain, $conversation));

        self::assertTrue($result->isError);
        self::assertSame([], $this->sends());
    }

    private function policy(string $context): MemberPolicy {
        return (new MemberPolicy(null, new RunLimits(10, 1000, 60, 30), null, true))->withMcpContext($context);
    }

    private function codeIn(string $text): string {
        self::assertSame(1, preg_match('/--code \'([A-Z2-7]{32})\'/', $text, $m));
        return $m[1] ?? '';
    }

    /** spec: brief/connections.md#подсказка-о-папке-проекта — no code for a computer that is on the line already */
    public function testAMachineOnTheLineIsNotConnectedAgain(): void {
        $m = $this->machines->add($this->agentOwner->id, null, 'desk', \OpenCCK\Domain\Machine\Machine::TYPE_MACHINE, self::KEY, 'k', ['os' => 'windows', 'arch' => 'amd64', 'host' => 'h', 'user' => 'u'], \OpenCCK\Domain\Machine\Machine::ACTIVE, '42', null);
        $tool = new MachineConnectTool(new EnrollCode($this->machines), $this->conversations, $this->members, $this->messenger, 'telegram', 'https://agent.example', self::KEY, new ConnectRelease('84e5892', null, []), static fn(Member $sender, ?int $project): array => $project === 5 ? [$m] : []);
        $context = $this->context($this->agentOwner, 1);
        $refused = $tool->refuseEarly(['os' => 'windows', 'context' => 'project:5'], $context);
        self::assertNotNull($refused);
        self::assertStringContainsString('desk', $refused->content);
        self::assertNull($tool->refuseEarly(['os' => 'windows', 'context' => 'project:5', 'another' => true], $context), 'one more computer');
        self::assertNull($tool->refuseEarly(['os' => 'windows', 'context' => 'member:1'], $context));
        self::assertNull($tool->refuseEarly(['os' => 'windows', 'context' => 'project:6'], $context));
    }
}
