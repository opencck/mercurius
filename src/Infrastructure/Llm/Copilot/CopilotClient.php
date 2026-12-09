<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Llm\Copilot;

use Amp\Cancellation;
use Amp\Http\Client\HttpClient;
use Amp\Http\Client\Request;
use Mercurius\Llm\ChatRequest;
use Mercurius\Llm\ChatResponse;
use Mercurius\Llm\ClientIdentity;
use Mercurius\Llm\Compatible\CompatibleClient;
use Mercurius\Llm\Compatible\Preset;
use Mercurius\Llm\Effort;
use Mercurius\Llm\ErrorKind;
use Mercurius\Llm\LlmClient;
use Mercurius\Llm\LlmException;
use Mercurius\Llm\Message;
use Mercurius\Llm\ModelCatalog\CopilotCatalog;
use Mercurius\Llm\ModelCatalog\ModelInfo;
use Mercurius\Llm\OpenAI\ResponsesClient;
use Mercurius\Llm\MessageRole;
use Mercurius\Llm\StreamEvent;

/**
 * Models of the owner's GitHub Copilot: each request takes the Copilot token and the address of the account, then goes
 * to Chat Completions, or to the Responses API for GPT-5 and later and the mai-code models, with the headers of the
 * editor Copilot wants. The first request of a turn of a person says `x-initiator: user`, the follow-ups after tools say
 * `agent`, as in Hermes.
 *
 * spec: brief/models.md#github-copilot
 *
 * ref: references/hermes-labs-plugins/github-copilot/copilot/credentials.py@9ab596a:L514-L534 (copilot_request_headers)
 *      — the editor, the integration, the intent, the initiator, the version of the API; the user agent of Hermes is
 *      ours here
 * ref: references/hermes-labs-plugins/github-copilot/README.md@9ab596a:L72-L82 — GPT-5+ keeps Responses except
 *      gpt-5-mini, mai-code prefers Responses, other families stay on Chat Completions
 * ref: references/hermes-labs-plugins/github-copilot/copilot/catalog.py@9ab596a:L125-L150
 *      (_copilot_catalog_item_is_text_model) — the chat models of the list
 */
final class CopilotClient implements LlmClient {
    public const API_VERSION = '2026-08-01';

    public function __construct(
        private readonly HttpClient $http,
        private readonly CopilotSubscription $account,
        private readonly string $version,
    ) {}

    public function complete(ChatRequest $request, ?Cancellation $cancellation = null): ChatResponse {
        return $this->client($request, $cancellation)->complete(self::effort($request), $cancellation);
    }

    /** @return \Generator<int, StreamEvent, mixed, void> */
    public function stream(ChatRequest $request, ?Cancellation $cancellation = null): \Generator {
        yield from $this->client($request, $cancellation)->stream(self::effort($request), $cancellation);
    }

    /**
     * The chat models of the account: the window, what they read and whether they call tools; the plan pays, so no
     * price per token.
     *
     * @return list<ModelInfo>
     */
    public function models(?Cancellation $cancellation = null): array {
        ['token' => $token, 'api' => $api] = $this->account->copilotToken($cancellation);
        $request = new Request($api . '/models', 'GET');
        $request->setTransferTimeout(60);
        $request->setHeader('authorization', 'Bearer ' . $token);
        $request->setHeader('accept', 'application/json');
        foreach ([...self::headers(true, false), ...ClientIdentity::headers($this->version)] as $name => $value) {
            $request->setHeader($name, $value);
        }
        try {
            $response = $this->http->request($request, $cancellation);
            $body = $response->getBody()->buffer($cancellation, 8 * 1024 * 1024);
        } catch (\Throwable $e) {
            throw new LlmException(ErrorKind::Network, 'GitHub Copilot is not reachable: ' . (new \ReflectionClass($e))->getShortName());
        }
        if ($response->getStatus() !== 200) {
            throw new LlmException(in_array($response->getStatus(), [401, 403], true) ? ErrorKind::Auth : ErrorKind::Server, sprintf('GitHub Copilot models answered HTTP %d', $response->getStatus()), $response->getStatus());
        }
        try {
            /** @var mixed $data */
            $data = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $data = [];
        }
        return CopilotCatalog::parse(is_array($data) ? $data : []);
    }

    /** Whether the model goes to the Responses API: GPT-5 and later but gpt-5-mini, and the mai-code models. */
    public static function responses(string $model): bool {
        $m = strtolower($model);
        if (str_starts_with($m, 'mai-code')) {
            return true;
        }
        return preg_match('/^gpt-(\d+)/', $m, $v) === 1 && (int) $v[1] >= 5 && !str_starts_with($m, 'gpt-5-mini');
    }

    /**
     * The headers of the editor; the first request of a person's turn is the person's.
     *
     * @return array<non-empty-string, string>
     */
    public static function headers(bool $agent, bool $vision): array {
        return [
            'editor-version' => CopilotSubscription::EDITOR_VERSION,
            'copilot-integration-id' => 'vscode-chat',
            'openai-intent' => 'conversation-edits',
            'x-initiator' => $agent ? 'agent' : 'user',
            'x-github-api-version' => self::API_VERSION,
            ...($vision ? ['copilot-vision-request' => 'true'] : []),
        ];
    }

    private function client(ChatRequest $request, ?Cancellation $cancellation): LlmClient {
        ['token' => $token, 'api' => $api] = $this->account->copilotToken($cancellation);
        $last = $request->messages === [] ? null : $request->messages[array_key_last($request->messages)];
        $vision = array_filter($request->messages, static fn(Message $m): bool => $m->media !== []) !== [];
        $headers = self::headers($last === null || $last->role !== MessageRole::User, $vision);
        if (self::responses($request->model)) {
            return new ResponsesClient($this->http, $token, $api, name: 'GitHub Copilot', headers: [...$headers, ...ClientIdentity::headers($this->version)]);
        }
        return new CompatibleClient($this->http, self::preset($api), $token, $this->version, $api, headers: $headers);
    }

    /** The effort Copilot takes: low, medium or high on the Responses API; nothing on Chat Completions. */
    private static function effort(ChatRequest $request): ChatRequest {
        $effort = $request->reasoningEffort;
        if ($effort === null || !self::responses($request->model)) {
            return $request->withReasoningEffort(null);
        }
        return $request->withReasoningEffort($effort === 'none' ? null : Effort::clamp($effort, ['low', 'medium', 'high']));
    }

    /** @param non-empty-string $api */
    private static function preset(string $api): Preset {
        return new Preset('copilot', 'COPILOT_GITHUB_TOKEN', [$api]);
    }
}
