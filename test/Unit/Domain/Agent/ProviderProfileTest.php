<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\Domain\Agent;

use Mercurius\Llm\Provider\Billing;
use Mercurius\Llm\Provider\Providers;
use OpenCCK\Domain\Agent\ModelRef;
use OpenCCK\Domain\Agent\ModelRole;
use OpenCCK\Domain\Agent\PromptCache;
use OpenCCK\Domain\Agent\ProviderProfile;
use PHPUnit\Framework\TestCase;

final class ProviderProfileTest extends TestCase {
    public function testEveryProviderNamesItsKeyAndItsOwnModels(): void {
        // spec: brief/models.md#провайдеры-моделей-openrouter-и-openai — a provider is data: key, API, cache, models
        $names = [];
        foreach (ProviderProfile::all() as $name => $profile) {
            $names[] = $name;
            self::assertSame($name, $profile->name);
            self::assertMatchesRegularExpression('/^[A-Z][A-Z0-9_]+$/', $profile->keyEnv);
            self::assertSame($name, Providers::canonical($name), 'every provider is in the table of names: ' . $name);
            if (!$profile->hasDefaults()) {
                // spec: brief/models.md#провайдеры-по-списку-hermes — a provider of the Hermes list has no models of its own
                self::assertSame([], $profile->roles);
                self::assertSame('', $profile->cheapModel);
                continue;
            }
            foreach ([$profile->model, $profile->cheapModel, ...array_values($profile->roles)] as $model) {
                self::assertSame($name, ModelRef::parse($model)->provider, $model . ' is a model of ' . $name);
            }
            self::assertSame([ModelRole::CHEAP, ModelRole::MAIN, ModelRole::STRONG, ModelRole::MEDIA], array_keys($profile->roles));
        }
        self::assertSame(['openrouter', 'openai', 'anthropic', 'bedrock', 'gemini', 'vertex', 'moonshot', 'kimi'], array_slice($names, 0, 8), 'OpenRouter first: the order of the defaults');
        self::assertContains('deepseek', $names);
        self::assertContains('xai', $names);
        self::assertSame(ProviderProfile::API_RESPONSES, ProviderProfile::of('openai')?->api, 'the OpenAI key speaks the Responses API, as in Hermes');
        self::assertNull(ProviderProfile::of('codex'), 'codex is the subscription: a sign-in, not a key');
        self::assertSame(Billing::Metered, ProviderProfile::of('groq')?->billing());
        self::assertSame(Billing::Subscription, ProviderProfile::of('zai-coding-plan')?->billing());
        foreach (ProviderProfile::all() as $name => $profile) {
            self::assertSame($profile->billing() === Billing::Subscription, in_array($name, ModelRef::SUBSCRIPTIONS, true), 'the subscriptions of ModelRef follow the table: ' . $name);
        }
        // spec: brief/models.md#провайдеры-kimi-платформа-и-подписка
        self::assertSame('MOONSHOT_API_KEY', ProviderProfile::of('moonshot')?->keyEnv);
        self::assertSame('KIMI_CODE_API_KEY', ProviderProfile::of('kimi')?->keyEnv, 'the subscription has a key of its console');
        // spec: brief/models.md#провайдеры-gemini-и-vertex
        self::assertSame('GEMINI_API_KEY', ProviderProfile::of('gemini')?->keyEnv);
        $vertex = ProviderProfile::of('vertex');
        self::assertNotNull($vertex);
        self::assertSame('VERTEX_CREDENTIALS', $vertex->keyEnv, 'the entry of Vertex is a service account');
        self::assertSame('vertex:google/gemini-3.8-flash', $vertex->cheapModel, 'Vertex spells models with the author');
        // spec: brief/models.md#провайдер-nvidia — the one provider of the Hermes list with models of its own for the roles
        $nvidia = ProviderProfile::of('nvidia');
        self::assertNotNull($nvidia);
        self::assertSame('NVIDIA_API_KEY', $nvidia->keyEnv);
        self::assertSame('nvidia:nvidia/nemotron-3.5-super-vl-120b-a12b', $nvidia->model);
        self::assertSame('nvidia:nvidia/nemotron-3.5-lightning-30b-a3b', $nvidia->cheapModel);
        self::assertSame([
            ModelRole::CHEAP => 'nvidia:nvidia/nemotron-3.5-lightning-30b-a3b',
            ModelRole::MAIN => 'nvidia:nvidia/nemotron-3.5-super-vl-120b-a12b',
            ModelRole::STRONG => 'nvidia:nvidia/nemotron-3-ultra-550b-a55b',
            ModelRole::MEDIA => 'nvidia:nvidia/nemotron-3.5-super-vl-120b-a12b',
        ], $nvidia->roles);
        self::assertFalse(ProviderProfile::all()['groq']->hasDefaults(), 'the others of the list still have none');
        self::assertNull(ProviderProfile::of('unknown'));
    }

    public function testClaudeAnywhereIsCachedByMarksAndOpenAiByAKey(): void {
        self::assertSame(PromptCache::Marks, ProviderProfile::cacheFor(ModelRef::parse('anthropic/claude-opus-5')));
        self::assertSame(PromptCache::Marks, ProviderProfile::cacheFor(ModelRef::parse('anthropic:claude-opus-5-5')));
        self::assertSame(PromptCache::Marks, ProviderProfile::cacheFor(ModelRef::parse('bedrock:anthropic.claude-opus-5-5')));
        self::assertSame(PromptCache::Key, ProviderProfile::cacheFor(ModelRef::parse('openai:gpt-6-luna')));
        self::assertSame(PromptCache::Provider, ProviderProfile::cacheFor(ModelRef::parse('gemini:gemini-3.8-flash')), 'Gemini caches on its own');
        self::assertSame(PromptCache::Provider, ProviderProfile::cacheFor(ModelRef::parse('codex:gpt-6.1-codex')), 'the subscription caches on its side');
        self::assertSame(PromptCache::Key, ProviderProfile::cacheFor(ModelRef::parse('xai:grok-4.6')));
        self::assertSame('codex', ModelRef::parse('chatgpt:gpt-5.5')->provider, 'the name of Hermes becomes ours');
        self::assertSame('vercel', ModelRef::parse('AI_GATEWAY:openai/gpt-5')->provider);
        self::assertSame('openrouter', ModelRef::parse('openai/gpt-5:free')->provider);
        self::assertSame(PromptCache::Provider, ProviderProfile::cacheFor(ModelRef::parse('z-ai/glm-5.3-flash')));
        self::assertSame(PromptCache::Provider, ProviderProfile::cacheFor(ModelRef::parse('jev:jev-latest')), 'an unknown provider caches on its own');
        self::assertSame(PromptCache::Marks, ProviderProfile::cacheFor(ModelRef::parse('moonshotai/kimi-k3')), 'Kimi through OpenRouter caches by marks, as Claude');
        self::assertSame(PromptCache::Provider, ProviderProfile::cacheFor(ModelRef::parse('kimi:k3')), 'Kimi caches on its own');
    }
}
