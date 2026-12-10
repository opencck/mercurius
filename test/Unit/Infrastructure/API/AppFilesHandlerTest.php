<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\Infrastructure\API;

use Amp\Http\Server\Driver\Client;
use Amp\Http\Server\Request;
use Amp\Http\Server\Response;
use Amp\Http\Server\Router;
use Amp\PHPUnit\AsyncTestCase;
use League\Uri\Http;
use Mercurius\Messenger\Websocket\WebsocketMessenger;
use OpenCCK\App\Api\AppFiles;
use OpenCCK\App\Api\AppFileTickets;
use OpenCCK\Infrastructure\API\Handler\AppFilesHandler;
use Psr\Log\NullLogger;

/** spec: brief/client-app.md#файлы-клиентского-приложения — the bytes of the files of the client app over HTTP */
final class AppFilesHandlerTest extends AsyncTestCase {
    private AppFiles $files;
    private AppFileTickets $tickets;
    private WebsocketMessenger $messenger;
    private AppFilesHandler $handler;

    protected function setUp(): void {
        parent::setUp();
        $this->files = new AppFiles();
        $this->tickets = new AppFileTickets();
        $this->messenger = new WebsocketMessenger();
        $this->handler = new AppFilesHandler($this->tickets, $this->files, $this->messenger, new NullLogger());
    }

    /**
     * @param non-empty-string $method
     * @param array<non-empty-string, string> $headers
     */
    private function request(string $method, string $ticket, \Amp\ByteStream\ReadableStream|string $body = '', array $headers = []): Response {
        $request = new Request($this->createMock(Client::class), $method, Http::new('https://agent.example/api/app/files/' . $ticket), $headers, $body);
        $request->setAttribute(Router::class, ['ticket' => $ticket]);
        return $this->handler->handleRequest($request);
    }

    /** @return array{string, string} the id of the upload and its ticket */
    private function uploadTicket(int $size, string $chat = 'ws:c1'): array {
        $id = $this->files->expect(7, $chat, 'отчёт.pdf', 'application/pdf', $size);
        return [$id, $this->tickets->issue(1, 7, $chat, AppFileTickets::UPLOAD, $id)];
    }

    public function testTheBytesOfAnUploadAreKeptForTheMessage(): void {
        [$id, $ticket] = $this->uploadTicket(4);

        $answer = $this->request('PUT', $ticket, '%PDF');

        self::assertSame(204, $answer->getStatus());
        $file = $this->files->claim($id, 7, 'ws:c1');
        self::assertNotNull($file);
        self::assertSame('%PDF', $this->messenger->download($file, 100));
        self::assertSame(404, $this->request('PUT', $ticket, '%PDF')->getStatus(), 'a ticket serves once');
    }

    public function testABodyPastTheDeclaredSizeIsRefused(): void {
        [$id, $ticket] = $this->uploadTicket(4);
        self::assertSame(413, $this->request('PUT', $ticket, new \Amp\ByteStream\ReadableIterableStream(['%PD', 'F-1.7']))->getStatus(), 'a stream without a length is cut off while it is read');
        self::assertNull($this->files->claim($id, 7, 'ws:c1'));

        [, $declared] = $this->uploadTicket(4);
        self::assertSame(413, $this->request('PUT', $declared, '', ['content-length' => '5'])->getStatus(), 'the declared length alone is enough');

        [$short, $shortTicket] = $this->uploadTicket(4);
        self::assertSame(400, $this->request('PUT', $shortTicket, '%P')->getStatus(), 'fewer bytes than announced');
        self::assertNull($this->files->claim($short, 7, 'ws:c1'));
    }

    public function testAWrongSpentOrOtherDirectionTicketIsNotFoundWithoutDetail(): void {
        [, $up] = $this->uploadTicket(4);
        $this->files->keep('ws:c1', 'm1', 'a.txt', null, 'hello');
        $down = $this->tickets->issue(1, 7, 'ws:c1', AppFileTickets::DOWNLOAD, 'm1');

        foreach ([['GET', $up], ['PUT', $down], ['GET', str_repeat('A', 43)], ['GET', 'short']] as [$method, $ticket]) {
            $answer = $this->request($method, $ticket, $method === 'PUT' ? 'data' : '');
            self::assertSame(404, $answer->getStatus());
            self::assertSame('', $answer->getBody()->read() ?? '');
        }
    }

    public function testADownloadHasTheTypeTheServerFoundAndIsAnAttachment(): void {
        $png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', true);
        $this->files->keep('ws:c1', 'm1', 'кот "1".png', 'text/html', $png);
        $this->files->keep('ws:c1', 'm2', 'page.html', 'image/png', '<html><script>alert(1)</script></html>');

        $image = $this->request('GET', $this->tickets->issue(1, 7, 'ws:c1', AppFileTickets::DOWNLOAD, 'm1'));
        self::assertSame(200, $image->getStatus());
        self::assertSame('image/png', $image->getHeader('content-type'), 'the server finds the type, not the client');
        self::assertSame("attachment; filename*=UTF-8''" . rawurlencode('кот "1".png'), $image->getHeader('content-disposition'));
        self::assertSame('nosniff', $image->getHeader('x-content-type-options'));
        self::assertSame('no-store', $image->getHeader('cache-control'));
        self::assertSame($png, $image->getBody()->read());

        $page = $this->request('GET', $this->tickets->issue(1, 7, 'ws:c1', AppFileTickets::DOWNLOAD, 'm2'));
        self::assertSame('application/octet-stream', $page->getHeader('content-type'), 'a page is never served as one');
    }

    public function testAFileNoLongerKeptIsNotFound(): void {
        $ticket = $this->tickets->issue(1, 7, 'ws:c1', AppFileTickets::DOWNLOAD, 'gone');

        self::assertSame(404, $this->request('GET', $ticket)->getStatus());
    }
}
