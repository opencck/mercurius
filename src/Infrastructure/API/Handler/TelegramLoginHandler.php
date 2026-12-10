<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\API\Handler;

use Amp\Http\Server\Request;
use Amp\Http\Server\RequestHandler;
use Amp\Http\Server\Response;
use OpenCCK\App\Api\BotLogin;
use OpenCCK\App\Api\TelegramOidc;

/**
 * The sign-in of the client app through Telegram over HTTP: the link to the bot (`/web/login/start`, `/web/login/poll`)
 * and Telegram OpenID Connect (`/web/telegram/oidc/start`, `/web/telegram/callback`, `/web/telegram/oidc/result`).
 * Bodies are small and read with a cap; answers are never stored by a cache and carry no CORS headers. The cookie of
 * OpenID Connect is HttpOnly, Secure, SameSite=Lax and lives only under /web/telegram.
 *
 * spec: brief/client-app.md#вход-в-клиентское-приложение
 */
final class TelegramLoginHandler implements RequestHandler {
    public const BOT_START = 'bot-start';
    public const BOT_POLL = 'bot-poll';
    public const OIDC_START = 'oidc-start';
    public const OIDC_CALLBACK = 'oidc-callback';
    public const OIDC_RESULT = 'oidc-result';
    private const MAX_BODY = 4096;
    private const COOKIE_ATTRIBUTES = '; Path=/web/telegram; HttpOnly; Secure; SameSite=Lax';

    public function __construct(
        private readonly string $action,
        private readonly ?BotLogin $bot = null,
        private readonly ?TelegramOidc $oidc = null,
    ) {}

    public function handleRequest(Request $request): Response {
        $address = MiniAppHandler::address($request);
        $cookie = $request->getCookie(TelegramOidc::COOKIE)?->getValue();
        if ($this->action === self::OIDC_CALLBACK && $this->oidc !== null) {
            parse_str($request->getUri()->getQuery(), $query);
            [$status, $location] = $this->oidc->callback($query, $cookie, $address);
            $headers = ['cache-control' => 'no-store', 'x-content-type-options' => 'nosniff', 'referrer-policy' => 'no-referrer'];
            if ($location !== null) {
                return new Response($status, $headers + ['location' => $location], '');
            }
            return new Response($status, $headers + ['content-type' => 'text/plain; charset=utf-8'], $status === 429 ? 'too many requests' : 'sign-in link is out of date; start again');
        }
        $body = self::body($request);
        $setCookie = null;
        if ($this->action === self::OIDC_START && $this->oidc !== null) {
            [$status, $answer, $value] = $this->oidc->start($body, $address);
            $setCookie = $value === null ? null : TelegramOidc::COOKIE . '=' . $value . self::COOKIE_ATTRIBUTES . '; Max-Age=' . TelegramOidc::TTL;
        } elseif ($this->action === self::OIDC_RESULT && $this->oidc !== null) {
            [$status, $answer, $taken] = $this->oidc->result($body, $cookie, $address);
            // a taken result ends the sign-in: the cookie has done its work; a refused call leaves it to the real one
            $setCookie = $taken ? TelegramOidc::COOKIE . '=' . self::COOKIE_ATTRIBUTES . '; Max-Age=0' : null;
        } else {
            [$status, $answer] = match (true) {
                $this->action === self::BOT_START && $this->bot !== null => $this->bot->start($body, $address),
                $this->action === self::BOT_POLL && $this->bot !== null => $this->bot->poll($body, $address),
                default => [404, ['error' => 'not_found']],
            };
        }
        $response = new Response($status, [
            'content-type' => 'application/json; charset=utf-8',
            'cache-control' => 'no-store',
            'x-content-type-options' => 'nosniff',
        ], json_encode($answer, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        if ($setCookie !== null) {
            $response->setHeader('set-cookie', $setCookie);
        }
        return $response;
    }

    private static function body(Request $request): string {
        $request->getBody()->increaseSizeLimit(self::MAX_BODY);
        try {
            return $request->getBody()->buffer(limit: self::MAX_BODY);
        } catch (\Throwable) {
            return '';
        }
    }
}
