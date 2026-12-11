<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Api;

use Mercurius\Device\DeviceKey;
use Mercurius\Messenger\IncomingCallback;
use Mercurius\Messenger\IncomingMessage;
use OpenCCK\App\Api\BotLogin;
use OpenCCK\App\Machine\EnrollCode;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Test\Support\FakeMessenger;
use OpenCCK\Test\Support\InMemoryMachineRepository;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use PHPUnit\Framework\TestCase;

/**
 * Sign-in through the bot: the device asks for a link, the member opens it in Telegram and picks the number the
 * device shows; the right number gives the device a code bound to its key, anything else burns the request.
 *
 * spec: brief/client-app.md#вход-в-клиентское-приложение
 */
final class BotLoginTest extends TestCase {
    private const SERVER_KEY = 'SHA256:5555555555555555555555555555555555555555555555555555555555555555';

    private InMemoryMemberRepository $members;
    private InMemoryMachineRepository $machines;
    private FakeMessenger $messenger;
    private BotLogin $login;
    private EnrollCode $codes;
    private int $now = 1_800_000_000;

    protected function setUp(): void {
        $this->members = new InMemoryMemberRepository();
        $this->members->ensureAgentOwner('telegram', '42', 'Owner');
        $this->machines = new InMemoryMachineRepository();
        $this->messenger = new FakeMessenger();
        $this->codes = new EnrollCode($this->machines);
        $this->login = new BotLogin('mercurius_bot', $this->members, $this->codes, $this->messenger, self::SERVER_KEY, fn(): int => $this->now);
    }

    private function member(string $telegramId = '77'): Member {
        $visitor = $this->members->createVisitor('telegram', $telegramId, 'Anna');
        return $this->members->decideVisitor($visitor->id, Role::user(), MemberStatus::Active) ?? $visitor;
    }

    /** @return array{request: string, link: string, digits: int, key: DeviceKey} */
    private function start(string $address = '203.0.113.1', ?string $device = 'Firefox on Linux'): array {
        $key = DeviceKey::generate();
        [$status, $body] = $this->login->start(json_encode(['key' => $key->publicKey, 'device' => $device], JSON_THROW_ON_ERROR), $address);
        self::assertSame(200, $status, json_encode($body, JSON_THROW_ON_ERROR));
        self::assertIsString($body['request']);
        self::assertIsString($body['link']);
        self::assertIsInt($body['digits']);
        return ['request' => $body['request'], 'link' => $body['link'], 'digits' => $body['digits'], 'key' => $key];
    }

    private function open(string $link, string $userId = '77'): void {
        $payload = substr($link, (int) strpos($link, '?start=') + 7);
        $member = $this->members->findByMessengerAccount('telegram', $userId);
        self::assertNotNull($member);
        $this->login->opened(self::message('/start ' . $payload, $userId), $member);
    }

    private static function message(string $text, string $userId): IncomingMessage {
        return new IncomingMessage('telegram', $userId, $userId, null, 'Anna', $text, '1', null, true, new \DateTimeImmutable(), 'u1');
    }

    /** @return list<string> the callback data of the buttons of the last card */
    private function buttons(): array {
        $last = end($this->messenger->buttons);
        self::assertIsArray($last);
        $data = [];
        foreach ($last as $row) {
            foreach ($row as $button) {
                $data[] = $button->data;
            }
        }
        return $data;
    }

    private function press(string $data, string $userId = '77'): void {
        $this->login->handleCallback(new IncomingCallback('telegram', 'cb', $userId, $userId, null, '100', $data, 'u2'));
    }

    /** @return array<string, mixed> */
    private function poll(string $request, string $address = '203.0.113.1'): array {
        return $this->login->poll(json_encode(['request' => $request], JSON_THROW_ON_ERROR), $address)[1];
    }

    private function choice(int $number): string {
        foreach ($this->buttons() as $data) {
            if (str_ends_with($data, ':' . $number)) {
                return $data;
            }
        }
        self::fail('no button ' . $number);
    }

    public function testStartGivesALinkToTheBotAndTwoDigits(): void {
        $started = $this->start();
        self::assertMatchesRegularExpression('~^https://t\.me/mercurius_bot\?start=login_[A-Za-z0-9_-]{22}$~', $started['link']);
        self::assertMatchesRegularExpression('~^[A-Za-z0-9_-]{43}$~', $started['request']);
        self::assertGreaterThanOrEqual(10, $started['digits']);
        self::assertLessThanOrEqual(99, $started['digits']);
        self::assertSame(['state' => 'waiting'], $this->poll($started['request']));
    }

