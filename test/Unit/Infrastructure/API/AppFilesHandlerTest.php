<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\Infrastructure\API;

use Amp\ByteStream\ReadableIterableStream;
use Amp\ByteStream\ReadableStream;
use Amp\DeferredFuture;
use Amp\Http\Server\Driver\Client;
use Amp\Http\Server\Request;
use Amp\Http\Server\Response;
use Amp\Http\Server\Router;
use Amp\PHPUnit\AsyncTestCase;
use League\Uri\Http;
use Mercurius\Messenger\Websocket\WebsocketMessenger;
use OpenCCK\App\Api\AppChats;
use OpenCCK\App\Api\AppFiles;
use OpenCCK\App\Api\AppFileTickets;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Infrastructure\API\Handler\AppFilesHandler;
use OpenCCK\Test\Support\InMemoryAppChatRepository;
use OpenCCK\Test\Support\InMemoryGroupRepository;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use OpenCCK\Test\Support\InMemoryProjectRepository;
use Psr\Log\NullLogger;

use function Amp\async;
use function Amp\delay;

/** spec: brief/client-app.md#файлы-клиентского-приложения — the bytes of the files of the client app over HTTP */
final class AppFilesHandlerTest extends AsyncTestCase {
    private InMemoryMemberRepository $members;
    private Member $vera;
    private Member $roman;
    private string $chat;
    private AppFiles $files;
    private AppFileTickets $tickets;
    private WebsocketMessenger $messenger;
    private AppFilesHandler $handler;
    private float $now = 1000.0;

    protected function setUp(): void {
        parent::setUp();
        $this->members = new InMemoryMemberRepository();
        $this->members->ensureAgentOwner('telegram', '42', 'Owner');
        $this->vera = $this->person('78', 'Vera');
        $this->roman = $this->person('77', 'Roman');
        $this->chat = 'ws:p' . $this->vera->id;
        $this->files = new AppFiles();
        $this->tickets = new AppFileTickets(fn(): float => $this->now);
        $this->messenger = new WebsocketMessenger();
        $this->handler = $this->handler();
    }

    private function person(string $id, string $name): Member {
        $m = $this->members->createVisitor('telegram', $id, $name);
        return $this->members->decideVisitor($m->id, Role::user(), MemberStatus::Active) ?? $m;
    }

    private function handler(int $inFlight = AppFilesHandler::IN_FLIGHT_MAX, float $timeout = AppFilesHandler::READ_TIMEOUT): AppFilesHandler {
        $chats = new AppChats(new InMemoryAppChatRepository(), new InMemoryProjectRepository(), new InMemoryGroupRepository(), $this->members, new NullLogger());
        return new AppFilesHandler($this->tickets, $this->files, $this->messenger, $chats, $this->members, new NullLogger(), $inFlight, $timeout, fn(): float => $this->now);
    }

    /**
     * @param non-empty-string $method
     * @param array<non-empty-string, string> $headers
     */
    private function request(string $method, string $ticket, ReadableStream|string $body = '', array $headers = [], ?AppFilesHandler $handler = null): Response {
        $request = new Request($this->createMock(Client::class), $method, Http::new('https://agent.example/api/app/files/' . $ticket), $headers, $body);
        $request->setAttribute(Router::class, ['ticket' => $ticket]);
        return ($handler ?? $this->handler)->handleRequest($request);
    }

    /** @return array{string, string} the id of the upload and its ticket */
    private function uploadTicket(int $size, ?Member $by = null): array {
        $by ??= $this->vera;
        // each into the personal chat of the member, where they write
        $chat = 'ws:p' . $by->id;
        $id = $this->files->expect($by->id, $chat, 'отчёт.pdf', 'application/pdf', $size);
        self::assertNotNull($id);
        return [$id, $this->tickets->issue(1, $by->id, $chat, AppFileTickets::UPLOAD, $id)];
    }

    private function downloadTicket(string $file, ?Member $by = null): string {
        return $this->tickets->issue(1, ($by ?? $this->vera)->id, $this->chat, AppFileTickets::DOWNLOAD, $file);
    }

    /**
     * A PUT that runs on while the test goes on.
     *
     * @return \Amp\Future<Response>
     */
    private function later(string $ticket, ReadableStream $body, ?AppFilesHandler $handler = null): \Amp\Future {
        return async(fn(): Response => $this->request('PUT', $ticket, $body, [], $handler));
    }

