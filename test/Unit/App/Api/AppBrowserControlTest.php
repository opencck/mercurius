<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Api;

use Amp\ByteStream\ReadableBuffer;
use Amp\Http\Client\HttpClient;
use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\App\Api\AppBrowserControl;
use OpenCCK\App\Api\AppBrowserTabs;
use OpenCCK\App\Api\AppChatError;
use OpenCCK\App\Api\TabAddress;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Infrastructure\Browser\BrowserClient;
use OpenCCK\Test\Support\FakeHttpClient;
use Psr\Log\NullLogger;

use function Amp\ByteStream\buffer;
use function Mercurius\I18n\t;

/**
 * spec: brief/internet.md#управление-вкладкой
 */
final class AppBrowserControlTest extends AsyncTestCase {
    private const JSON = ['content-type' => 'application/json'];
    private const FILE = 'http://browser:3000/tabs/file?profile=p7%2Fprojects%2F3%2Fshop&id=a1b2c3&who=%D0%90%D0%BD%D1%8F&ask=q1&name=cv.txt&more=0';

    /** @var list<string> */
    private array $changed = [];

    /** Anya manages project 3, Boris only reads it. */
    private function control(FakeHttpClient $http): AppBrowserControl {
        $browser = new BrowserClient(new HttpClient($http, []), 'http://browser:3000', 'token-token-token');
        $tabs = new AppBrowserTabs(
            $browser,
            static fn(Member $m, string $context): bool => $context === 'project:3' || $context === 'member:' . $m->id,
            static fn(Member $m, string $context): bool => $m->id === 7 || $context === 'member:' . $m->id,
            static fn(int $project): int => 7,
        );
        return new AppBrowserControl($browser, $tabs, new NullLogger(), function (string $context): void {
            $this->changed[] = $context;
        });
    }

    private static function anya(): Member {
        return new Member(7, MemberType::Human, Role::user(), 'Аня');
    }

    private static function tab(string $context = 'project:3', string $profile = 'shop', string $id = 'a1b2c3'): TabAddress {
        return new TabAddress($context, $profile, $id);
    }

    public function testAMemberGetsFramesAndActsInTheTab(): void {
        $http = new FakeHttpClient([
            'http://browser:3000/tabs/frame' => [200, self::JSON, '{"n":4,"jpeg":"/9j/4AAQ","hash":"h","state":{"url":"https://ya.ru/","ask":null}}'],
            'http://browser:3000/tabs/input' => [200, self::JSON, '{"ok":true}'],
            'http://browser:3000/tabs/go' => [403, self::JSON, '{"error":"адрес запрещён: внутренний"}'],
            'http://browser:3000/tabs/copy' => [200, self::JSON, '{"text":"слово"}'],
            'http://browser:3000/tabs/answer' => [200, self::JSON, '{"ok":true}'],
            'http://browser:3000/tabs/window' => [404, self::JSON, '{"error":"нет"}'],
        ]);
        $control = $this->control($http);
        $frame = $control->frame(self::anya(), self::tab(), 'd1-a', true, 3, 'g', 60);
        self::assertSame([4, '/9j/4AAQ', 'h', ['url' => 'https://ya.ru/', 'ask' => null], ''], [$frame['n'], $frame['jpeg'], $frame['hash'], $frame['state'], $frame['text']]);
        self::assertSame(['profile' => 'p7/projects/3/shop', 'id' => 'a1b2c3', 'who' => 'Аня', 'viewer' => 'd1-a', 'control' => true, 'after' => 3, 'hash' => 'g', 'wait' => AppBrowserControl::WAIT_MAX], json_decode($http->bodies[0], true));

        self::assertTrue($control->input(self::anya(), self::tab(), [['type' => 'text', 'text' => 'код']])['ok']);
        self::assertCount(0, $this->changed, 'typing changes no line of the list');
        self::assertSame(['ok' => false, 'text' => t('app.browser_tabs.address')], $control->go(self::anya(), self::tab(), 'open', 'http://10.0.0.1/'));
        self::assertSame('слово', $control->copy(self::anya(), self::tab(), false)['copied']);
        self::assertTrue($control->answer(self::anya(), self::tab(), 'q1', ['ok' => true, 'password' => 'p'])['ok']);
        self::assertSame(['project:3'], $this->changed);
        self::assertSame(['ok' => false, 'text' => t('app.browser_tabs.gone')], $control->window(self::anya(), self::tab(), 'close', null), 'the service knows no such window');
    }

