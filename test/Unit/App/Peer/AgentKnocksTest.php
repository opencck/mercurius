<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Peer;

use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Messenger\IncomingCallback;
use Mercurius\Peer\AgentIdentity;
use OpenCCK\App\Peer\AgentRequests;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Test\Support\FakeMessenger;
use OpenCCK\Test\Support\InMemoryPeerRepository;
use OpenCCK\Test\Support\InMemoryMemberRepository;

/**
 * An agent the owner has not let in knocks like a visitor writing to the bot: the owner gets one card and decides —
 * a user, an admin, or a refusal.
 */
final class AgentRequestsTest extends AsyncTestCase {
    private FakeMessenger $messenger;
    private InMemoryPeerRepository $peers;
    private InMemoryMemberRepository $members;
    private AgentRequests $requests;
    private string $fingerprint;
    private \OpenCCK\Test\Support\InMemoryConversationRepository $conversations;
    private \OpenCCK\Test\Support\InMemoryTranscriptRepository $transcript;

    protected function setUp(): void {
        parent::setUp();
        $this->messenger = new FakeMessenger();
        $this->peers = new InMemoryPeerRepository();
        $this->members = new InMemoryMemberRepository();
        $this->members->ensureAgentOwner('telegram', '42', 'Owner');
        $this->conversations = new \OpenCCK\Test\Support\InMemoryConversationRepository();
        $this->transcript = new \OpenCCK\Test\Support\InMemoryTranscriptRepository();
        $this->requests = new AgentRequests($this->peers, $this->members, $this->messenger, '42', maxPending: 2, retryDelays: [], conversations: $this->conversations, transcript: $this->transcript);
        $this->fingerprint = AgentIdentity::generate()->fingerprint();
    }

    private function press(string $data): void {
        $this->requests->handleCallback(new IncomingCallback('telegram', 'cb-' . $data, '42', '42', 'Owner', '100', $data, 'u-' . $data));
    }

    public function testAnUnknownAgentIsShownToTheAgentOwnerOnce(): void {
        $why = $this->requests->knock($this->fingerprint, 'claude-tester', 'https://tester.example', 'ws');
        $this->requests->knock($this->fingerprint, 'claude-tester', 'https://tester.example', 'ws');

        self::assertStringContainsString($this->fingerprint, $why);
        self::assertStringContainsString('owner', $why);
        $cards = $this->messenger->texts('send');
        self::assertCount(1, $cards, 'one card per key');
        self::assertStringContainsString('claude-tester', $cards[0]);
        self::assertStringContainsString('https://tester.example', $cards[0]);
        self::assertStringContainsString($this->fingerprint, $cards[0]);
        $buttons = array_map(static fn(\Mercurius\Messenger\Button $b): string => $b->data, $this->messenger->buttons['100'][0] ?? []);
        self::assertSame(['pa:1:u', 'pa:1:r'], $buttons, 'an agent is never offered an owner role');
        self::assertNull($this->peers->memberByFingerprint($this->fingerprint), 'not let in before the owner decides');
    }

    public function testTheAgentOwnerLetsTheAgentInWithARole(): void {
        $this->requests->knock($this->fingerprint, 'claude-tester', '', 'http');

        $this->press('pa:1:a');
        self::assertNull($this->peers->memberByFingerprint($this->fingerprint), 'an old button of the role admin makes no agent an owner');
        $this->press('pa:1:u');
        $this->press('pa:1:r');

        $id = $this->peers->memberByFingerprint($this->fingerprint);
        self::assertNotNull($id);
        $agent = $this->members->find($id);
        self::assertSame([MemberType::Agent, Role::user(), 'claude-tester'], [$agent?->type, $agent?->role, $agent?->displayName]);
        self::assertSame('edit', $this->messenger->log[1][0] ?? null, 'the card shows the decision');
        self::assertNotNull($this->messenger->answers[2][1] ?? null, 'a second press is already decided');
        self::assertSame(Role::user(), $this->members->find($id)?->role, 'the second press changes nothing');
    }