    /**
     * A body that gives its first part and then waits for the gate.
     *
     * @param DeferredFuture<mixed> $gate
     */
    private static function held(DeferredFuture $gate, string $first = 'ab', string $rest = 'cd'): ReadableIterableStream {
        return new ReadableIterableStream((static function () use ($gate, $first, $rest): \Generator {
            yield $first;
            $gate->getFuture()->await();
            yield $rest;
        })());
    }

    /** spec: brief/client-app.md#протокол-обозревателя */
    public function testAFileOfTheExplorerIsPassedOnByTheRightsOfNow(): void {
        $sandbox = new \OpenCCK\Test\Support\FakeSandbox();
        $sandbox->files[7] = ['src/страница.html' => '<script>alert(1)</script>'];
        $sees = true;
        $explorer = new \OpenCCK\App\Api\FileExplorer(
            $sandbox,
            static function () use (&$sees): bool {
                return $sees;
            },
            static fn(): bool => false,
            static fn(): array => [7, new \OpenCCK\Domain\Agent\SandboxLimits(100, 10, 5, 1000, 1)],
            new NullLogger(),
        );
        $chats = new AppChats(new InMemoryAppChatRepository(), new InMemoryProjectRepository(), new InMemoryGroupRepository(), $this->members, new NullLogger());
        $handler = new AppFilesHandler($this->tickets, $this->files, $this->messenger, $chats, $this->members, new NullLogger(), clock: fn(): float => $this->now, explorer: $explorer);
        $issue = fn(string $path): string => $this->tickets->issue(1, $this->vera->id, 'sandbox:member:7', AppFileTickets::SOURCE, $path);

        $ticket = $issue('src/страница.html');
        $answer = $this->request('GET', $ticket, handler: $handler);
        self::assertSame([200, '25', '<script>alert(1)</script>'], [$answer->getStatus(), $answer->getHeader('content-length'), \Amp\ByteStream\buffer($answer->getBody())]);
        self::assertSame(['sandbox', 'nosniff'], [$answer->getHeader('content-security-policy'), $answer->getHeader('x-content-type-options')]);
        self::assertStringStartsWith('attachment', (string) $answer->getHeader('content-disposition'));
        self::assertNotSame('text/html', $answer->getHeader('content-type'));
        self::assertSame(404, $this->request('GET', $ticket, handler: $handler)->getStatus(), 'once');
        self::assertSame(404, $this->request('GET', $issue('.env'), handler: $handler)->getStatus(), 'a secret of another keeper');
        self::assertSame(404, $this->request('GET', $issue('src/страница.html'))->getStatus(), 'no explorer — no file');
        self::assertSame(404, $this->request('PUT', $issue('src/страница.html'), 'x', handler: $handler)->getStatus());
        $sees = false;
        self::assertSame(404, $this->request('GET', $issue('src/страница.html'), handler: $handler)->getStatus());
    }

