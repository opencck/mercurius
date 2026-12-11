<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Api;

use Mercurius\Device\DeviceKey;
use OpenCCK\App\Api\MiniAppEndpoint;
use OpenCCK\App\Machine\EnrollCode;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Test\Support\InMemoryMachineRepository;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use PHPUnit\Framework\TestCase;

/**
 * The Mini App asks for a one-time code with the signed initData of Telegram: the signature, its age and its one use
 * are checked, and the code goes only to a known member, bound to the key of their browser.
 *
 * spec: brief/connections.md#вход-клиента-без-мессенджеров
 * ref: docs/notes/telegram-mini-apps.md (fetched 2026-12-06) — the check; the vector is the worked example of
 *      docs.telegram-mini-apps.com, secret and hash verified by computation
 */
final class MiniAppEntranceTest extends TestCase {
    private const TOKEN = '5768337691:AAH5YkoiEuPk8-FZa32hStHTqXiLPtAEhx8';
    private const SAMPLE = 'query_id=AAHdF6IQAAAAAN0XohDhrOrc&user=%7B%22id%22%3A279058397%2C%22first_name%22%3A%22Vladislav%22%2C%22last_name%22%3A%22Kibenko%22%2C%22username%22%3A%22vdkfrost%22%2C%22language_code%22%3A%22ru%22%2C%22is_premium%22%3Atrue%7D&auth_date=1662771648&hash=c501b71e775f74ce10e377dea85a7ea24ecd640b223ea86dfe453e0eaed2e2b2';
    private const SIGNED_AT = 1662771648;

    private InMemoryMemberRepository $members;
    private InMemoryMachineRepository $machines;
    private int $now = self::SIGNED_AT + 10;

    protected function setUp(): void {
        $this->members = new InMemoryMemberRepository();
        $this->members->ensureAgentOwner('telegram', '42', 'Owner');
        $this->machines = new InMemoryMachineRepository();
    }

    private function entrance(): MiniAppEndpoint {
        return new MiniAppEndpoint(self::TOKEN, $this->members, new EnrollCode($this->machines), $this->machines, 'SHA256:' . str_repeat('5', 64), fn(): int => $this->now);
    }