    public function testABadKeyOrBodyIsRefused(): void {
        self::assertSame(400, $this->login->start('{"key":"nope"}', '203.0.113.1')[0]);
        self::assertSame(400, $this->login->start('not json', '203.0.113.1')[0]);
        self::assertSame(400, $this->login->poll('{"request":"short"}', '203.0.113.1')[0]);
    }

    public function testWithoutTheBotNameThereIsNoLink(): void {
        $login = new BotLogin(null, $this->members, $this->codes, $this->messenger, self::SERVER_KEY, fn(): int => $this->now);
        self::assertSame(503, $login->start(json_encode(['key' => DeviceKey::generate()->publicKey], JSON_THROW_ON_ERROR), '203.0.113.1')[0]);
        $login->knowBotName('late_bot');
        self::assertSame(200, $login->start(json_encode(['key' => DeviceKey::generate()->publicKey], JSON_THROW_ON_ERROR), '203.0.113.1')[0]);
    }

    public function testTheRightNumberGivesTheDeviceACodeOnce(): void {
        $member = $this->member();
        $started = $this->start();
        $this->open($started['link']);

        $card = end($this->messenger->log);
        self::assertIsArray($card);
        self::assertSame('77', $card[1]);
        self::assertStringContainsString('Firefox on Linux', $card[2]);
        self::assertStringContainsString('203.0.113.1', $card[2]);
        self::assertCount(6, $this->buttons(), 'five numbers and «No»');

        $this->press($this->choice($started['digits']));

        $ready = $this->poll($started['request']);
        self::assertSame('ready', $ready['state']);
        self::assertSame(self::SERVER_KEY, $ready['server_key']);
        self::assertFalse($ready['owner']);
        self::assertIsString($ready['code']);
        self::assertSame(['state' => 'expired'], $this->poll($started['request']), 'the code is given once');
        self::assertNull($this->codes->spend($ready['code'], Machine::TYPE_CHAT, DeviceKey::generate()->fingerprint()), 'another key cannot use it');
        $grant = $this->codes->spend($ready['code'], Machine::TYPE_CHAT, $started['key']->fingerprint());
        self::assertIsArray($grant);
        self::assertSame($member->id, $grant['memberId']);
        self::assertSame('77', $grant['chatId'], 'the news of the new device go to the chat where it was confirmed');
    }

    public function testAWrongNumberOrNoBurnsTheRequest(): void {
        $this->member();
        $started = $this->start();
        $this->open($started['link']);
        $wrong = array_values(array_filter($this->buttons(), static fn(string $d): bool => !str_ends_with($d, ':' . $started['digits']) && !str_ends_with($d, ':x')));
        self::assertCount(4, $wrong);
        $right = $this->choice($started['digits']);
        $this->press($wrong[0]);
        self::assertSame(['state' => 'refused'], $this->poll($started['request']));
        // the right number after a wrong one changes nothing
        $this->press($right);
        self::assertSame(['state' => 'refused'], $this->poll($started['request']));

        $this->now += BotLogin::PAUSE + 1;
        $again = $this->start();
        $this->open($again['link']);
        $no = array_values(array_filter($this->buttons(), static fn(string $d): bool => str_ends_with($d, ':x')));
        $this->press($no[0]);
        self::assertSame(['state' => 'refused'], $this->poll($again['request']));
    }

    public function testOnlyTheOneWhoOpenedTheLinkMayPress(): void {
        $this->member();
        $this->member('88');
        $started = $this->start();
        $this->open($started['link']);
        $right = $this->choice($started['digits']);

        $this->press($right, '88');
        $this->press($right, '42');
        self::assertSame(['state' => 'waiting'], $this->poll($started['request']), 'neither another member nor the agent owner decides');

        $this->open($started['link'], '88');
        self::assertSame(['state' => 'waiting'], $this->poll($started['request']));

        $this->press($right);
        self::assertSame('ready', $this->poll($started['request'])['state']);
    }

