<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Peer;

use Mercurius\Messenger\Button;
use Mercurius\Messenger\OutgoingMessage;
use Mercurius\Messenger\Websocket\WebsocketMessenger;
use OpenCCK\App\Peer\PeerControlRefused;
use OpenCCK\App\Peer\PeerWatch;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use PHPUnit\Framework\TestCase;

/** spec: brief/network.md#управление-по-a2a — cards at once, the rest by subscription, nothing after the access is lost */
final class PeerWatchTest extends TestCase {
    private InMemoryMemberRepository $members;
    private WebsocketMessenger $messenger;
    private Member $agent;
    private bool $online = true;
    /** @var list<string> */
    private array $visible = ['project:3'];
    /** @var list<array<string, mixed>> */
    private array $told = [];
    /** @var array<int, \Closure(string, mixed): bool> */
    private array $listeners = [];

    protected function setUp(): void {
        $this->members = new InMemoryMemberRepository();
        $this->agent = $this->members->createAgent('beta', \OpenCCK\Domain\Entity\Role::user());
        $this->messenger = new WebsocketMessenger();
        $this->messenger->useAudience(fn(string $chat): array => str_starts_with($chat, 'ws:p') ? [$chat] : ['ws:p' . $this->agent->id]);
    }

    private function watch(): PeerWatch {
        return new PeerWatch(
            function (int $member, string $method, array $params): bool {
                self::assertSame([$this->agent->id, 'ControlEvent'], [$member, $method]);
                if ($this->online) {
                    $this->told[] = $params;
                }
                return $this->online;
            },
            fn(Member $m, string $context): bool => in_array($context, $this->visible, true),
            static fn(string $chat): string => $chat === 'ws:c9' ? 'project:3' : 'project:4',
            fn(int $member, \Mercurius\Messenger\Websocket\Connection $c): int => $this->messenger->attach('ws:p' . $member, $c),
            function (int $member, \Closure $notify): int {
                $this->listeners[1] = $notify;
                return 1;
            },
            function (int $member, int $chat, int $protocol): void {
                $this->messenger->detach('ws:p' . $member, $chat);
                unset($this->listeners[$protocol]);
            },
            fn(Member $m) => $this->members->bindMessengerAccount($m->id, 'ws', 'p' . $m->id),
        );
    }

    public function testACardReachesThePeerWithoutASubscription(): void {
        $watch = $this->watch();
        // a card that came before the peer said anything waits for it
        $this->messenger->send(new OutgoingMessage('ws:p' . $this->agent->id, 'пиши anna@example.com', buttons: [[new Button('Да', 'ap:7:a')]]));
        $watch->met($this->agent);

        self::assertSame($this->agent->id, $this->members->findByMessengerAccount('ws', 'p' . $this->agent->id)?->id);
        self::assertCount(1, $this->told);
        $json = json_encode($this->told, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        self::assertStringContainsString('"event":"chat.event"', $json);
        self::assertStringContainsString('ap:7:a', $json);
        self::assertStringNotContainsString('anna@', $json);
    }

    public function testChatsAndPanelsComeOnlyForSubscribedContexts(): void {
        $watch = $this->watch();
        $watch->met($this->agent);
        $this->messenger->send(new OutgoingMessage('ws:c9', 'раз'));
        ($this->listeners[1])('daemons.changed', ['context' => 'project:3']);
        self::assertSame([], $this->told);

        self::assertSame(['project:3'], $watch->subscribe($this->agent, ['project:3']));
        $this->messenger->send(new OutgoingMessage('ws:c9', 'два'));
        $this->messenger->send(new OutgoingMessage('ws:c8', 'чужой проект'));
        ($this->listeners[1])('daemons.changed', ['context' => 'project:3']);
        ($this->listeners[1])('daemons.changed', ['context' => 'project:4']);
        ($this->listeners[1])('jobs.changed', ['job' => 1, 'project' => 4]);
        ($this->listeners[1])('layout.changed', ['project' => 3]);
        self::assertSame(['chat.event', 'daemons.changed'], array_column($this->told, 'event'));

        self::assertSame([], $watch->subscribe($this->agent, []));
        ($this->listeners[1])('daemons.changed', ['context' => 'project:3']);
        self::assertCount(2, $this->told);
    }

    public function testAForeignContextIsNotFound(): void {
        $this->expectException(PeerControlRefused::class);
        $this->watch()->subscribe($this->agent, ['project:3', 'project:4']);
    }

    public function testAPeerThatIsGoneIsForgottenAndItsCardWaits(): void {
        $watch = $this->watch();
        $watch->met($this->agent);
        $this->online = false;
        $this->messenger->send(new OutgoingMessage('ws:p' . $this->agent->id, 'карточка'));
        self::assertSame([], $this->listeners);

        $this->online = true;
        $watch->met($this->agent);
        self::assertCount(1, $this->told, 'the card waited for the peer to come back');
        $watch->forget($this->agent->id);
        self::assertSame([], $this->listeners);
    }
}