    private function member(): Member {
        $visitor = $this->members->createVisitor('telegram', '279058397', 'Vladislav');
        return $this->members->decideVisitor($visitor->id, Role::user(), MemberStatus::Active) ?? $visitor;
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function ask(string $initData, ?string $key = null, string $address = '203.0.113.1'): array {
        return $this->entrance()->handle(json_encode(['init_data' => $initData, 'key' => $key ?? DeviceKey::generate()->publicKey], JSON_THROW_ON_ERROR), $address);
    }

    /**
     * Signs fields as Telegram does, for cases the published sample does not cover.
     *
     * @param array<string, string> $fields
     */
    private static function sign(array $fields): string {
        ksort($fields);
        $lines = [];
        foreach ($fields as $k => $v) {
            $lines[] = $k . '=' . $v;
        }
        $check = implode("\n", $lines);
        $fields['hash'] = hash_hmac('sha256', $check, hash_hmac('sha256', self::TOKEN, 'WebAppData', true));
        return http_build_query($fields, '', '&', PHP_QUERY_RFC3986);
    }

    public function testTheSignedSampleGivesTheMemberACodeBoundToTheirKey(): void {
        $person = $this->member();
        $key = DeviceKey::generate();

        [$status, $body] = (new MiniAppEndpoint(self::TOKEN, $this->members, $codes = new EnrollCode($this->machines), $this->machines, 'SHA256:' . str_repeat('5', 64), fn(): int => $this->now))
            ->handle(json_encode(['init_data' => self::SAMPLE, 'key' => $key->publicKey], JSON_THROW_ON_ERROR), '203.0.113.1');

        self::assertSame(200, $status);
        self::assertSame('SHA256:' . str_repeat('5', 64), $body['server_key']);
        self::assertFalse($body['owner']);
        self::assertIsString($body['code']);
        self::assertNull($codes->spend($body['code'], Machine::TYPE_CHAT, DeviceKey::generate()->fingerprint()), 'another key cannot use it');
        self::assertSame($person->id, $codes->spend($body['code'], Machine::TYPE_CHAT, $key->fingerprint())['memberId'] ?? null);
    }

    public function testAForgedOrChangedSignatureIsRefused(): void {
        $this->member();
        self::assertSame(401, $this->ask(str_replace('auth_date=1662771648', 'auth_date=1662771649', self::SAMPLE))[0]);
        self::assertSame(401, $this->ask(str_replace('c501b71e', 'd501b71e', self::SAMPLE))[0]);
        self::assertSame(400, $this->ask('user=1&user=2&auth_date=1&hash=' . str_repeat('a', 64))[0], 'a repeated key');
    }

    public function testOldInitDataIsRefused(): void {
        $this->member();
        $this->now = self::SIGNED_AT + 301;
        self::assertSame(401, $this->ask(self::SAMPLE)[0]);
    }

    public function testInitDataServesOnce(): void {
        $this->member();
        $entrance = $this->entrance();
        $once = static fn(MiniAppEndpoint $e): int => $e->handle(json_encode(['init_data' => self::SAMPLE, 'key' => DeviceKey::generate()->publicKey], JSON_THROW_ON_ERROR), '203.0.113.1')[0];
        self::assertSame(200, $once($entrance));
        self::assertSame(401, $once($entrance), 'the same initData again');
    }

    public function testOnlyAKnownActiveMemberGetsACode(): void {
        self::assertSame(403, $this->ask(self::SAMPLE)[0], 'a Telegram account the agent does not know');
        $this->members->createVisitor('telegram', '279058397', 'Vladislav');
        self::assertSame(403, $this->ask(self::sign(['auth_date' => (string) self::SIGNED_AT, 'user' => '{"id":279058397,"first_name":"V"}']))[0], 'a visitor who is not approved');
    }

    public function testTheAgentOwnerIsToldTheyAreTheAgentOwner(): void {
        [$status, $body] = $this->ask(self::sign(['auth_date' => (string) self::SIGNED_AT, 'user' => '{"id":42,"first_name":"Owner"}']));
        self::assertSame([200, true], [$status, $body['owner']]);
    }

    public function testANewCodeReplacesTheEarlierOne(): void {
        $this->member();
        $first = $this->ask(self::sign(['auth_date' => (string) self::SIGNED_AT, 'query_id' => 'a', 'user' => '{"id":279058397,"first_name":"V"}']))[1]['code'];
        $this->ask(self::sign(['auth_date' => (string) self::SIGNED_AT, 'query_id' => 'b', 'user' => '{"id":279058397,"first_name":"V"}']));
        self::assertIsString($first);
        self::assertNull((new EnrollCode($this->machines))->spend($first, Machine::TYPE_CHAT));
    }

    public function testRequestsAreLimitedPerAddress(): void {
        $this->member();
        $entrance = $this->entrance();
        $statuses = [];
        for ($i = 0; $i < 12; $i++) {
            $body = json_encode(['init_data' => self::sign(['auth_date' => (string) self::SIGNED_AT, 'query_id' => 'q' . $i, 'user' => '{"id":1,"first_name":"x"}']), 'key' => DeviceKey::generate()->publicKey], JSON_THROW_ON_ERROR);
            $statuses[] = $entrance->handle($body, '198.51.100.9')[0];
        }
        self::assertContains(429, $statuses);
        // new IPv6 addresses of one /64 are one address
        $statuses = [];
        for ($i = 0; $i < 12; $i++) {
            $body = json_encode(['init_data' => self::sign(['auth_date' => (string) self::SIGNED_AT, 'query_id' => 'v' . $i, 'user' => '{"id":1,"first_name":"x"}']), 'key' => DeviceKey::generate()->publicKey], JSON_THROW_ON_ERROR);
            $statuses[] = $entrance->handle($body, '2001:db8:1:2::' . dechex($i + 1))[0];
        }
        self::assertContains(429, $statuses);
    }

    public function testABrokenKeyOrBodyIsRefused(): void {
        $this->member();
        self::assertSame(400, $this->ask(self::SAMPLE, 'not a key')[0]);
        self::assertSame(400, $this->entrance()->handle('not json', '203.0.113.1')[0]);
    }
}
