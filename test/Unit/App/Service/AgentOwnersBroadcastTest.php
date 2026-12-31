<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Service;

use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Messenger\Button;
use Mercurius\Messenger\CallbackHandler;
use Mercurius\Messenger\IncomingCallback;
use Mercurius\Messenger\OutgoingMessage;
use OpenCCK\App\Agent\CallbackRouter;
use OpenCCK\App\Service\AgentOwnerDirectory;
use OpenCCK\App\Service\AgentOwnersBroadcast;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Test\Support\FakeMessenger;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use OpenCCK\Test\Support\InMemoryAgentOwnerCardRepository;

use function Mercurius\I18n\t;

/**
 * A card or a notice for the owner goes to every owner; once one of them decided, every copy shows who and what.
 *
 * spec: brief/members.md#свои-роли — cards and notices go to every owner, any of them presses
 */
final class AgentOwnersBroadcastTest extends AsyncTestCase {
    private InMemoryMemberRepository $members;
    private FakeMessenger $inner;
    private AgentOwnersBroadcast $messenger;

    protected function setUp(): void {
        parent::setUp();
        $this->members = new InMemoryMemberRepository();
        $this->members->ensureAgentOwner('telegram', '100', 'Анна');
        $this->inner = new FakeMessenger();
        $this->messenger = new AgentOwnersBroadcast($this->inner, new AgentOwnerDirectory($this->members, 'telegram', '100'), new InMemoryAgentOwnerCardRepository());
    }

    private function secondAgentOwner(): void {
        $next = $this->members->createVisitor('telegram', '200', 'Борис');
        $this->members->decideVisitor($next->id, Role::user(), MemberStatus::Active);
        $this->members->addAgentOwner($next->id);
    }

    /** @return list<array{string, string}> sends: chat, text */
    private function sends(): array {
        return array_values(array_map(static fn(array $e): array => [$e[1], $e[2]], array_filter($this->inner->log, static fn(array $e): bool => $e[0] === 'send')));
    }

    public function testSendGoesToEveryAgentOwner(): void {
        $this->secondAgentOwner();

        $sent = $this->messenger->send(new OutgoingMessage(AgentOwnersBroadcast::AGENT_OWNERS, 'Разрешить?', buttons: [[new Button('Да', 'ap:1:a')]]));

        self::assertTrue($sent->success);
        self::assertSame([['100', 'Разрешить?'], ['200', 'Разрешить?']], $this->sends());
        self::assertNotNull($sent->messageId);
        self::assertCount(2, $this->inner->buttons, 'both copies carry the buttons');
    }

    public function testEditOfOneCopyEditsAll(): void {
        $this->secondAgentOwner();
        $card = $this->messenger->send(new OutgoingMessage(AgentOwnersBroadcast::AGENT_OWNERS, 'Разрешить?'));
        $copies = array_values(array_map(static fn(array $e): string => $e[0], array_filter($this->inner->log, static fn(array $e): bool => $e[0] === 'send')));
        self::assertCount(2, $copies);

        $this->messenger->pressedBy('Борис', fn() => $this->messenger->edit('200', '101', 'Разрешено'));

        $edits = array_values(array_filter($this->inner->log, static fn(array $e): bool => $e[0] === 'edit'));
        self::assertSame(['100', '101'], array_map(static fn(array $e): string => $e[1], $edits), 'every copy');
        foreach ($edits as $edit) {
            self::assertSame('Разрешено' . "\n\n" . sprintf(t('agent_owners.decided_by'), 'Борис'), $edit[2]);
        }
        self::assertNotNull($card->messageId);
        $this->messenger->edit(AgentOwnersBroadcast::AGENT_OWNERS, $card->messageId, 'Истекло');
        self::assertCount(4, array_filter($this->inner->log, static fn(array $e): bool => $e[0] === 'edit'), 'the card is edited by its own id too');
    }

    public function testAgentOwnerWithoutChatIsSkipped(): void {
        $next = $this->members->createAgent('peer', Role::user());
        self::assertTrue($this->members->addAgentOwner($next->id), 'an agent owns too, it has no private chat of a messenger');

        $sent = $this->messenger->send(new OutgoingMessage(AgentOwnersBroadcast::AGENT_OWNERS, 'Уведомление'));

        self::assertTrue($sent->success);
        self::assertSame([['100', 'Уведомление']], $this->sends());
    }

    public function testNoReachableAgentOwnerFails(): void {
        $messenger = new AgentOwnersBroadcast($this->inner, new AgentOwnerDirectory(new InMemoryMemberRepository(), 'telegram', ''), new InMemoryAgentOwnerCardRepository());

        self::assertFalse($messenger->send(new OutgoingMessage(AgentOwnersBroadcast::AGENT_OWNERS, 'Уведомление'))->success);
        self::assertSame([], $this->sends());
    }

    public function testOtherChatsPassThrough(): void {
        $this->messenger->send(new OutgoingMessage('555', 'Привет'));
        $this->messenger->edit('555', '100', 'Пока');

        self::assertSame([['send', '555', 'Привет'], ['edit', '100', 'Пока']], $this->inner->log);
    }

