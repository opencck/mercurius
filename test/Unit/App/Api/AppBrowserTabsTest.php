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

    /** spec: brief/internet.md#просмотр-вкладки */
    public function testATabIsWatchedByWhoManagesTheContext(): void {
        $json = ['content-type' => 'application/json'];
        $tab = ['id' => 'a1b2c3', 'name' => 'main', 'profile' => 'shop', 'holder' => 'job:15', 'mark' => '', 'idleMinutes' => 0, 'url' => 'https://ya.ru/', 'title' => 'Я',
            'steps' => [['op' => 'navigate', 'ago' => 5, 'host' => 'ya.ru', 'state' => 'done'], ['op' => 'click', 'ago' => 1, 'host' => 'ya.ru', 'state' => 'running'], ['op' => '<b>', 'ago' => 1], ['op' => 'human', 'ago' => 0, 'host' => 'ya.ru', 'state' => 'done', 'who' => 'Аня', 'acts' => ['press', '<i>']]], 'windows' => 2];
        $http = new FakeHttpClient([
            'http://browser:3000/tabs' => [200, $json, json_encode(['tabs' => [$tab]], JSON_THROW_ON_ERROR)],
            'http://browser:3000/tabs/act' => [200, $json, '{"ok":true}'],
            'http://browser:3000/tabs/shot' => [200, $json, '{"url":"https://ya.ru/","jpeg":"/9j/4AAQ"}'],
        ]);
        $panel = new AppBrowserTabs(
            new BrowserClient(new HttpClient($http, []), 'http://browser:3000', 'token-token-token'),
            static fn(Member $m, string $context): bool => $context === 'project:3',
            static fn(Member $m, string $context): bool => $m->id === 7,
            static fn(int $project): int => 7,
            null,
            static fn(Member $m, string $holder): string => $holder . ' for ' . $m->id,
        );
        $anya = new Member(7, MemberType::Human, Role::user(), 'Аня');
        $boris = new Member(8, MemberType::Human, Role::user(), 'Борис');
        $row = $panel->list($anya, 'project:3')['items'][0] ?? [];
        self::assertSame(['job:15 for 7', 'shop', true], [$row['who'] ?? null, $row['profile'] ?? null, $row['watch'] ?? null]);
        self::assertSame([
            ['op' => 'navigate', 'ago' => 5, 'host' => 'ya.ru', 'state' => 'done'],
            ['op' => 'click', 'ago' => 1, 'host' => 'ya.ru', 'state' => 'running'],
            ['op' => 'human', 'ago' => 0, 'host' => 'ya.ru', 'state' => 'done', 'who' => 'Аня', 'acts' => ['press']],
        ], $row['steps'] ?? null);
        self::assertSame(2, $row['windows'] ?? null);
        self::assertFalse(($panel->list($boris, 'project:3')['items'][0] ?? [])['watch'] ?? null);
        self::assertStringContainsString('"set":true', $http->bodies[0] ?? '', 'every profile of the context');
        self::assertStringNotContainsString('holders', $http->bodies[0] ?? '', 'the service refuses an empty list of holders');

        self::assertSame(['jpeg' => '/9j/4AAQ', 'url' => 'https://ya.ru/'], $panel->shot($anya, 'project:3', 'shop', 'a1b2c3', true));
        self::assertSame(['profile' => 'p7/projects/3/shop', 'id' => 'a1b2c3', 'width' => 480], json_decode($http->bodies[2] ?? '', true));
        $panel->act($anya, 'project:3', 'a1b2c3', 'close');
        self::assertStringContainsString('p7\/projects\/3\/shop', $http->bodies[4] ?? '', 'closed in its own profile');
        foreach ([[$boris, 'shop'], [$anya, '../main'], [$anya, "shop\n"]] as [$viewer, $profile]) {
            try {
                $panel->shot($viewer, 'project:3', $profile, 'a1b2c3', false);
                self::fail('not theirs to watch, or no name of a profile');
            } catch (AppChatError) {
            }
        }
    }

    /** A browser that does not answer is told, not shown as a browser without tabs. */
    public function testAFailureIsNotAnEmptyList(): void {
        $http = new FakeHttpClient(['http://browser:3000/tabs' => [400, ['content-type' => 'application/json'], '{"error":"no"}']]);
        $panel = new AppBrowserTabs(new BrowserClient(new HttpClient($http, []), 'http://browser:3000', 'token-token-token'), static fn(): bool => true, static fn(): bool => true, static fn(): int => 7);
        self::assertNotSame('', $panel->list(new Member(7, MemberType::Human, Role::user(), 'Аня'), 'member:7')['note']);
    }
}
