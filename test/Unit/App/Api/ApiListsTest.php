<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Api;

use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Messenger\IncomingCallback;
use Mercurius\Messenger\IncomingMessage;
use Mercurius\Messenger\Websocket\WebsocketChannel;
use OpenCCK\App\Api\ApiGateway;
use OpenCCK\App\Api\ApiKeys;
use OpenCCK\App\Api\ApiLists;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Test\Support\InMemoryApiKeyRepository;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use OpenCCK\Test\Support\InMemoryProjectRepository;
use OpenCCK\Test\Support\RecordingConnection;

/**
 * spec: brief/operations.md#второй-канал-websocket-api — a client asks for the projects and chats of its participant
 *       and sees only what the participant may
 */
final class ApiListsTest extends AsyncTestCase {
    private InMemoryMemberRepository $principals;
    private InMemoryProjectRepository $projects;
    private ApiGateway $gateway;
    private Member $owner;
    private Member $roman;

    protected function setUp(): void {
        parent::setUp();
        $this->principals = new InMemoryMemberRepository();
        $this->owner = $this->principals->ensureOwner('telegram', '42', 'Owner');
        $roman = $this->principals->createVisitor('telegram', '77', 'Roman');
        $this->roman = $this->principals->decideVisitor($roman->id, Role::user(), MemberStatus::Active) ?? $roman;
        $this->projects = new InMemoryProjectRepository();
        $keys = new ApiKeys(new InMemoryApiKeyRepository(), $this->principals);
        $this->gateway = new ApiGateway(new WebsocketChannel(), $keys, static fn(IncomingMessage $m) => null, static fn(IncomingCallback $c) => null, (new ApiLists($this->projects))(...));
    }

    /** @return array<string, mixed> the answer to one frame */
    private function ask(Member $who, string $type): array {
        $connection = new RecordingConnection();
        $session = $this->gateway->open($who, $connection);
        $this->gateway->frame($session, json_encode(['type' => $type], JSON_THROW_ON_ERROR));
        $answer = end($connection->frames);
        self::assertIsArray($answer);
        /** @var array<string, mixed> $answer */
        return $answer;
    }

    public function testAParticipantSeesOnlyTheirOwnAndSharedProjects(): void {
        $mine = $this->projects->create('Roman work', 'goal', $this->roman->id);
        $shared = $this->projects->create('Shared', 'goal', $this->owner->id);
        $this->projects->share($shared->id, $this->roman->id, 'read', $this->owner->id);
        $this->projects->create('Secret', 'goal', $this->owner->id);

        $answer = $this->ask($this->roman, 'projects');

        self::assertSame('projects', $answer['type']);
        self::assertIsArray($answer['items']);
        $names = array_column($answer['items'], 'name');
        sort($names);
        self::assertSame(['Roman work', 'Shared'], $names);
        $access = array_column($answer['items'], 'access', 'name');
        self::assertSame(['Roman work' => 'own', 'Shared' => 'read'], array_intersect_key($access, ['Roman work' => 1, 'Shared' => 1]));
    }

    public function testTheOwnerSeesEveryProject(): void {
        $this->projects->create('Roman work', 'goal', $this->roman->id);
        $this->projects->create('Mine', 'goal', $this->owner->id);
        $answer = $this->ask($this->owner, 'projects');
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
        $secret = $this->projects->create('Secret', 'goal', $this->owner->id);
        $this->projects->activate('telegram', '-100500', $secret->id);

        $roman = $this->ask($this->roman, 'chats');
        $owner = $this->ask($this->owner, 'chats');

        self::assertIsArray($roman['items']);
        self::assertIsArray($owner['items']);
        self::assertCount(1, $roman['items'], 'only the private chat');
        self::assertContains('Secret', array_column($owner['items'], 'title'));
    }
}