    /** spec: brief/internet.md#окна-страницы-и-браузера */
    public function testFilesOfABrowserTabGoThroughByTheRightsOfNow(): void {
        $http = new \OpenCCK\Test\Support\FakeHttpClient([
            'http://browser:3000/tabs/file?profile=p' . $this->vera->id . '%2Fmain&id=a1b2c3&who=Vera&ask=q1&name=cv.html&more=0' => [200, ['content-type' => 'application/json'], '{"ok":true}'],
            'http://browser:3000/tabs/saved' => [200, ['x-file-name' => 'a.html'], '<script>alert(1)</script>'],
        ]);
        $browser = new \OpenCCK\Infrastructure\Browser\BrowserClient(new \Amp\Http\Client\HttpClient($http, []), 'http://browser:3000', 'token-token-token');
        $may = true;
        $tabs = new \OpenCCK\App\Api\AppBrowserTabs($browser, static fn(): bool => true, static function () use (&$may): bool {
            return $may;
        }, static fn(): ?int => null);
        $control = new \OpenCCK\App\Api\AppBrowserControl($browser, $tabs, new NullLogger());
        $this->handler->useBrowser($control);
        $context = 'member:' . $this->vera->id;
        $at = new \OpenCCK\App\Api\TabAddress($context, 'main', 'a1b2c3');
        $in = fn(string $ask, int $size = 3): string => $this->tickets->issue(1, $this->vera->id, $context, AppFileTickets::TAB_IN, $control->announce($this->vera, $at, $ask, 'cv.html', $size, false));

        $ticket = $in('q1');
        self::assertSame(204, $this->request('PUT', $ticket, 'abc')->getStatus());
        self::assertSame('abc', $http->bodies[0]);
        self::assertSame(404, $this->request('PUT', $ticket, 'abc')->getStatus(), 'once');
        self::assertSame(409, $this->request('PUT', $in('q2'), 'abc')->getStatus(), 'the page waits no more');
        self::assertSame(413, $this->request('PUT', $in('q1'), 'abcd', ['content-length' => '4'])->getStatus());
        self::assertSame(404, $this->request('GET', $in('q1'))->getStatus(), 'of the other direction');

        $out = fn(): string => $this->tickets->issue(1, $this->vera->id, $context, AppFileTickets::TAB_OUT, $control->saved($this->vera, $at, 'b0'));
        $answer = $this->request('GET', $out());
        self::assertSame(204, $this->handler->given($in('q1'), 'abc'), 'a peer gives it over its connection');
        self::assertSame(413, $this->handler->given($in('q1'), 'abcd'));
        self::assertSame('<script>alert(1)</script>', $this->handler->taken($out(), 100)['bytes'] ?? null);
        self::assertSame([200, '<script>alert(1)</script>'], [$answer->getStatus(), \Amp\ByteStream\buffer($answer->getBody())]);
        self::assertNotSame('text/html', $answer->getHeader('content-type'));
        self::assertStringStartsWith('attachment', (string) $answer->getHeader('content-disposition'));
        [$upload, $download, $peer] = [$in('q1'), $out(), $in('q1')];
        $may = false;
        self::assertSame(404, $this->handler->given($peer, 'abc'));
        self::assertSame([404, 404], [$this->request('PUT', $upload, 'abc')->getStatus(), $this->request('GET', $download)->getStatus()], 'the right was taken away meanwhile');
    }

    /** spec: brief/client-app.md#видео-в-чате */
    public function testAPlayerReadsAFileByPartsWithOneTicket(): void {
        $this->files->keep($this->chat, 'm1', 'a.mp4', null, '0123456789');
        $ticket = $this->tickets->issue(1, $this->vera->id, $this->chat, AppFileTickets::STREAM, 'm1');
        $ask = function (?string $range) use ($ticket): array {
            $answer = $this->request('GET', $ticket, headers: $range === null ? [] : ['range' => $range]);
            return [$answer->getStatus(), $answer->getHeader('content-range'), $answer->getHeader('content-length'), \Amp\ByteStream\buffer($answer->getBody())];
        };
        self::assertSame([200, null, '10', '0123456789'], $ask(null));
        self::assertSame([206, 'bytes 0-9/10', '10', '0123456789'], $ask('bytes=0-'));
        self::assertSame([206, 'bytes 2-4/10', '3', '234'], $ask('bytes=2-4'));
        self::assertSame([206, 'bytes 7-9/10', '3', '789'], $ask('bytes=-3'));
        self::assertSame([206, 'bytes 8-9/10', '2', '89'], $ask('bytes=8-99999'));
        self::assertSame([200, null, '10', '0123456789'], $ask('bytes=0-1,4-5'), 'several ranges: the whole file');
        self::assertSame([416, 'bytes */10', null, ''], $ask('bytes=10-'));
        self::assertSame('bytes', $this->request('GET', $ticket)->getHeader('accept-ranges'));

        $this->now += (float) AppFileTickets::STREAM_TTL + 1.0;
        self::assertSame(404, $ask('bytes=0-')[0]);
        $once = $this->downloadTicket('m1');
        self::assertSame([200, 404], [$this->request('GET', $once)->getStatus(), $this->request('GET', $once)->getStatus()], 'a ticket to save serves once');
    }

