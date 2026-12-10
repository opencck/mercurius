<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\Infrastructure\API\Handler;

use Amp\Http\Server\Driver\Client;
use Amp\Http\Server\Request;
use League\Uri\Http;
use OpenCCK\Infrastructure\API\Handler\LoginWaysHandler;
use PHPUnit\Framework\TestCase;

final class LoginWaysHandlerTest extends TestCase {
    public function testNamesTheWaysWithoutCaching(): void {
        $handler = new LoginWaysHandler(['bot' => true, 'oidc' => false, 'miniApp' => true]);

        $response = $handler->handleRequest(new Request($this->createMock(Client::class), 'GET', Http::new('https://agent.test/web/login/ways')));

        self::assertSame(200, $response->getStatus());
        self::assertSame('no-store', $response->getHeader('cache-control'));
        self::assertSame('{"bot":true,"oidc":false,"miniApp":true}', $response->getBody()->read());
    }
}
