<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Api;

use OpenCCK\App\Api\WebAppProxy;
use PHPUnit\Framework\TestCase;

/**
 * The agent's address opens the web app: a short list of paths goes to the web service, its answer passes with a few
 * headers of its own, and the core adds the security headers.
 *
 * spec: brief/connections.md#веб-приложение
 */
final class WebAppProxyTest extends TestCase {
    /** @var list<array{string, array<string, string>}> */
    private array $asked = [];

    /** @param array{0: int, 1: array<string, string>, 2: string}|null $answer */
    private function proxy(?array $answer = [200, ['content-type' => 'text/html', 'set-cookie' => 'a=b', 'location' => 'https://evil.example', 'etag' => '"x"', 'content-security-policy' => "default-src *"], '<html></html>']): WebAppProxy {
        return new WebAppProxy('https://agent.example', function (string $path, array $headers) use ($answer): ?array {
            $this->asked[] = [$path, $headers];
            return $answer;
        });
    }

    public function testOnlyTheFilesOfTheAppGoToTheService(): void {
        foreach (['/', '/index.html', '/manifest.webmanifest', '/sw.js', '/version.json', '/assets/index-Ab12.js', '/icons/icon-192.png'] as $path) {
            self::assertTrue(WebAppProxy::serves($path), $path);
        }
        foreach (['/api/ws', '/connect/ws', '/mcp/authorize', '/files/place/x.y', '/assets/../.env', '/assets/%2e%2e/x', '/assets/a/b.js', '/assets/.hidden', '//evil.example/x', '/assets/a\\b', '/health'] as $path) {
            self::assertFalse(WebAppProxy::serves($path), $path);
        }
    }

    public function testTheAnswerKeepsOnlyItsOwnHeadersAndGetsTheCoresSecurityHeaders(): void {
        [$status, $headers, $body] = $this->proxy()->get('/', ['if-none-match' => '"x"', 'cookie' => 'secret=1']) ?? [0, [], ''];

        self::assertSame([200, '<html></html>'], [$status, $body]);
        self::assertSame([['/', ['if-none-match' => '"x"']]], $this->asked, 'cookies and other headers do not go to the service');
        self::assertArrayNotHasKey('set-cookie', $headers);
        self::assertArrayNotHasKey('location', $headers);
        self::assertSame('"x"', $headers['etag']);
        self::assertStringContainsString("script-src 'self'", $headers['content-security-policy']);
        self::assertStringContainsString("connect-src 'self' wss://agent.example", $headers['content-security-policy']);
        self::assertStringContainsString("frame-ancestors 'self' https://web.telegram.org", $headers['content-security-policy']);
        self::assertStringNotContainsString('default-src *', $headers['content-security-policy']);
        // spec: brief/client-app.md#файлы-клиентского-приложения — pictures and sound the client fetched are shown from blobs
        self::assertStringContainsString("img-src 'self' data: blob:;", $headers['content-security-policy']);
        self::assertStringContainsString("media-src 'self' blob:;", $headers['content-security-policy']);
        self::assertSame('nosniff', $headers['x-content-type-options']);
        self::assertArrayNotHasKey('x-frame-options', $headers);
        // spec: brief/client-app.md#голос-в-клиентском-приложении — the page may record a voice, nothing more of the device
        self::assertSame('microphone=(self), camera=(self), geolocation=()', $headers['permissions-policy']);
    }

    public function testTheServiceCannotWidenThePermissions(): void {
        [, $headers] = $this->proxy([200, ['content-type' => 'text/html', 'permissions-policy' => 'camera=*'], 'x'])->get('/', []) ?? [0, [], ''];
        self::assertSame('microphone=(self), camera=(self), geolocation=()', $headers['permissions-policy']);
        [, $missing] = $this->proxy()->get('/nope', []) ?? [0, [], ''];
        self::assertSame('microphone=(self), camera=(self), geolocation=()', $missing['permissions-policy']);
    }

    public function testTheServiceWorkerIsNeverCached(): void {
        [, $headers] = $this->proxy([200, ['content-type' => 'text/javascript', 'cache-control' => 'max-age=31536000'], 'x'])->get('/sw.js', []) ?? [0, [], ''];
        self::assertSame('no-cache', $headers['cache-control']);
    }

    public function testARedirectOrAnErrorOfTheServiceIsNotPassedOn(): void {
        self::assertNull($this->proxy([302, ['location' => '/elsewhere'], ''])->get('/', []));
        self::assertNull($this->proxy([500, [], 'boom'])->get('/', []));
        self::assertNull($this->proxy(null)->get('/', []), 'the service is down');
        self::assertSame(404, ($this->proxy([404, [], 'no'])->get('/assets/x.js', []) ?? [0])[0]);
        self::assertSame(304, ($this->proxy([304, ['etag' => '"x"'], ''])->get('/', []) ?? [0])[0]);
    }
}