    /** spec: brief/client-app.md#большие-файлы-чатов */
    public function testABigUploadGoesToTheDiskAndBecomesAFileOfTheChat(): void {
        $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'shelf-' . bin2hex(random_bytes(6));
        $shelf = new \OpenCCK\App\Api\FileShelf($root, 100_000_000, new NullLogger(), static fn(): ?float => null);
        $this->files = new AppFiles(shelf: $shelf);
        $handler = $this->handler();
        $size = WebsocketMessenger::UPLOAD_MAX + 3;
        $body = static fn(int $bytes): ReadableIterableStream => new ReadableIterableStream((static function () use ($bytes): \Generator {
            for ($left = $bytes; $left > 0; $left -= 1_000_000) {
                yield str_repeat('v', min($left, 1_000_000));
            }
        })());
        try {
            [, $short] = $this->uploadTicket($size);
            self::assertSame(400, $this->request('PUT', $short, $body($size - 5), handler: $handler)->getStatus());
            [, $long] = $this->uploadTicket($size);
            self::assertSame(413, $this->request('PUT', $long, $body($size + 5), handler: $handler)->getStatus());
            self::assertSame([], glob($root . '/parts/*'), 'nothing is left of what did not come whole');

            [$id, $ticket] = $this->uploadTicket($size);
            self::assertSame(204, $this->request('PUT', $ticket, $body($size), handler: $handler)->getStatus());
            $file = $this->files->claim($id, $this->vera->id, $this->chat);
            self::assertNotNull($file);
            self::assertNull($this->files->claim($id, $this->roman->id, $this->chat));
            $message = $this->messenger->receive($this->chat, 'p' . $this->vera->id, null, (string) json_encode(['type' => 'message', 'files' => [['file_id' => $file]]]));
            self::assertInstanceOf(\Mercurius\Messenger\IncomingMessage::class, $message);
            self::assertSame($size, $message->attachments[0]->size ?? null);
            $this->files->settle($file, $this->chat);

            $stream = $this->tickets->issue(1, $this->vera->id, $this->chat, AppFileTickets::STREAM, $file);
            $part = $this->request('GET', $stream, headers: ['range' => 'bytes=' . ($size - 2) . '-'], handler: $handler);
            self::assertSame([206, 'vv'], [$part->getStatus(), \Amp\ByteStream\buffer($part->getBody())]);
        } finally {
            $shelf->forgetChat($this->chat);
            foreach (['parts', sha1(\OpenCCK\App\Api\FileShelf::UPLOAD)] as $dir) {
                @rmdir($root . '/' . $dir);
            }
            @rmdir($root);
        }
    }

    /** spec: brief/client-app.md#большие-файлы-чатов */
    public function testABigFileGoesFromTheDiskAsAStreamWithItsTypeNameAndSize(): void {
        $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'shelf-' . bin2hex(random_bytes(6));
        $shelf = new \OpenCCK\App\Api\FileShelf($root, 1_000_000, new NullLogger(), static fn(): ?float => null);
        $bytes = "\x00\x00\x00\x20ftypisom\x00\x00\x02\x00isomiso2avc1mp41" . str_repeat('v', 200_000);
        file_put_contents($root . '.src', $bytes);
        try {
            self::assertTrue($shelf->keep($this->chat, 'm1', 'серия.mp4', $root . '.src'));
            $this->files = new AppFiles(shelf: $shelf);
            $handler = $this->handler();

            $answer = $this->request('GET', $this->downloadTicket('m1'), handler: $handler);
            self::assertSame(200, $answer->getStatus());
            self::assertSame(['video/mp4', (string) strlen($bytes), "attachment; filename*=UTF-8''" . rawurlencode('серия.mp4'), 'sandbox'],
                array_map($answer->getHeader(...), ['content-type', 'content-length', 'content-disposition', 'content-security-policy']));
            self::assertSame($bytes, \Amp\ByteStream\buffer($answer->getBody()));
            self::assertSame(404, $this->request('GET', $this->downloadTicket('m1', $this->roman), handler: $handler)->getStatus(), 'of a chat one does not read');

            $this->files->recorded($this->chat, ['type' => 'delete', 'id' => 'm1']);
            self::assertSame(404, $this->request('GET', $this->downloadTicket('m1'), handler: $handler)->getStatus());
        } finally {
            unlink($root . '.src');
            $shelf->forgetChat($this->chat);
            @rmdir($root);
        }
    }