    public function testARevokedKeyLetInAgainGoesBackToItsAgentAndMakesNoNewOne(): void {
        $agent = $this->members->createAgent('mercurius', Role::user());
        $this->peers->allowKey($agent->id, 'mercurius', $this->fingerprint);
        $this->peers->revokeKey('mercurius');
        $before = count($this->members->all());

        $this->requests->knock($this->fingerprint, 'mercurius', 'https://main.example', 'ws');
        $this->press('pa:1:u');

        self::assertSame($agent->id, $this->peers->memberByFingerprint($this->fingerprint), 'the key is its agent again');
        self::assertCount($before, $this->members->all(), 'no second member for the same key');
        self::assertStringContainsString('mercurius', implode("
", $this->messenger->texts('edit')));
    }

    public function testATakenNameGetsATailOfTheKey(): void {
        $neighbour = $this->members->createAgent('neighbour', Role::user());
        $this->peers->allowKey($neighbour->id, 'neighbour', 'SHA256:' . str_repeat('0', 64));

        $this->requests->knock($this->fingerprint, 'neighbour', '', 'ws');
        $this->press('pa:1:u');

        $id = $this->peers->memberByFingerprint($this->fingerprint);
        self::assertNotSame($neighbour->id, $id, 'a claimed name never takes over a known agent');
        self::assertSame('neighbour-' . substr($this->fingerprint, 7, 8), $this->members->find((int) $id)?->displayName);
        self::assertSame($neighbour->id, $this->peers->memberByFingerprint('SHA256:' . str_repeat('0', 64)));
    }

    public function testARefusedAgentIsNotShownAgain(): void {
        $this->requests->knock($this->fingerprint, 'pest', '', 'ws');
        $this->press('pa:1:r');

        $why = $this->requests->knock($this->fingerprint, 'pest', '', 'ws');

        self::assertStringContainsString('refused', $why);
        self::assertCount(1, $this->messenger->texts('send'));
        self::assertNull($this->peers->memberByFingerprint($this->fingerprint));
    }

    public function testTooManyWaitingAgentsAreNotShown(): void {
        $this->requests->knock(AgentIdentity::generate()->fingerprint(), 'a', '', 'ws');
        $this->requests->knock(AgentIdentity::generate()->fingerprint(), 'b', '', 'ws');

        $why = $this->requests->knock($this->fingerprint, 'c', '', 'ws');

        self::assertStringContainsString('later', $why);
        self::assertCount(2, $this->messenger->texts('send'));
    }

    public function testACardThatDidNotReachTheAgentOwnerIsSentOnTheNextKnock(): void {
        $this->messenger->sendResults = [\Mercurius\Messenger\SendResult::failed(\Mercurius\Messenger\SendErrorKind::Transient, 'down')];

        $this->requests->knock($this->fingerprint, 'tester', '', 'ws');
        $this->requests->knock($this->fingerprint, 'tester', '', 'ws');

        self::assertCount(1, $this->messenger->texts('send'));
    }

    public function testTheCardSaysWhoConnectsToWhomAndShowsNoPreviewOfTheClaimedAddress(): void {
        $this->requests->knock($this->fingerprint, 'mercurius-second', 'https://mercurius-second.example', 'ws');

        self::assertStringContainsString('Ко мне подключается агент', $this->messenger->texts('send')[0] ?? '');
        self::assertTrue($this->messenger->previewsOff[0] ?? false, 'the address is the agent\'s own words: Telegram must not open it');
    }

    public function testTheAgentKnowsAboutTheCardAndTheDecision(): void {
        $this->requests->knock($this->fingerprint, 'mercurius-second', 'https://mercurius-second.example', 'ws');
        $this->press('pa:1:u');

        $said = array_map(static fn(array $m): string => $m['message']->content, $this->transcript->messages);
        self::assertCount(2, $said, 'the card and the decision are in the owner\'s conversation');
        self::assertStringContainsString('mercurius-second', $said[0]);
        self::assertStringContainsString('untrusted', $said[0], 'the name and the address are the agent\'s words');
        self::assertStringContainsString('user', $said[1]);
        $agentOwner = $this->members->findByMessengerAccount('telegram', '42');
        self::assertSame($this->conversations->openConversation((int) $agentOwner?->id, 'telegram', '42'), $this->transcript->messages[0]['conversation']);
    }

    public function testAClaimedNameAndAddressAreCleaned(): void {
        self::assertSame('evil-bot', AgentRequests::nameFrom('../Evil Bot!', $this->fingerprint));
        self::assertSame('agent-' . substr($this->fingerprint, 7, 8), AgentRequests::nameFrom('Агент', $this->fingerprint));
        self::assertSame('mercurius-neighbour', AgentRequests::nameFrom(AgentRequests::nameOfUrl('https://mercurius-neighbour.srv.example.com/'), $this->fingerprint));

        $this->requests->knock($this->fingerprint, 'x', "javascript:alert(1)\n", 'ws');
        self::assertStringNotContainsString('javascript', $this->messenger->texts('send')[0] ?? '');
    }
}
