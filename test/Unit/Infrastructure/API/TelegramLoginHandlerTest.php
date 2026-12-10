<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\Infrastructure\API;

use Amp\Http\Server\Driver\Client;
use Amp\Http\Server\Request;
use Amp\PHPUnit\AsyncTestCase;
use Amp\Socket\InternetAddress;
use League\Uri\Http;
use Mercurius\Device\DeviceKey;
use OpenCCK\App\Api\BotLogin;
use OpenCCK\App\Api\TelegramIdTokens;
use OpenCCK\App\Api\TelegramOidc;
use OpenCCK\App\Machine\EnrollCode;
use OpenCCK\Infrastructure\API\Handler\TelegramLoginHandler;
use OpenCCK\Test\Support\FakeMessenger;
use OpenCCK\Test\Support\InMemoryMachineRepository;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use OpenCCK\Test\Support\MutableHttp;

use function Amp\ByteStream\buffer;

/**
 * The HTTP side of the sign-in through Telegram: JSON answers never cached, the cookie of OpenID Connect locked down
 * and cleared after the result, the return from Telegram redirected or refused.
 *
 * spec: brief/client-app.md#вход-в-клиентское-приложение
 */
final class TelegramLoginHandlerTest extends AsyncTestCase {
    private const BASE = 'https://agent.example';

    /** @param non-empty-string $method */
    private function request(string $method, string $path, string $body = '', ?string $cookie = null): Request {
        $client = $this->createMock(Client::class);
        $client->method('getRemoteAddress')->willReturn(new InternetAddress('203.0.113.1', 5000));
        $request = new Request($client, $method, Http::new(self::BASE . $path), $cookie === null ? [] : ['cookie' => TelegramOidc::COOKIE . '=' . $cookie], $body);
        return $request;
    }

    private function oidc(): TelegramOidc {
        $machines = new InMemoryMachineRepository();
        $http = new MutableHttp();
        return new TelegramOidc('123', 'secret', self::BASE, new InMemoryMemberRepository(), new EnrollCode($machines), $machines, 'SHA256:x', new TelegramIdTokens($http->client(), static fn(): int => time()), $http->client(), static fn(): int => time());
    }

    public function testTheBotLinkStartsAndPollsAsJson(): void {
        $machines = new InMemoryMachineRepository();
        $bot = new BotLogin('mercurius_bot', new InMemoryMemberRepository(), new EnrollCode($machines), new FakeMessenger(), 'SHA256:x', static fn(): int => time());
        $start = (new TelegramLoginHandler(TelegramLoginHandler::BOT_START, bot: $bot))->handleRequest($this->request('POST', '/web/login/start', json_encode(['key' => DeviceKey::generate()->publicKey], JSON_THROW_ON_ERROR)));
        self::assertSame(200, $start->getStatus());
        self::assertSame('no-store', $start->getHeader('cache-control'));
        self::assertNull($start->getHeader('access-control-allow-origin'));
        /** @var array{request: string} $body */
        $body = json_decode(buffer($start->getBody()), true, 4, JSON_THROW_ON_ERROR);

        $poll = (new TelegramLoginHandler(TelegramLoginHandler::BOT_POLL, bot: $bot))->handleRequest($this->request('POST', '/web/login/poll', json_encode(['request' => $body['request']], JSON_THROW_ON_ERROR)));
        self::assertSame('{"state":"waiting"}', buffer($poll->getBody()));
    }

    public function testTheCookieOfTheStartIsLockedDownAndTheResultClearsIt(): void {
        $oidc = $this->oidc();
        $start = (new TelegramLoginHandler(TelegramLoginHandler::OIDC_START, oidc: $oidc))->handleRequest($this->request('POST', '/web/telegram/oidc/start', json_encode(['key' => DeviceKey::generate()->publicKey], JSON_THROW_ON_ERROR)));
        self::assertSame(200, $start->getStatus());
        $cookie = (string) $start->getHeader('set-cookie');
        self::assertMatchesRegularExpression('~^mk_oidc=[A-Za-z0-9_-]{43}; Path=/web/telegram; HttpOnly; Secure; SameSite=Lax; Max-Age=600$~', $cookie);

        $result = (new TelegramLoginHandler(TelegramLoginHandler::OIDC_RESULT, oidc: $oidc))->handleRequest($this->request('POST', '/web/telegram/oidc/result', '{"result":"x"}', 'v'));
        self::assertSame(400, $result->getStatus());
        self::assertNull($result->getHeader('set-cookie'), 'a result not taken leaves the cookie of a sign-in under way');
    }

    public function testAReturnWithAnUnknownStateIsRefused(): void {
        $response = (new TelegramLoginHandler(TelegramLoginHandler::OIDC_CALLBACK, oidc: $this->oidc()))->handleRequest($this->request('GET', '/web/telegram/callback?code=c&state=' . str_repeat('a', 43), cookie: 'v'));
        self::assertSame(400, $response->getStatus());
        self::assertNull($response->getHeader('location'));
    }
}
