<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Api;

use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Messenger\IncomingCallback;
use Mercurius\Messenger\IncomingMessage;
use Mercurius\Messenger\OutgoingMessage;
use Mercurius\Messenger\Websocket\WebsocketMessenger;
use OpenCCK\App\Api\WsApiGateway;
use OpenCCK\App\Api\WsApiKeys;
use OpenCCK\App\Service\ApiKeyCommands;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Test\Support\InMemoryApiKeyRepository;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use OpenCCK\Test\Support\RecordingConnection;

/**
 * The second channel: a member connects to the WebSocket API with a key the owner issued and talks to the agent
 * in a chat of their own, with the rights they have in Telegram.
 *
 * spec: brief/operations.md#второй-мессенджер-websocket-api
 */
final class WsApiGatewayTest extends AsyncTestCase {
    private InMemoryMemberRepository $members;
    private WsApiKeys $keys;
    private Member $agentOwner;
    /** @var list<IncomingMessage> */
    private array $messages = [];
    /** @var list<IncomingCallback> */
    private array $presses = [];

    protected function setUp(): void {
        parent::setUp();
        $this->members = new InMemoryMemberRepository();
        $this->agentOwner = $this->members->ensureAgentOwner('telegram', '42', 'Owner');
        $this->keys = new WsApiKeys(new InMemoryApiKeyRepository(), $this->members);
    }

    private function gateway(WebsocketMessenger $messenger): WsApiGateway {
        return new WsApiGateway($messenger, $this->keys, fn(IncomingMessage $m) => $this->messages[] = $m, fn(IncomingCallback $c) => $this->presses[] = $c);
    }

    public function testAKeyIsShownOnceAndOnlyItsHashIsKept(): void {
        $key = $this->keys->issue($this->agentOwner, 'laptop');

        self::assertMatchesRegularExpression('~^mk_[0-9a-f]{48}$~', $key);
        self::assertSame($this->agentOwner->id, $this->keys->authenticate('Bearer ' . $key)?->id);
        self::assertNull($this->keys->authenticate('Bearer mk_' . str_repeat('0', 48)));
        self::assertNull($this->keys->authenticate($key), 'the scheme is required');
        self::assertStringNotContainsString($key, $this->keys->text());
        self::assertStringContainsString('laptop', $this->keys->text());
    }

    public function testARevokedKeyAndARejectedMemberDoNotConnect(): void {
        $user = $this->members->createVisitor('telegram', '77', 'Вася');
        $this->members->decideVisitor($user->id, Role::user(), MemberStatus::Active);
        $key = $this->keys->issue($user, '');
        self::assertNotNull($this->keys->authenticate('Bearer ' . $key));

        $this->members->setRole($user->id, Role::user(), MemberStatus::Rejected);
        self::assertNull($this->keys->authenticate('Bearer ' . $key), 'a rejected member');

        $this->members->setRole($user->id, Role::user(), MemberStatus::Active);
        self::assertTrue($this->keys->revoke(1));
        self::assertNull($this->keys->authenticate('Bearer ' . $key), 'a revoked key');
    }

    public function testARevokedKeyClosesItsOpenConnectionsAndTheNextFrameIsNotTaken(): void {
        $gateway = $this->gateway(new WebsocketMessenger());
        $user = $this->members->createVisitor('telegram', '77', 'Вася');
        $this->members->decideVisitor($user->id, Role::user(), MemberStatus::Active);
        $first = $this->keys->session('Bearer ' . $this->keys->issue($user, 'laptop'));
        $second = $this->keys->session('Bearer ' . $this->keys->issue($user, 'phone'));
        self::assertNotNull($first);
        self::assertNotNull($second);
        $closed = new \ArrayObject();
        $laptop = $gateway->open($first[0], new RecordingConnection(), $first[1], static function () use ($closed): void {
            $closed->append('laptop');
        });
        $phone = $gateway->open($second[0], new RecordingConnection(), $second[1], static function () use ($closed): void {
            $closed->append('phone');
        });

        $gateway->frame($laptop, '{"type":"message","text":"раз"}');
        self::assertCount(1, $this->messages);

        // spec: brief/operations.md#второй-мессенджер-websocket-api — a revoked key stops working on a connection already open
        self::assertTrue($this->keys->revoke($first[1]));
        self::assertSame(['laptop'], $closed->getArrayCopy(), 'the connections of that key close, the others stay');
        $gateway->frame($laptop, '{"type":"message","text":"два"}');
        self::assertCount(1, $this->messages, 'a frame after the revoke is not taken');

        $gateway->frame($phone, '{"type":"message","text":"три"}');
        self::assertCount(2, $this->messages);
        $this->members->setRole($user->id, Role::user(), MemberStatus::Rejected);
        $gateway->frame($phone, '{"type":"message","text":"четыре"}');
        self::assertCount(2, $this->messages, 'a member who is no longer active is not heard');
        self::assertSame(['laptop', 'phone'], $closed->getArrayCopy());
    }