    public function testTwoPressesMakeOneDecision(): void {
        $member = $this->member();
        $started = $this->start();
        $this->open($started['link']);
        $right = $this->choice($started['digits']);
        $no = array_values(array_filter($this->buttons(), static fn(string $d): bool => str_ends_with($d, ':x')))[0];

        $first = \Amp\async(fn() => $this->press($right));
        $second = \Amp\async(fn() => $this->press($no));
        \Amp\Future\await([$first, $second]);

        self::assertSame('ready', $this->poll($started['request'])['state']);
        self::assertSame(1, $this->machines->liveCodesOf($member->id, Machine::TYPE_CHAT));
    }

    public function testTheRequestLivesTenMinutes(): void {
        $this->member();
        $started = $this->start();
        $this->now += 601;
        self::assertSame(['state' => 'expired'], $this->poll($started['request']));
        $this->open($started['link']);
        self::assertSame([], array_filter($this->buttons(), static fn(string $d): bool => $d !== ''), 'no card for a dead request');
    }

    public function testStartsArePacedByAddressAndLiveRequestsAreBounded(): void {
        for ($i = 0; $i < 10; $i++) {
            $this->start('203.0.113.9');
        }
        self::assertSame(429, $this->login->start(json_encode(['key' => DeviceKey::generate()->publicKey], JSON_THROW_ON_ERROR), '203.0.113.9')[0]);

        $first = $this->start('198.51.100.0');
        // ten from the address above and this one are live already; filled from more addresses (each paced by itself)
        for ($i = 12; $i <= BotLogin::MAX_LIVE; $i++) {
            $this->start('2001:db8:' . dechex(intdiv($i, 9)) . '::' . ($i % 9 + 1));
        }
        self::assertSame(503, $this->login->start(json_encode(['key' => DeviceKey::generate()->publicKey], JSON_THROW_ON_ERROR), '192.0.2.200')[0], 'full: a new request waits');
        self::assertSame(['state' => 'waiting'], $this->poll($first['request'], '198.51.100.0'), 'the live requests of others are not pushed out');
    }

    public function testPollsArePacedByAddress(): void {
        $started = $this->start();
        for ($i = 0; $i < 60; $i++) {
            $this->poll($started['request'], '192.0.2.1');
        }
        self::assertSame(429, $this->login->poll(json_encode(['request' => $started['request']], JSON_THROW_ON_ERROR), '192.0.2.1')[0]);
    }

    public function testTheDeviceDescriptionIsOneShortLine(): void {
        $this->member();
        $started = $this->start(device: "Evil\n\u{202E}device " . str_repeat('x', 100));
        $this->open($started['link']);
        $card = end($this->messenger->log);
        self::assertIsArray($card);
        self::assertStringNotContainsString("Evil\n", $card[2]);
        self::assertStringNotContainsString("\u{202E}", $card[2]);
        self::assertStringNotContainsString(str_repeat('x', 60), $card[2]);
    }

    public function testThePayloadIsReadFromTheStartCommand(): void {
        self::assertSame('abcDEF_-0123456789abcd', BotLogin::token('/start login_abcDEF_-0123456789abcd'));
        self::assertSame('abcDEF_-0123456789abcd', BotLogin::token('/start@mercurius_bot login_abcDEF_-0123456789abcd'));
        self::assertNull(BotLogin::token('/start'));
        self::assertNull(BotLogin::token('/start hello'));
        self::assertNull(BotLogin::token('/start login_bad!'));
    }

    /** @return list<string> the texts sent to a chat */
    private function sentTo(string $chat): array {
        return array_values(array_map(static fn(array $e): string => $e[2], array_filter($this->messenger->log, static fn(array $e): bool => $e[0] === 'send' && $e[1] === $chat)));
    }

    public function testAWrongPickPausesSignInThroughTheBotForAQuarterOfAnHour(): void {
        $this->member();
        $started = $this->start();
        $this->open($started['link']);
        $wrong = array_values(array_filter($this->buttons(), static fn(string $d): bool => !str_ends_with($d, ':' . $started['digits']) && !str_ends_with($d, ':x')));
        $this->press($wrong[0]);
        self::assertContains(\Mercurius\I18n\t('login.paused_notice'), $this->sentTo('77'), 'the member hears that a sign-in was refused');

        $next = $this->start('198.51.100.7');
        $cards = count($this->messenger->buttons);
        $this->open($next['link']);
        self::assertSame(\Mercurius\I18n\t('login.paused'), end($this->messenger->log)[2] ?? null);
        self::assertSame([], end($this->messenger->buttons), 'no card while paused');
        self::assertCount($cards + 1, $this->messenger->buttons);

        $this->now += BotLogin::PAUSE + 1;
        $later = $this->start('198.51.100.8');
        $this->open($later['link']);
        self::assertCount(6, $this->buttons(), 'the pause is over');
    }

