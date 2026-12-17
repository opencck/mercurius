<?php

declare(strict_types=1);

namespace OpenCCK\App\Api;

use Closure;

/**
 * The web app on the agent's own address: the files of the app go to the web service, nothing else does. Only a
 * strict list of paths is forwarded, to the fixed address of the service; only its own few headers come back, and the
 * security headers are the core's — whatever the service sends (plan Б54, Б58, Б61, Б65).
 *
 * spec: brief/connections.md#веб-приложение
 */
final class WebAppProxy {
    /** headers of the service's answer that pass */
    private const PASS = ['content-type', 'content-length', 'etag', 'last-modified', 'cache-control'];
    /** headers of the request that go to the service */
    private const ASK = ['if-none-match', 'if-modified-since'];

    private readonly string $policy;

    /**
     * @param string $appUrl the agent's public address: the page connects to its WebSocket entrances
     * @param Closure(string, array<string, string>): (array{0: int, 1: array<string, string>, 2: string}|null) $fetch asks the service; null — it does not answer
     */
    public function __construct(string $appUrl, private readonly Closure $fetch) {
        $host = parse_url($appUrl, PHP_URL_HOST);
        $port = parse_url($appUrl, PHP_URL_PORT);
        $ws = (parse_url($appUrl, PHP_URL_SCHEME) === 'http' ? 'ws://' : 'wss://') . (is_string($host) ? $host : '') . (is_int($port) ? ':' . $port : '');
        $this->policy = implode('; ', [
            "default-src 'self'",
            "script-src 'self'",
            "style-src 'self' 'unsafe-inline'",
            // spec: brief/client-app.md#файлы-клиентского-приложения — pictures and sound the page fetched with a ticket
            //       are shown from blobs; nothing else is widened
            "img-src 'self' data: blob:",
            "media-src 'self' blob:",
            "font-src 'self'",
            "connect-src 'self' " . $ws,
            "manifest-src 'self'",
            "worker-src 'self'",
            "object-src 'none'",
            "base-uri 'none'",
            "form-action 'none'",
            // the Mini App opens in a frame of Telegram Web; nothing else may frame the page
            "frame-ancestors 'self' https://web.telegram.org",
        ]);
    }

    /** Whether a path is a file of the app: the page, its manifest and service worker, assets. */
    public static function serves(string $path): bool {
        return preg_match('~^/(index\.html|manifest\.webmanifest|sw\.js|favicon\.ico|version\.json)?$~', $path) === 1
            || preg_match('~^/(assets|icons)/[A-Za-z0-9][A-Za-z0-9_-]*(\.[A-Za-z0-9_-]+)*$~', $path) === 1;
    }

    /**
     * The answer for a file of the app; null — the service does not answer (the caller falls back).
     *
     * @param array<string, string> $requestHeaders lower-case names
     * @return array{0: int, 1: array<string, string>, 2: string}|null
     */
    public function get(string $path, array $requestHeaders): ?array {
        if (!self::serves($path)) {
            return [404, $this->secure(['content-type' => 'text/plain; charset=utf-8']), 'not found'];
        }
        $ask = array_intersect_key($requestHeaders, array_flip(self::ASK));
        $answer = ($this->fetch)($path, $ask);
        if ($answer === null || !in_array($answer[0], [200, 304, 404], true)) {
            return null;
        }
        [$status, $headers, $body] = $answer;
        $pass = [];
        foreach ($headers as $name => $value) {
            $name = strtolower($name);
            if (in_array($name, self::PASS, true)) {
                $pass[$name] = $value;
            }
        }
        if ($path === '/sw.js') {
            // a new service worker reaches the browser at once, and a broken one can be replaced (plan Б59)
            $pass['cache-control'] = 'no-cache';
        }
        return [$status, $this->secure($pass), $body];
    }

    /**
     * @param array<string, string> $headers
     * @return array<string, string>
     */
    private function secure(array $headers): array {
        return $headers + [
            'content-security-policy' => $this->policy,
            'x-content-type-options' => 'nosniff',
            'referrer-policy' => 'no-referrer',
            // spec: brief/client-app.md#голос-в-клиентском-приложении — the page records a voice; no frame gets the microphone
            // spec: brief/client-app.md#фото-и-видео-с-камеры — the page takes a photo or a video, no frame gets the camera;
            //       the place of the device stays closed
            'permissions-policy' => 'microphone=(self), camera=(self), geolocation=()',
        ];
    }
}