    public function testFramesOfAClientReachTheAgentAsItsMember(): void {
        $messenger = new WebsocketMessenger();
        $gateway = $this->gateway($messenger);
        $client = new RecordingConnection();

        $session = $gateway->open($this->agentOwner, $client);
        self::assertSame('ws:p' . $this->agentOwner->id, $session->chatId);
        self::assertSame($this->agentOwner->id, $this->members->findByMessengerAccount('ws', 'p' . $this->agentOwner->id)?->id, 'the member has an identity in the channel');

        $gateway->frame($session, '{"type":"message","text":"привет"}');
        self::assertCount(1, $this->messages);
        self::assertSame('ws', $this->messages[0]->messenger);
        self::assertSame('p' . $this->agentOwner->id, $this->messages[0]->userId);

        $gateway->frame($session, '{"type":"callback","data":"ap:1:y"}');
        self::assertCount(1, $this->presses);

        $gateway->frame($session, 'garbage');
        self::assertContains('error', array_column($client->frames, 'type'), 'a bad frame is answered, not dropped silently');

        $messenger->send(new OutgoingMessage($session->chatId, 'ответ'));
        self::assertContains('ответ', array_column($client->frames, 'text'));

        self::assertTrue($gateway->online($this->agentOwner->id), 'an open client: the owner is reachable here');
        $gateway->close($session);
        self::assertFalse($gateway->online($this->agentOwner->id));
        $messenger->send(new OutgoingMessage($session->chatId, 'потом'));
        self::assertNotContains('потом', array_column($client->frames, 'text'));
    }

    /** spec: brief/client-app.md#файлы-клиентского-приложения — the id of an upload is guessable, its owner is not */
    public function testAnUploadOfAnotherMemberIsRefusedOverTheApiAndStaysItsOwners(): void {
        $other = $this->members->createVisitor('telegram', '78', 'Вера');
        $other = $this->members->decideVisitor($other->id, Role::user(), MemberStatus::Active) ?? $other;
        $messenger = new WebsocketMessenger();
        $upload = $messenger->keepUpload('p' . $other->id, 'a.txt', null, 'secret');
        $gateway = $this->gateway($messenger);
        $client = new RecordingConnection();
        $session = $gateway->open($this->agentOwner, $client);

        $gateway->frame($session, (string) json_encode(['type' => 'message', 'files' => [['file_id' => $upload]]]));

        self::assertSame([], $this->messages);
        self::assertContains('error', array_column($client->frames, 'type'));
        $own = $gateway->open($other, new RecordingConnection());
        $gateway->frame($own, (string) json_encode(['type' => 'message', 'files' => [['file_id' => $upload]]]));
        self::assertCount(1, $this->messages, 'its owner still sends it');
        self::assertSame('secret', $messenger->download($upload, 100));
    }

    public function testAFrameOfAnotherChatIsRefusedAndNeverReachesTheAgent(): void {
        $gateway = $this->gateway(new WebsocketMessenger());
        $client = new RecordingConnection();
        $session = $gateway->open($this->agentOwner, $client);

        $gateway->frame($session, '{"type":"message","chat":"ws:p999","text":"hi"}');
        $gateway->frame($session, '{"type":"callback","chat":"ws:c1","data":"ap:1:y"}');
        $gateway->frame($session, '{"type":"chat.send","chat":"ws:c1","text":"hi"}');

        self::assertSame([], $this->messages);
        self::assertSame([], $this->presses);
        self::assertSame(
            array_fill(0, 3, ['type' => 'error', 'message' => 'chat: not allowed']),
            $client->frames,
        );

        $gateway->frame($session, '{"type":"message","chat":"' . $session->chatId . '","text":"mine"}');
        self::assertCount(1, $this->messages, 'the own chat may be named');
    }

    public function testAChatKeyWrittenWithEscapesIsCheckedToo(): void {
        $gateway = $this->gateway(new WebsocketMessenger());
        $client = new RecordingConnection();
        $session = $gateway->open($this->agentOwner, $client);

        // the key is spelled with a Unicode escape for its first letter: json_decode reads it as `chat`, a check of
        // the raw text would let it through
        $escaped = chr(92) . 'u0063hat';
        $gateway->frame($session, '{"type":"message","' . $escaped . '":"ws:p999","text":"hi"}');
        $gateway->frame($session, '{"type":"message","chat":null,"text":"hi"}');
        $gateway->frame($session, '{"type":"message","chat":["ws:p999"],"text":"hi"}');

        self::assertSame([], $this->messages);
        self::assertSame(
            array_fill(0, 3, ['type' => 'error', 'message' => 'chat: not allowed']),
            $client->frames,
        );
    }

    public function testARepeatedClientIdIsAnsweredWithTheReceiptAndNotPassedOn(): void {
        $gateway = $this->gateway(new WebsocketMessenger());
        $client = new RecordingConnection();
        $session = $gateway->open($this->agentOwner, $client);

        $gateway->frame($session, '{"type":"message","client_id":"a1","text":"hi"}');
        $gateway->frame($session, '{"type":"message","client_id":"a1","text":"hi"}');

        self::assertCount(1, $this->messages);
        self::assertCount(2, $client->frames, 'two receipts');
        self::assertSame('ack', $client->frames[1]['type']);
        self::assertSame($client->frames[0]['id'], $client->frames[1]['id']);
    }

    public function testTheAgentOwnerIssuesListsAndRevokesKeysByCommand(): void {
        $commands = new ApiKeyCommands($this->keys, $this->members);

        $answer = $commands->handle('new 1 телефон');
        self::assertMatchesRegularExpression('~mk_[0-9a-f]{48}~', $answer);
        self::assertStringContainsString('телефон', $commands->handle('list'));
        self::assertStringContainsString('#1', $commands->handle('list'));
        $commands->handle('revoke 1');
        self::assertStringNotContainsString('телефон', $commands->handle('list'));
        self::assertStringContainsString('/apikey', $commands->handle('new 999'), 'an unknown member: the usage');
    }
}