    public function testWhoMayNotWatchActsNowhere(): void {
        $http = new FakeHttpClient();
        $control = $this->control($http);
        $boris = new Member(8, MemberType::Human, Role::user(), 'Борис');
        $calls = [
            static fn(Member $m, TabAddress $at): mixed => $control->frame($m, $at, 'd', false, 0, '', 0),
            static fn(Member $m, TabAddress $at): mixed => $control->input($m, $at, [['type' => 'text', 'text' => 'x']]),
            static fn(Member $m, TabAddress $at): mixed => $control->go($m, $at, 'back', ''),
            static fn(Member $m, TabAddress $at): mixed => $control->copy($m, $at, true),
            static fn(Member $m, TabAddress $at): mixed => $control->answer($m, $at, 'q', ['ok' => true]),
            static fn(Member $m, TabAddress $at): mixed => $control->window($m, $at, 'close', null),
            static fn(Member $m, TabAddress $at): mixed => $control->announce($m, $at, 'q', 'a', 1, false),
            static fn(Member $m, TabAddress $at): mixed => $control->saved($m, $at, 'g'),
            static fn(Member $m, TabAddress $at): mixed => $control->receive($m, $at->context, '{"profile":"' . $at->profile . '","id":"' . $at->id . '","size":1}', new ReadableBuffer('x')),
            static fn(Member $m, TabAddress $at): mixed => $control->fetch($m, $at->context, '{"profile":"' . $at->profile . '","id":"' . $at->id . '"}'),
        ];
        // who only reads the project; the own context of another member; no context; a path in place of a profile or a tab
        $places = [[$boris, self::tab()], [$boris, self::tab('member:7')], [self::anya(), self::tab('global')], [self::anya(), self::tab('project:4')], [self::anya(), self::tab(profile: '../main')], [self::anya(), self::tab(id: '../x')]];
        foreach ($calls as $n => $call) {
            foreach ($places as $k => [$member, $at]) {
                try {
                    $call($member, $at);
                    self::fail('call ' . $n . ' in place ' . $k);
                } catch (AppChatError $e) {
                    self::assertSame(AppChatError::NOT_FOUND, $e->reason);
                }
            }
        }
        self::assertSame([], $http->requested, 'the browser is not asked');
    }

    public function testFilesGoBothWaysByWhatTheirTicketsCarry(): void {
        $http = new FakeHttpClient([
            self::FILE => [200, self::JSON, '{"ok":true}'],
            'http://browser:3000/tabs/saved' => [200, ['x-file-name' => rawurlencode('Счёт.pdf')], '%PDF'],
        ]);
        $control = $this->control($http);
        $carried = $control->announce(self::anya(), self::tab(), 'q1', 'cv.txt', 3, false);
        self::assertSame(3, AppBrowserControl::announced($carried));
        self::assertTrue($control->receive(self::anya(), 'project:3', $carried, new ReadableBuffer('abc')));
        self::assertSame('abc', $http->bodies[0]);
        self::assertFalse($control->receive(self::anya(), 'project:3', $control->announce(self::anya(), self::tab(), 'q2', 'cv.txt', 3, false), new ReadableBuffer('abc')), 'the page waits no more');

        $file = $control->fetch(self::anya(), 'project:3', $control->saved(self::anya(), self::tab(), 'b0c1'));
        self::assertSame(['Счёт.pdf', '%PDF'], $file === null ? null : [$file['name'], buffer($file['body'])]);
        $this->expectException(AppChatError::class);
        $control->announce(self::anya(), self::tab(), 'q1', 'big', AppBrowserControl::FILE_MAX + 1, false);
    }
}
