<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Api;

use Amp\Http\Client\HttpClient;
use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\App\Api\AppBrowserTabs;
use OpenCCK\App\Api\AppChatError;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Infrastructure\Browser\BrowserClient;
use OpenCCK\Test\Support\FakeHttpClient;

/**
 * spec: brief/client-app.md#задания-и-службы-в-приложении
 */
final class AppBrowserTabsTest extends AsyncTestCase {
    public function testTheTabsOfTheProfileOfAProjectAreThoseOfItsOwner(): void {
        $tabs = '{"tabs":[{"id":"t2","name":"login","holder":"job:15","mark":"handoff","idleMinutes":40,"url":"https://hh.ru/login?token=abcdefghijklmnopqrstuvwxyz123456","title":"Вход"}]}';
        $http = new FakeHttpClient([
            'http://browser:3000/tabs' => [200, ['content-type' => 'application/json'], $tabs],
            'http://browser:3000/tabs/act' => [200, ['content-type' => 'application/json'], '{"ok":true}'],
        ]);
        $changed = [];
        $panel = new AppBrowserTabs(
            new BrowserClient(new HttpClient($http, []), 'http://browser:3000', 'token-token-token'),
            static fn(Member $m, string $context): bool => $context === 'member:' . $m->id || $context === 'project:3' || ($context === 'global' && $m->id === 7),
            static fn(Member $m, string $context): bool => $m->id === 7,
            static fn(int $project): int => 7,
            static function (string $context) use (&$changed): void {
                $changed[] = $context;
            },
        );
        $boris = new Member(8, MemberType::Human, Role::user(), 'Борис');
        $list = $panel->list($boris, 'project:3');
        self::assertCount(1, $list['items']);
        self::assertSame([], ($list['items'][0] ?? [])['actions'] ?? null, 'sees, does not manage');
        self::assertStringContainsString('"profile":"p7\/projects\/3\/main"', $http->bodies[0] ?? '');
        self::assertTrue(($list['items'][0] ?? [])['handoff'] ?? null);

        $anya = new Member(7, MemberType::Human, Role::user(), 'Аня');
        self::assertTrue($panel->act($anya, 'project:3', 't2', 'close')['ok']);
        self::assertSame(['project:3'], $changed, 'a closed tab is told to the panels of its context');
        try {
            $panel->act($boris, 'project:3', 't2', 'close');
            self::fail('only who manages the context');
        } catch (AppChatError) {
        }
        try {
            $panel->list($boris, 'member:7');
            self::fail('another member\'s own browser');
        } catch (AppChatError) {
        }
        self::assertSame([], $panel->list($anya, 'global')['items']);
    }
}
