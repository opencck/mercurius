<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Api;

use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Device\RpcError;
use Mercurius\Messenger\IncomingMessage;
use Mercurius\Messenger\Websocket\WebsocketMessenger;
use OpenCCK\App\Api\AppChats;
use OpenCCK\App\Api\AppHistory;
use OpenCCK\App\Api\AppProtocol;
use OpenCCK\App\Api\CapabilityGroups;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Test\Support\InMemoryAppChatRepository;
use OpenCCK\Test\Support\InMemoryAppMessageRepository;
use OpenCCK\Test\Support\InMemoryGroupRepository;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use OpenCCK\Test\Support\InMemoryProjectRepository;
use Psr\Log\NullLogger;

use function Mercurius\I18n\t;

/**
 * spec: brief/client-app.md#группы-возможностей
 */
final class CapabilityGroupsTest extends AsyncTestCase {
    public function testAGroupStandsWhileItsServiceDoes(): void {
        $browser = true;
        $groups = new CapabilityGroups([
            CapabilityGroups::BROWSER => static function () use (&$browser): bool { return $browser; },
            CapabilityGroups::DAEMONS => static fn(): bool => false,
        ]);
        $user = new Member(7, MemberType::Human, Role::user(), 'Аня');

        self::assertContains('browser', $groups->of($user));
        self::assertNotContains('daemons', $groups->of($user), 'no sandbox, no daemons');
        self::assertNotContains('files', $groups->of($user), 'a group whose service nobody named is not there');
        self::assertContains('jobs', $groups->of($user), 'the core is always there');
        $browser = false;
        self::assertNotContains('browser', $groups->of($user), 'counted at the call');
    }

    public function testEveryMethodOfAServiceBelongsToItsGroup(): void {
        foreach (['browser.tabs' => 'browser', 'browser.shot' => 'browser', 'daemons.list' => 'daemons', 'daemon.log' => 'daemons', 'explorer.read' => 'files', 'git.act' => 'files', 'projects.files' => 'files',
            'machines.list' => 'machines', 'machine.watch.next' => 'machines', 'machine.displays' => 'machines'] as $method => $group) {
            self::assertSame($group, CapabilityGroups::ofMethod($method), $method);
        }
        foreach (['app.hello', 'chats.list', 'jobs.list', 'run.steps', 'files.get', 'nonsense', 'browser', 'gitx.act'] as $method) {
            self::assertNull(CapabilityGroups::ofMethod($method), $method);
        }
    }

    public function testACallOfAGroupWithoutItsServiceNamesTheService(): void {
        $up = false;
        $protocol = $this->protocol(new CapabilityGroups([CapabilityGroups::BROWSER => static function () use (&$up): bool { return $up; }]));
        $anya = new Member(7, MemberType::Human, Role::user(), 'Аня');
        try {
            $protocol->call($anya, 1, 'browser.tabs', ['context' => 'member:7']);
            self::fail('answered without the service');
        } catch (RpcError $e) {
            self::assertSame(AppProtocol::NO_SERVICE, $e->getCode());
            self::assertSame(sprintf(t('app.no_service'), t('app.group.browser')), $e->getMessage());
        }
        self::assertNotContains('browser', self::groups($protocol->call($anya, 1, 'app.hello', null)));
        $up = true;
        self::assertContains('browser', self::groups($protocol->call($anya, 1, 'app.hello', null)));
    }

    public function testDevicesHearThatWhatTheAgentHasChanged(): void {
        $protocol = $this->protocol(new CapabilityGroups([]));
        $told = [];
        $protocol->attach(7, static function (string $event, mixed $data) use (&$told): bool {
            $told[] = $event;
            return true;
        });
        $protocol->groupsChanged();
        self::assertSame(['agent.changed'], $told);
    }

    /** @return array<array-key, mixed> */
    private static function groups(mixed $hello): array {
        self::assertIsArray($hello);
        $groups = $hello['groups'] ?? null;
        self::assertIsArray($groups);
        return $groups;
    }

    private function protocol(CapabilityGroups $groups): AppProtocol {
        $rows = new InMemoryAppChatRepository();
        $chats = new AppChats($rows, new InMemoryProjectRepository(), new InMemoryGroupRepository(), new InMemoryMemberRepository(), new NullLogger());
        $protocol = new AppProtocol($chats, new AppHistory(new InMemoryAppMessageRepository(), 'Mercurius', $rows), new WebsocketMessenger(), static fn(IncomingMessage $m): bool => true, new NullLogger());
        $protocol->useGroups($groups);
        return $protocol;
    }
}
