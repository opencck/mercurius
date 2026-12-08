<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent\Model;

use DomainException;
use OpenCCK\App\Agent\Model\OfferedModel;
use OpenCCK\App\Agent\Model\ProviderRegistry;
use PHPUnit\Framework\TestCase;

/**
 * Providers that come and go: a name is held by one owner, the names of the installation are never taken, and a
 * provider that went off stays known with a reason.
 *
 * spec: brief/models.md#реестр-провайдеров
 */
final class ProviderRegistryTest extends TestCase {
    private static function model(string $id, string $kind = 'image'): OfferedModel {
        return new OfferedModel($id, $kind, '', ['text'], null, []);
    }

    public function testANameIsHeldByOneAgentOwnerAndTheNamesOfTheInstallationByNone(): void {
        $registry = new ProviderRegistry(['openrouter', 'gemini']);

        $registry->add('mcp-gemini-api', ProviderRegistry::MCP, 'owners|gemini-api', 'MCP gemini-api', [self::model('img')]);
        $registry->add('mcp-gemini-api', ProviderRegistry::MCP, 'owners|gemini-api', 'MCP gemini-api', [self::model('img'), self::model('img2')]);

        self::assertNotNull($registry->takenBy('mcp-gemini-api', 'owners|other'));
        self::assertNull($registry->takenBy('mcp-gemini-api', 'owners|gemini-api'), 'the owner puts it in again');
        self::assertNotNull($registry->takenBy('gemini', 'owners|x'), 'a name of the installation is reserved, key or not');
        self::assertNotNull($registry->model('mcp-gemini-api', 'img2'));
        $this->expectException(DomainException::class);
        $registry->add('mcp-gemini-api', ProviderRegistry::MCP, 'owners|other', 'x', []);
    }

    public function testAProviderThatWentOffIsKnownWithItsReasonAndNotCalled(): void {
        $registry = new ProviderRegistry();
        $registry->add('mcp-a', ProviderRegistry::MCP, 'owners|a', 'MCP a', [self::model('m')]);

        $registry->suspend('owners|a', 'выключен владельцем');

        self::assertSame([], $registry->available());
        self::assertFalse($registry->isAvailable('mcp-a'));
        self::assertSame('выключен владельцем', $registry->reason('mcp-a'));
        self::assertNull($registry->client('mcp-a'));
        self::assertArrayHasKey('mcp-a', $registry->all(), 'still known');

        $registry->add('mcp-a', ProviderRegistry::MCP, 'owners|a', 'MCP a', [self::model('m')]);
        self::assertSame(['mcp-a'], $registry->available(), 'back when it is on again');

        $registry->remove('owners|a');
        self::assertSame([], $registry->all());
    }

    public function testSourceOfProvider(): void {
        $registry = new ProviderRegistry();
        $registry->add('peer-north', ProviderRegistry::PEER, 'peer|SHA256:aa', 'north', [self::model('opus', 'chat')]);
        $registry->add('mcp-a', ProviderRegistry::MCP, 'owners|a', 'MCP a', [self::model('m')]);

        self::assertSame(ProviderRegistry::PEER, $registry->source('peer-north'));
        self::assertSame(ProviderRegistry::MCP, $registry->source('mcp-a'));
        self::assertNull($registry->source('openrouter'), 'a provider of the installation is not in the registry');
    }

    /** spec: brief/network.md#принимающая-сторона — after a restart a neighbour is known by its list kept in the base */
    public function testKnownIsNotCalled(): void {
        $registry = new ProviderRegistry();
        $registry->known('peer-north', ProviderRegistry::PEER, 'peer|SHA256:aa', 'north', [self::model('opus', 'chat')], 'no connection');

        self::assertFalse($registry->isAvailable('peer-north'));
        self::assertSame('no connection', $registry->reason('peer-north'));
        self::assertNotNull($registry->model('peer-north', 'opus'));
        self::assertNull($registry->client('peer-north'));
        self::assertSame([], $registry->available());
    }

    /** spec: brief/network.md#цепочки-моделей — a change is told, a put again that changes nothing is not */
    public function testChangesAreToldOnce(): void {
        $registry = new ProviderRegistry();
        $told = [];
        $registry->onChange(static function () use (&$told): void {
            $told[] = 1;
        });
        $registry->add('peer-a', ProviderRegistry::PEER, 'peer:a', 'A', [self::model('m1')]);
        $registry->add('peer-a', ProviderRegistry::PEER, 'peer:a', 'A', [self::model('m1')]);
        self::assertCount(1, $told, 'the same list again is no change');
        $registry->add('peer-a', ProviderRegistry::PEER, 'peer:a', 'A', [self::model('m1'), self::model('m2')]);
        $registry->suspend('peer:a', 'gone');
        $registry->suspend('peer:a', 'gone');
        $registry->remove('peer:a');
        $registry->remove('peer:a');
        self::assertCount(4, $told);
    }
}