    public function testTheBytesOfAnUploadAreKeptForTheMessageOfItsMember(): void {
        [$id, $ticket] = $this->uploadTicket(4);

        $answer = $this->request('PUT', $ticket, '%PDF');

        self::assertSame(204, $answer->getStatus());
        $file = $this->files->claim($id, $this->vera->id, $this->chat);
        self::assertNotNull($file);
        $message = $this->messenger->receive($this->chat, 'p' . $this->vera->id, null, (string) json_encode(['type' => 'message', 'files' => [['file_id' => $file]]]));
        self::assertSame('%PDF', $this->messenger->download($file, 100), 'the upload is the member\'s own: ' . $message::class);
        self::assertSame(404, $this->request('PUT', $ticket, '%PDF')->getStatus(), 'a ticket serves once');
    }

    public function testABodyPastTheDeclaredSizeIsRefused(): void {
        [$id, $ticket] = $this->uploadTicket(4);
        self::assertSame(413, $this->request('PUT', $ticket, new ReadableIterableStream(['%PD', 'F-1.7']))->getStatus(), 'a stream without a length is cut off while it is read');
        self::assertNull($this->files->claim($id, $this->vera->id, $this->chat));

        [, $declared] = $this->uploadTicket(4);
        self::assertSame(413, $this->request('PUT', $declared, '', ['content-length' => '5'])->getStatus(), 'the declared length alone is enough');

        [$short, $shortTicket] = $this->uploadTicket(4);
        self::assertSame(400, $this->request('PUT', $shortTicket, '%P')->getStatus(), 'fewer bytes than announced');
        self::assertNull($this->files->claim($short, $this->vera->id, $this->chat));
    }

    public function testUploadsInFlightAreBoundedInBytes(): void {
        $handler = $this->handler(inFlight: 6);
        [, $first] = $this->uploadTicket(4);
        [, $second] = $this->uploadTicket(4, $this->roman);
        $gate = new DeferredFuture();

        $pending = $this->later($first, self::held($gate), $handler);
        delay(0.01);
        self::assertSame(503, $this->request('PUT', $second, 'abcd', [], $handler)->getStatus(), 'past the bytes of all uploads in flight');
        $gate->complete();
        self::assertSame(204, $pending->await()->getStatus());

        [, $third] = $this->uploadTicket(4, $this->roman);
        self::assertSame(204, $this->request('PUT', $third, 'abcd', [], $handler)->getStatus(), 'the reserve is given back');
    }

    public function testAMemberHasAtMostThreeUploadsAtOnce(): void {
        $gate = new DeferredFuture();
        $pending = [];
        for ($i = 0; $i < AppFilesHandler::PER_MEMBER; $i++) {
            [, $ticket] = $this->uploadTicket(4);
            $pending[] = $this->later($ticket, self::held($gate));
        }
        delay(0.01);
        [, $fourth] = $this->uploadTicket(4);
        self::assertSame(429, $this->request('PUT', $fourth, 'abcd')->getStatus());
        [, $other] = $this->uploadTicket(4, $this->roman);
        self::assertSame(204, $this->request('PUT', $other, 'abcd')->getStatus(), 'another member is not held up');
        $gate->complete();
        foreach ($pending as $future) {
            self::assertSame(204, $future->await()->getStatus());
        }
    }

    public function testABodyThatStallsIsCutOffByTheDeadline(): void {
        [$id, $ticket] = $this->uploadTicket(4);
        $gate = new DeferredFuture();

        $handler = $this->handler(timeout: 0.05);
        $answer = $this->later($ticket, self::held($gate), $handler);
        // the timer of a deadline does not keep the loop alive by itself; a server does
        delay(0.1);
        self::assertSame(408, $answer->await()->getStatus());
        self::assertNull($this->files->claim($id, $this->vera->id, $this->chat));
        $gate->complete();
    }

    public function testAnUploadWhoseTicketEndedWhileReadingIsGone(): void {
        [$id, $ticket] = $this->uploadTicket(4);
        $body = new ReadableIterableStream((function (): \Generator {
            yield 'ab';
            $this->now += (float) AppFileTickets::TTL + 1.0;
            yield 'cd';
        })());

        self::assertSame(410, $this->request('PUT', $ticket, $body)->getStatus());
        self::assertNull($this->files->claim($id, $this->vera->id, $this->chat), 'its bytes are dropped');
    }

