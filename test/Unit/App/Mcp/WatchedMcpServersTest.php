<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Mcp;

use OpenCCK\App\Mcp\WatchedMcpServers;
use OpenCCK\Domain\Mcp\McpConnection;
use OpenCCK\Test\Support\InMemoryMcpServerRepository;
use PHPUnit\Framework\TestCase;

/**
 * spec: brief/client-app.md#события-панелей
 */
final class WatchedMcpServersTest extends TestCase {
    public function testAChangeAPersonSeesIsToldAQuietCheckIsNot(): void {
        $servers = new WatchedMcpServers(new InMemoryMcpServerRepository());
        $told = [];
        $servers->watch(static function (string $context) use (&$told): void {
            $told[] = $context;
        });
        $made = $servers->add('project:3', 'notes', 'https://mcp.example/notes', null);
        $servers->update('project:3', 'notes', McpConnection::ERROR, null, 'refused');
        $servers->update('project:3', 'notes', McpConnection::ERROR, null, 'refused');
        $servers->remove('project:3', 'notes');
        self::assertSame('notes', $made->name);
        self::assertSame(['project:3', 'project:3', 'project:3'], $told, 'the same state again tells nothing');
    }
}
