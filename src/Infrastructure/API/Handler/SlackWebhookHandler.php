<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\API\Handler;

use Amp\Http\Server\Request;
use Amp\Http\Server\RequestHandler;
use Amp\Http\Server\Response;
use Mercurius\Messenger\Slack\SlackWebhook;

/**
 * POST /slack/events — Slack over HTTP (events, button presses, the slash command): the signature is checked, the
 * request is answered at once and handled after the answer.
 *
 * spec: brief/channels.md#slack-подключение
 */
final class SlackWebhookHandler implements RequestHandler {
    private const MAX_BODY = 1_048_576;

    public function __construct(private readonly SlackWebhook $webhook) {}

    public function handleRequest(Request $request): Response {
        $request->getBody()->increaseSizeLimit(self::MAX_BODY);
        $body = $request->getBody()->buffer();
        [$status, $type, $answer] = $this->webhook->process(
            $request->getHeader(SlackWebhook::SIGNATURE),
            $request->getHeader(SlackWebhook::TIMESTAMP),
            $request->getHeader('content-type') ?? '',
            $body,
        );
        return new Response($status, ['content-type' => $type], $answer);
    }
}