    public function testRightsAreCheckedAgainWhenATicketIsUsed(): void {
        $upload = $this->files->expect($this->roman->id, $this->chat, 'a.txt', null, 4);
        self::assertNotNull($upload);
        $up = $this->tickets->issue(1, $this->roman->id, $this->chat, AppFileTickets::UPLOAD, $upload);
        $this->files->keep($this->chat, 'm1', 'a.txt', null, 'hello');
        $down = $this->downloadTicket('m1', $this->roman);

        self::assertSame(404, $this->request('PUT', $up, 'abcd')->getStatus(), 'Roman does not write in the chat of Vera');
        self::assertSame(404, $this->request('GET', $down)->getStatus(), 'nor reads it');

        $ticket = $this->downloadTicket('m1');
        $this->members->setRole($this->vera->id, Role::user(), MemberStatus::Rejected);
        self::assertSame(404, $this->request('GET', $ticket)->getStatus(), 'a member no longer active');
    }

    public function testAWrongSpentOrOtherDirectionTicketIsNotFoundWithoutDetail(): void {
        [, $up] = $this->uploadTicket(4);
        $this->files->keep($this->chat, 'm1', 'a.txt', null, 'hello');
        $down = $this->downloadTicket('m1');

        foreach ([['GET', $up], ['PUT', $down], ['GET', str_repeat('A', 43)], ['GET', 'short']] as [$method, $ticket]) {
            $answer = $this->request($method, $ticket, $method === 'PUT' ? 'data' : '');
            self::assertSame(404, $answer->getStatus());
            self::assertSame('', $answer->getBody()->read() ?? '');
        }
    }

    public function testADownloadHasTheTypeTheServerFoundAndIsASandboxedAttachment(): void {
        $png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', true);
        $this->files->keep($this->chat, 'm1', 'кот "1".png', 'text/html', $png);
        $this->files->keep($this->chat, 'm2', 'page.html', 'image/png', '<html><script>alert(1)</script></html>');
        $this->files->keep($this->chat, 'm3', 'notes.txt', null, "plain words\n");

        $image = $this->request('GET', $this->downloadTicket('m1'));
        self::assertSame(200, $image->getStatus());
        self::assertSame('image/png', $image->getHeader('content-type'), 'the server finds the type, not the client');
        self::assertSame("attachment; filename*=UTF-8''" . rawurlencode('кот "1".png'), $image->getHeader('content-disposition'));
        self::assertSame('nosniff', $image->getHeader('x-content-type-options'));
        self::assertSame('no-store', $image->getHeader('cache-control'));
        self::assertSame('sandbox', $image->getHeader('content-security-policy'));
        self::assertSame($png, $image->getBody()->read());

        $page = $this->request('GET', $this->downloadTicket('m2'));
        self::assertSame('application/octet-stream', $page->getHeader('content-type'), 'a page is never served as one');
        self::assertSame('text/plain; charset=utf-8', $this->request('GET', $this->downloadTicket('m3'))->getHeader('content-type'));
    }

    /** spec: brief/network.md#управление-по-a2a — a peer takes and gives files over its connection by the same tickets */
    public function testAPeerTakesAFileWholeOnceAndWithinTheBound(): void {
        $this->files->keep($this->chat, 'm3', 'заметка.txt', null, "plain words\n");
        $ticket = $this->downloadTicket('m3');

        self::assertSame(['name' => 'заметка.txt', 'mediaType' => 'text/plain', 'bytes' => "plain words\n"], $this->handler->taken($ticket, 100));
        self::assertNull($this->handler->taken($ticket, 100), 'a ticket is spent once');
        self::assertNull($this->handler->taken($this->downloadTicket('m3'), 5), 'bigger than the bound');
        self::assertNull($this->handler->taken($this->downloadTicket('m3', $this->roman), 100), 'of a chat one does not read');
        self::assertSame(404, $this->handler->given($this->downloadTicket('m3'), 'x'), 'a ticket to read is not one to write');
    }

    public function testAFileNoLongerKeptIsNotFound(): void {
        self::assertSame(404, $this->request('GET', $this->downloadTicket('gone'))->getStatus());
    }
}
