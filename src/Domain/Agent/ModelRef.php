<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Agent;

use InvalidArgumentException;
use Mercurius\Llm\Provider\Providers;
use Stringable;

/**
 * A model of some provider: "openrouter:z-ai/glm-5.3-flash", "anthropic:claude-opus-5". An id without a provider prefix
 * is an OpenRouter id, as everything stored before providers were introduced. The name of a provider other agents use
 * (Hermes, models.dev) becomes ours: "chatgpt:gpt-5.5" is "codex:gpt-5.5".
 *
 * spec: brief/agent-loop.md#модели — a model is a pair of provider and id
 * spec: brief/models.md#имена-провайдеров — the names, the aliases
 */
final class ModelRef implements Stringable {
    public const OPENROUTER = 'openrouter';
    /** The OpenAI API by a key, through the Responses API. */
    public const OPENAI = 'openai';
    public const ANTHROPIC = 'anthropic';
    public const BEDROCK = 'bedrock';
    /** The Gemini API by a key of Google AI Studio. */
    public const GEMINI = 'gemini';
    /** Gemini in Google Cloud (Gemini Enterprise Agent Platform, formerly Vertex AI) by a service account. */
    public const VERTEX = 'vertex';
    /** Kimi models of the Kimi Platform by a key, paid by the token. */
    public const MOONSHOT = 'moonshot';
    /** the owner's Kimi Code subscription by a key of its console: paid by the plan, not by the token */
    public const KIMI = 'kimi';
    /** the owner's ChatGPT subscription through the Codex backend (sign-in by /codex login, not a key) */
    public const CODEX = 'codex';
    /** the owner's Claude subscription through the module claude-code (sign-in by /claude login, not a key) */
    public const CLAUDE = 'claude';
    /** the owner's Google Antigravity plan through the module antigravity (sign-in by /antigravity login, not a key) */
    public const ANTIGRAVITY = 'antigravity';
    /** Grok of xAI by a key, through the Responses API. */
    public const XAI = 'xai';
    /** the owner's SuperGrok subscription (sign-in by /grok login, not a key) */
    public const GROK = 'grok';
    /** the owner's MiniMax Coding Plan (sign-in by /minimax login, not a key) */
    public const MINIMAX_PLAN = 'minimax-coding-plan';
    /** the owner's GitHub Copilot (sign-in by /copilot login, or a GitHub token in COPILOT_GITHUB_TOKEN) */
    public const COPILOT = 'copilot';
    /** Kilo Code: by a key in KILOCODE_API_KEY or, without it, by /kilo login */
    public const KILOCODE = 'kilocode';
    /** MiniMax by a key, through the Messages API. */
    public const MINIMAX = 'minimax';
    /** The TokenPlan of Tencent by a key, through the Messages API: a plan. */
    public const TENCENT_TOKENPLAN = 'tencent-tokenplan';
    /**
     * providers of a subscription or a plan: paid ahead, no price per token; windows and quotas instead. The plans by a
     * key of the Hermes list are here too.
     */
    public const SUBSCRIPTIONS = [
        self::CODEX, self::CLAUDE, self::ANTIGRAVITY, self::KIMI, self::GROK, self::MINIMAX_PLAN, self::COPILOT,
        'zai-coding-plan', 'alibaba-coding-plan', 'alibaba-token-plan', 'stepfun-plan', self::TENCENT_TOKENPLAN,
    ];

    public readonly string $provider;

    public function __construct(
        string $provider,
        public readonly string $model,
    ) {
        $provider = Providers::canonical($provider) ?? $provider;
        if (preg_match('/^[a-z0-9_-]+$/', $provider) !== 1 || $model === '') {
            throw new InvalidArgumentException('A model needs a provider of [a-z0-9_-] and a non-empty id');
        }
        $this->provider = $provider;
    }

    /** "provider:id", or an OpenRouter id ("author/slug", "author/slug:free") — its part before ":" has a slash. */
    public static function parse(string $ref): self {
        $colon = strpos($ref, ':');
        if ($colon !== false && !str_contains(substr($ref, 0, $colon), '/')) {
            return new self(substr($ref, 0, $colon), substr($ref, $colon + 1));
        }
        return new self(self::OPENROUTER, $ref);
    }

    public function __toString(): string {
        return $this->provider . ':' . $this->model;
    }
}