    public function testCardsOpenedBeforeAWrongPickAreRefusedToo(): void {
        $this->member();
        // several forwarded links opened at once: one wrong pick must not leave the others to guess on
        $first = $this->start('198.51.100.1');
        $second = $this->start('198.51.100.2');
        $this->open($first['link']);
        $firstCard = $this->buttons();
        $this->open($second['link']);
        $secondCard = $this->buttons();
        $wrong = array_values(array_filter($firstCard, static fn(string $d): bool => !str_ends_with($d, ':' . $first['digits']) && !str_ends_with($d, ':x')));
        $this->press($wrong[0]);
        $right = array_values(array_filter($secondCard, static fn(string $d): bool => str_ends_with($d, ':' . $second['digits'])));
        $this->press($right[0]);
        self::assertSame(['state' => 'refused'], $this->poll($second['request'], '198.51.100.2'), 'the other card was refused with the pause');
    }

    public function testNoPausesSignInToo(): void {
        $this->member();
        $started = $this->start();
        $this->open($started['link']);
        $this->press(array_values(array_filter($this->buttons(), static fn(string $d): bool => str_ends_with($d, ':x')))[0]);
        self::assertContains(\Mercurius\I18n\t('login.paused_notice'), $this->sentTo('77'));
        $next = $this->start('198.51.100.7');
        $this->open($next['link']);
        self::assertSame(\Mercurius\I18n\t('login.paused'), end($this->messenger->log)[2] ?? null);
    }

    public function testTheAgentOwnerTypesTheNumber(): void {
        $started = $this->start();
        $this->open($started['link'], '42');
        $card = end($this->messenger->log);
        self::assertIsArray($card);
        self::assertStringContainsString('Firefox on Linux', $card[2]);
        self::assertCount(1, $this->buttons(), 'only «No»: the agent owner types the number');

        self::assertFalse($this->login->answered(self::message('hello', '42')), 'other text goes on to the agent');
        self::assertFalse($this->login->answered(self::message((string) $started['digits'], '77')), 'another account');
        self::assertSame(['state' => 'waiting'], $this->poll($started['request']));
        self::assertTrue($this->login->answered(self::message(' ' . $started['digits'] . ' ', '42')));
        $ready = $this->poll($started['request']);
        self::assertSame('ready', $ready['state']);
        self::assertTrue($ready['owner']);
        self::assertFalse($this->login->answered(self::message((string) $started['digits'], '42')), 'nothing waits any more');
    }

    public function testAWrongTypedNumberRefusesAndPauses(): void {
        $started = $this->start();
        $this->open($started['link'], '42');
        $wrong = $started['digits'] === 99 ? 98 : $started['digits'] + 1;
        self::assertTrue($this->login->answered(self::message((string) $wrong, '42')));
        self::assertSame(['state' => 'refused'], $this->poll($started['request']));
        self::assertContains(\Mercurius\I18n\t('login.paused_notice'), $this->sentTo('42'));
        $next = $this->start('198.51.100.7');
        $this->open($next['link'], '42');
        self::assertSame(\Mercurius\I18n\t('login.paused'), end($this->messenger->log)[2] ?? null);
    }

    public function testATypedAnswerAfterTheRequestDiedIsNotTaken(): void {
        $started = $this->start();
        $this->open($started['link'], '42');
        $this->now += BotLogin::TTL + 1;
        self::assertFalse($this->login->answered(self::message((string) $started['digits'], '42')));
    }

    public function testTheDeviceDescriptionKeepsOnlyPlainCharacters(): void {
        $this->member();
        $started = $this->start(device: 'Chrome (Win 11) https://evil.example @someone v1.2_beta-3');
        $this->open($started['link']);
        $card = end($this->messenger->log);
        self::assertIsArray($card);
        self::assertStringContainsString('Chrome (Win 11)', $card[2]);
        self::assertStringNotContainsString('https://', $card[2]);
        self::assertStringNotContainsString('@someone', $card[2]);
        self::assertStringContainsString('v1.2_beta-3', $card[2]);
    }
}
