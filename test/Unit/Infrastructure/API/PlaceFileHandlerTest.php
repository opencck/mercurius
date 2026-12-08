<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\Infrastructure\API;

use Amp\Http\Server\Driver\Client;
use Amp\Http\Server\Request;
use Amp\Http\Server\Router;
use Amp\PHPUnit\AsyncTestCase;
use DateTimeImmutable;
use League\Uri\Http;
use OpenCCK\App\Peer\PeerPlaceAccess;
use OpenCCK\App\Peer\PlaceFiles;
use OpenCCK\Domain\Peer\PlaceFeedEntry;
use OpenCCK\Infrastructure\API\Handler\PlaceFileHandler;
use OpenCCK\Infrastructure\Repository\InMemoryPlaceFeedRepository;

/** spec: brief/network.md#чтение-мест-агентами */
final class PlaceFileHandlerTest extends AsyncTestCase {
    private function request(string $sign): Request {
        $request = new Request($this->createMock(Client::class), 'GET', Http::new('https://agent.example/files/place/' . $sign));
        $request->setAttribute(Router::class, ['sign' => $sign]);
        return $request;
    }

    public function testTheLinkGivesTheFileAndAWrongSignNothing(): void {
        $feed = new InMemoryPlaceFeedRepository();
        $entry = $feed->put(new PlaceFeedEntry(0, 'telegram', '-100', '7', '1', PlaceFeedEntry::BOT, '', '', null, [['kind' => 'video', 'name' => 'клип.mp4', 'mime' => 'video/mp4', 'size' => 4, 'fileId' => '', 'duration' => null, 'width' => null, 'height' => null, 'kept' => true]], new DateTimeImmutable()));
        $feed->keep($entry, 0, 'MP4!');
        $files = new PlaceFiles($feed, static fn(): ?string => null, str_repeat('k', 32), 'https://agent.example', static fn(): int => time());
        $answer = $files->file(new PeerPlaceAccess('-100/7', 't', 'telegram', '-100', '7', null, PeerPlaceAccess::VIA_STREAM), $entry, 0);
        self::assertIsArray($answer);
        $link = $answer['link'] ?? null;
        self::assertIsString($link);
        $sign = substr($link, strlen('https://agent.example/files/place/'));
        $handler = new PlaceFileHandler($files);

        $ok = $handler->handleRequest($this->request($sign));
        self::assertSame(200, $ok->getStatus());
        self::assertSame('video/mp4', $ok->getHeader('content-type'));
        self::assertStringContainsString(rawurlencode('клип.mp4'), (string) $ok->getHeader('content-disposition'));
        self::assertSame('MP4!', $ok->getBody()->read());

        $forged = $handler->handleRequest($this->request('AAAA.' . substr($sign, (int) strpos($sign, '.') + 1)));
        self::assertSame(404, $forged->getStatus());
        self::assertSame('not found', $forged->getBody()->read());
    }
}
