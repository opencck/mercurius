<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\API\Handler;

use Amp\Http\Server\Request;
use Amp\Http\Server\RequestHandler;
use Amp\Http\Server\Response;
use Amp\Http\Server\Middleware\Forwarded;
use Amp\Socket\InternetAddress;
use Mercurius\I18n\Lang;
use OpenCCK\App\Mcp\Http\McpOAuth;
use Throwable;

use function Mercurius\I18n\t;

/**
 * The sign-in page of the MCP entrance and its script: GET /mcp/authorize shows the page, POST /mcp/login takes the
 * signature, GET /mcp/login/state tells a waiting page whether the owner let the key in, GET /mcp/login.js is the
 * script. The page runs no script but its own and keeps the key in the browser; only the public key and the
 * signature come here.
 *
 * spec: brief/network.md#как-устроен-вход-mcp
 *
 * @psalm-import-type Step from McpOAuth
 */
final class McpLoginHandler implements RequestHandler {
    public const BODY_MAX = 16384;
    private const CSP = "default-src 'none'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; connect-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'";
    private const ERRORS = ['unknown_client', 'unknown_redirect', 'expired', 'bad_token', 'bad_key', 'bad_signature', 'paused', 'too_large', 'bad_request'];

    public function __construct(private readonly McpOAuth $oauth) {}

    public function handleRequest(Request $request): Response {
        $path = $request->getUri()->getPath();
        if ($path === '/mcp/login.js') {
            return self::respond(200, 'text/javascript; charset=utf-8', (string) file_get_contents(__DIR__ . '/mcp-login/login.js'));
        }
        if ($path === '/mcp/login/state') {
            parse_str($request->getUri()->getQuery(), $query);
            return self::answer($this->oauth->waitState(self::field($query, 'nonce')));
        }
        if ($path === '/mcp/login' && $request->getMethod() === 'POST') {
            return $this->signIn($request);
        }
        parse_str($request->getUri()->getQuery(), $query);
        $start = $this->oauth->authorize($query, self::address($request));
        if ($start['status'] === 'redirect') {
            return new Response(302, ['location' => $start['url'], 'cache-control' => 'no-store', 'referrer-policy' => 'no-referrer'], '');
        }
        if ($start['status'] === 'error') {
            return self::respond(400, 'text/html; charset=utf-8', self::page(self::message($start['error']), null));
        }
        return self::respond(200, 'text/html; charset=utf-8', self::page(t('mcp_login.intro', ['client' => self::clientName($start['client'])]), [
            'nonce' => $start['nonce'],
            'client' => self::field($query, 'client_id'),
            'clientName' => self::clientName($start['client']),
            'base' => $this->oauth->base(),
            'texts' => array_combine(
                array_map(static fn(string $e): string => 'error.' . $e, self::ERRORS),
                array_map(self::message(...), self::ERRORS),
            ) + [
                'wait' => t('mcp_login.wait'),
                'done' => t('mcp_login.done', ['client' => self::clientName($start['client'])]),
                'no_crypto' => t('mcp_login.no_crypto'),
            ],
        ]));
    }

    private function signIn(Request $request): Response {
        try {
            $request->getBody()->increaseSizeLimit(self::BODY_MAX + 1);
            $body = $request->getBody()->buffer(limit: self::BODY_MAX + 1);
        } catch (Throwable) {
            return self::failure('too_large', 413);
        }
        if (strlen($body) > self::BODY_MAX) {
            return self::failure('too_large', 413);
        }
        /** @var mixed $form */
        $form = json_decode($body, true);
        if (!is_array($form)) {
            return self::failure('bad_request');
        }
        return self::answer($this->oauth->signIn(
            self::field($form, 'nonce'),
            self::field($form, 'token'),
            self::field($form, 'key'),
            self::field($form, 'signature'),
            self::field($form, 'name'),
            self::address($request),
        ));
    }

    /** The client behind the trusted proxy, without the port: tries are counted per address. */
    private static function address(Request $request): string {
        if ($request->hasAttribute(Forwarded::class)) {
            /** @var mixed $forwarded */
            $forwarded = $request->getAttribute(Forwarded::class);
            if ($forwarded instanceof Forwarded) {
                return $forwarded->getFor()->getAddress();
            }
        }
        $peer = $request->getClient()->getRemoteAddress();
        return $peer instanceof InternetAddress ? $peer->getAddress() : $peer->toString();
    }

    /** @param Step $state */
    private static function answer(array $state): Response {
        return match ($state['status']) {
            'redirect' => self::json(200, ['redirect' => $state['url']]),
            'wait' => self::json(200, ['wait' => true]),
            default => self::failure($state['error']),
        };
    }

    private static function failure(string $error, int $status = 400): Response {
        return self::json($status, ['error' => $error, 'message' => self::message($error)]);
    }

    /** @param array<string, mixed> $body */
    private static function json(int $status, array $body): Response {
        return self::respond($status, 'application/json', json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    private static function message(string $error): string {
        return t('mcp_login.error.' . (in_array($error, self::ERRORS, true) ? $error : 'bad_request'));
    }

    private static function clientName(string $name): string {
        return $name !== '' ? $name : 'MCP';
    }

    /** @param array<array-key, mixed> $from */
    private static function field(array $from, string $key): string {
        return isset($from[$key]) && is_string($from[$key]) ? $from[$key] : '';
    }

    /** @param array<string, mixed>|null $login the data of the form; null shows only the message */
    private static function page(string $message, ?array $login): string {
        $html = (string) file_get_contents(__DIR__ . '/mcp-login/login.html');
        $e = static fn(string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return strtr($html, [
            '{{lang}}' => $e(Lang::current()->language()),
            '{{title}}' => $e(t('mcp_login.title')),
            '{{message}}' => $e($message),
            '{{form}}' => $login === null ? 'hidden' : '',
            '{{token}}' => $e(t('mcp_login.token')),
            '{{key}}' => $e(t('mcp_login.key')),
            '{{key_new}}' => $e(t('mcp_login.key_new')),
            '{{key_file}}' => $e(t('mcp_login.key_file')),
            '{{key_save}}' => $e(t('mcp_login.key_save')),
            '{{key_save_hint}}' => $e(t('mcp_login.key_save_hint')),
            '{{fingerprint}}' => $e(t('mcp_login.fingerprint')),
            '{{name}}' => $e(t('mcp_login.name')),
            '{{sign_in}}' => $e(t('mcp_login.sign_in')),
            // the data block is JSON, not script: CSP does not run it, and the escapes keep it from closing its tag
            '{{data}}' => $login === null ? '{}' : json_encode($login, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT),
        ]);
    }

    private static function respond(int $status, string $type, string $body): Response {
        return new Response($status, [
            'content-type' => $type,
            'content-security-policy' => self::CSP,
            'x-frame-options' => 'DENY',
            'x-content-type-options' => 'nosniff',
            'referrer-policy' => 'no-referrer',
            'cache-control' => 'no-store',
        ], $body);
    }
}
