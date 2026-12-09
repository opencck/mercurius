<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Api;

use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Messenger\IncomingCallback;
use Mercurius\Messenger\IncomingMessage;
use Mercurius\Messenger\Websocket\WebsocketMessenger;
use OpenCCK\App\Api\WsApiGateway;
use OpenCCK\App\Api\WsApiKeys;
use OpenCCK\App\Api\WsApiLists;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Test\Support\InMemoryApiKeyRepository;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use OpenCCK\Test\Support\InMemoryProjectRepository;
use OpenCCK\Test\Support\RecordingConnection;

/**
 * spec: brief/operations.md#второй-мессенджер-websocket-api — a client asks for the projects and chats of its member
 *       and sees only what the member may
 */
final class WsApiListsTest extends AsyncTestCase {
    private InMemoryMemberRepository $members;
    private InMemoryProjectRepository $projects;
    private WsApiGateway $gateway;
    private Member $agentOwner;
    private Member $roman;

    protected function setUp(): void {
        parent::setUp();
        $this->members = new InMemoryMemberRepository();
        $this->agentOwner = $this->members->ensureAgentOwner('telegram', '42', 'Owner');
        $roman = $this->members->createVisitor('telegram', '77', 'Roman');
        $this->roman = $this->members->decideVisitor($roman->id, Role::user(), MemberStatus::Active) ?? $roman;
        $this->projects = new InMemoryProjectRepository();
        $keys = new WsApiKeys(new InMemoryApiKeyRepository(), $this->members);
        $this->gateway = new WsApiGateway(new WebsocketMessenger(), $keys, static fn(IncomingMessage $m) => null, static fn(IncomingCallback $c) => null, (new WsApiLists($this->projects))(...));
    }

    /** @return array<string, mixed> the answer to one frame */
    private function ask(Member $sender, string $type): array {
        $connection = new RecordingConnection();
        $session = $this->gateway->open($sender, $connection);
        $this->gateway->frame($session, json_encode(['type' => $type], JSON_THROW_ON_ERROR));
        $answer = end($connection->frames);
        self::assertIsArray($answer);
        /** @var array<string, mixed> $answer */
        return $answer;
    }

    public function testAMemberSeesOnlyTheirOwnAndSharedProjects(): void {
        $mine = $this->projects->create('Roman work', 'goal', $this->roman->id);
        $shared = $this->projects->create('Shared', 'goal', $this->agentOwner->id);
        $this->projects->share($shared->id, $this->roman->id, 'read', $this->agentOwner->id);
        $this->projects->create('Secret', 'goal', $this->agentOwner->id);

        $answer = $this->ask($this->roman, 'projects');

        self::assertSame('projects', $answer['type']);
        self::assertIsArray($answer['items']);
        $names = array_column($answer['items'], 'name');
        sort($names);
        self::assertSame(['Roman work', 'Shared'], $names);
        $access = array_column($answer['items'], 'access', 'name');
        self::assertSame(['Roman work' => 'own', 'Shared' => 'read'], array_intersect_key($access, ['Roman work' => 1, 'Shared' => 1]));
    }

    public function testTheAgentOwnerSeesEveryProject(): void {
        $this->projects->create('Roman work', 'goal', $this->roman->id);
        $this->projects->create('Mine', 'goal', $this->agentOwner->id);
        $answer = $this->ask($this->agentOwner, 'projects');
        self::assertIsArray($answer['items']);
        self::assertCount(2, $answer['items']);
    }

    public function testChatsStartWithThePrivateChat(): void {
        $answer = $this->ask($this->roman, 'chats');
        self::assertSame('chats', $answer['type']);
        self::assertIsArray($answer['items']);
        self::assertIsArray($answer['items'][0]);
        self::assertSame(['ws:p' . $this->roman->id, 'private'], [$answer['items'][0]['id'], $answer['items'][0]['kind']]);
    }

    public function testAProjectChatIsListedOnlyForWhoSeesTheProject(): void {
        $secret = $this->projects->create('Secret', 'goal', $this->agentOwner->id);
        $this->projects->activate('telegram', '-100500', $secret->id);

        $roman = $this->ask($this->roman, 'chats');
        $agentOwner = $this->ask($this->agentOwner, 'chats');

        self::assertIsArray($roman['items']);
        self::assertIsArray($agentOwner['items']);
        self::assertCount(1, $roman['items'], 'only the private chat');
        self::assertContains('Secret', array_column($agentOwner['items'], 'title'));
    }
}
