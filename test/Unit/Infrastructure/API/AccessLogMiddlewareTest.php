<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\Infrastructure\API;

use Amp\Http\Server\Driver\Client;
use Amp\Http\Server\Request;
use Amp\Http\Server\RequestHandler\ClosureRequestHandler;
use Amp\Http\Server\Response;
use Amp\PHPUnit\AsyncTestCase;
use Amp\Socket\InternetAddress;
use League\Uri\Http;
use OpenCCK\Infrastructure\API\Middleware\AccessLogMiddleware;
use Psr\Log\AbstractLogger;

/** spec: brief/client-app.md#файлы-клиентского-приложения — a ticket in the path of a file is a key: never logged */
final class AccessLogMiddlewareTest extends AsyncTestCase {
    public function testTheTicketOfAFileIsMaskedInTheLog(): void {
        $logger = new class extends AbstractLogger {
            /** @var list<array<array-key, mixed>> */
            public array $contexts = [];

            public function log($level, \Stringable|string $message, array $context = []): void {
                $this->contexts[] = $context;
            }
        };
        $client = $this->createMock(Client::class);
        $client->method('getRemoteAddress')->willReturn(new InternetAddress('127.0.0.1', 1234));
        $ticket = str_repeat('Ab_-', 10) . 'xyz';
        $middleware = new AccessLogMiddleware($logger);
        $handler = new ClosureRequestHandler(static fn(): Response => new Response(204));

        $middleware->handleRequest(new Request($client, 'GET', Http::new('https://agent.example/api/app/files/' . $ticket)), $handler);
        $middleware->handleRequest(new Request($client, 'GET', Http::new('https://agent.example/health')), $handler);

        self::assertSame('/api/app/files/***', $logger->contexts[0]['path'] ?? null);
        self::assertStringNotContainsString($ticket, (string) json_encode($logger->contexts));
        self::assertSame('/health', $logger->contexts[1]['path'] ?? null);
    }
}