    public function testAPressThroughTheRouterNamesTheAgentOwner(): void {
        $this->secondAgentOwner();
        $this->messenger->send(new OutgoingMessage(AgentOwnersBroadcast::AGENT_OWNERS, 'Разрешить?'));
        $messenger = $this->messenger;
        $handler = new class($messenger) implements CallbackHandler {
            public function __construct(private readonly AgentOwnersBroadcast $messenger) {}

            public function handleCallback(IncomingCallback $callback): void {
                $this->messenger->edit($callback->chatId, $callback->messageId ?? '', 'Разрешено');
            }
        };
        $router = new CallbackRouter($this->messenger, new AgentOwnerDirectory($this->members, 'telegram', '100'), ['ap' => $handler]);

        $router->handleCallback(new IncomingCallback('telegram', 'cb', '200', '200', 'Борис', '101', 'ap:1:a', 'u'));

        $edits = array_values(array_filter($this->inner->log, static fn(array $e): bool => $e[0] === 'edit'));
        self::assertCount(2, $edits);
        self::assertStringEndsWith(sprintf(t('agent_owners.decided_by'), 'Борис'), $edits[0][2]);
    }


    public function testAnAgentOwnersPressOnAnOpenCardNamesThemToo(): void {
        $this->secondAgentOwner();
        $this->messenger->send(new OutgoingMessage(AgentOwnersBroadcast::AGENT_OWNERS, 'Новый собеседник'));
        $messenger = $this->messenger;
        $handler = new class($messenger) implements CallbackHandler {
            public function __construct(private readonly AgentOwnersBroadcast $messenger) {}

            public function handleCallback(IncomingCallback $callback): void {
                $this->messenger->edit($callback->chatId, $callback->messageId ?? '', 'Роль: пользователь');
            }
        };
        $router = new CallbackRouter($this->messenger, new AgentOwnerDirectory($this->members, 'telegram', '100'), ['pv' => $handler], openPrefixes: ['pv']);

        $router->handleCallback(new IncomingCallback('telegram', 'cb', '200', '200', 'Борис', '101', 'pv:3:u', 'u'));

        $edits = array_values(array_filter($this->inner->log, static fn(array $e): bool => $e[0] === 'edit'));
        self::assertStringEndsWith(sprintf(t('agent_owners.decided_by'), 'Борис'), $edits[0][2] ?? '');
    }

    /** spec: brief/channels.md#возможности-мессенджера — a chat of the WebSocket API gets the limits of its own channel */
    public function testCapabilitiesOfAWebsocketChatPassThrough(): void {
        $routing = new \Mercurius\Messenger\RoutingMessenger($this->inner, ['ws:' => new \Mercurius\Messenger\Websocket\WebsocketMessenger()]);
        $messenger = new AgentOwnersBroadcast($routing, new AgentOwnerDirectory($this->members, 'telegram', '100'), new InMemoryAgentOwnerCardRepository());

        self::assertInstanceOf(\Mercurius\Messenger\ChatCapabilities::class, $messenger);
        self::assertSame(\Mercurius\Messenger\Websocket\WebsocketMessenger::TEXT_MAX, $messenger->capabilitiesOf('ws:p1')->maxMessageLength);
        self::assertSame(\Mercurius\Messenger\ChatType::Private, $messenger->kindOf('ws:p1'));
    }

    public function testFilesFromTheDiskGoThroughTheInnerChannel(): void {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'owners-' . bin2hex(random_bytes(4));
        file_put_contents($path, 'отчёт');
        try {
            self::assertInstanceOf(\Mercurius\Messenger\FileUploads::class, $this->messenger);
            $sent = $this->messenger->sendMediaFrom('100', \Mercurius\Messenger\MediaKind::Document, 'a.txt', $path);
        } finally {
            unlink($path);
        }

        self::assertTrue($sent->success);
        self::assertSame(['a.txt'], $this->inner->streamed);
        self::assertSame($this->inner->uploadLimit, $this->messenger->uploadLimit());
    }

    public function testKindOfAgentOwnersIsPrivate(): void {
        self::assertSame(\Mercurius\Messenger\ChatType::Private, $this->messenger->kindOf(AgentOwnersBroadcast::AGENT_OWNERS));
    }

    /** A button the channel refused is a line in the log: the card is lost, and nobody would know why. */
    public function testARefusedButtonIsLogged(): void {
        $logger = new class extends \Psr\Log\AbstractLogger {
            /** @var list<array{mixed, string}> */
            public array $records = [];
            public function log($level, \Stringable|string $message, array $context = []): void {
                $this->records[] = [$level, (string) $message];
            }
        };
        $messenger = new AgentOwnersBroadcast($this->inner, new AgentOwnerDirectory($this->members, 'telegram', '100'), new InMemoryAgentOwnerCardRepository(), $logger);
        $this->inner->sendResults[] = \Mercurius\Messenger\SendResult::failed(\Mercurius\Messenger\SendErrorKind::BadFormat, 'button data over 64 bytes');

        $messenger->send(new OutgoingMessage('100', 'Карточка', buttons: [[new Button('Да', 'ap:1:a')]]));

        self::assertCount(1, $logger->records);
        self::assertSame(\Psr\Log\LogLevel::WARNING, $logger->records[0][0]);
    }

    /** An optional ability the routing channel has and this wrapper forgot is lost for every chat, silently. */
    public function testItCarriesEveryAbilityOfTheRoutingChannel(): void {
        self::assertSame([], array_values(array_diff(
            (new \ReflectionClass(\Mercurius\Messenger\RoutingMessenger::class))->getInterfaceNames(),
            (new \ReflectionClass(AgentOwnersBroadcast::class))->getInterfaceNames(),
        )));
    }
}
