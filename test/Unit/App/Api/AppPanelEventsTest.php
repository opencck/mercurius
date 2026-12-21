<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Api;

use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Messenger\IncomingMessage;
use Mercurius\Messenger\Websocket\WebsocketMessenger;
use OpenCCK\App\Api\AppChats;
use OpenCCK\App\Api\AppHistory;
use OpenCCK\App\Api\AppProtocol;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Test\Support\InMemoryAppChatRepository;
use OpenCCK\Test\Support\InMemoryAppMessageRepository;
use OpenCCK\Test\Support\InMemoryGroupRepository;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use OpenCCK\Test\Support\InMemoryProjectRepository;
use Psr\Log\NullLogger;

use function Amp\delay;

/**
 * spec: brief/client-app.md#события-панелей
 */
final class AppPanelEventsTest extends AsyncTestCase {
    public function testAChangeOfAContextIsToldOnceASecondToWhoSeesIt(): void {
        $chatRows = new InMemoryAppChatRepository();
        $members = new InMemoryMemberRepository();
        $chats = new AppChats($chatRows, new InMemoryProjectRepository(), new InMemoryGroupRepository(), $members, new NullLogger());
        $protocol = new AppProtocol($chats, new AppHistory(new InMemoryAppMessageRepository(), 'Mercurius', $chatRows), new WebsocketMessenger(), static fn(IncomingMessage $m): bool => true, new NullLogger());
        $anya = new Member(7, MemberType::Human, Role::user(), 'Аня');
        $boris = new Member(8, MemberType::Human, Role::user(), 'Борис');
        $protocol->usePanels(
            static fn(Member $m, string $context): bool => $context === 'member:' . $m->id,
            static fn(int $id): ?Member => [7 => $anya, 8 => $boris][$id] ?? null,
        );
        /** @var list<array{int, string, mixed}> $told */
        $told = [];
        foreach ([7, 8] as $id) {
            $protocol->attach($id, static function (string $event, mixed $data) use (&$told, $id): bool {
                $told[] = [$id, $event, $data];
                return true;
            });
        }

        $protocol->contextChanged('daemons', 'member:7');
        $protocol->contextChanged('daemons', 'member:7');
        $protocol->contextChanged('browser', 'member:7');
        $protocol->contextChanged('nonsense', 'member:7');
        $protocol->contextChanged('mcp', '../etc');
        delay(1.1);

        self::assertSame([
            [7, 'daemons.changed', ['context' => 'member:7']],
            [7, 'browser.tabs.changed', ['context' => 'member:7']],
        ], $told, 'once a second, only to who sees the context, only known kinds');
    }
}
