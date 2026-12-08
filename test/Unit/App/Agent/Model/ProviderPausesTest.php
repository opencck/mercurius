<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent\Model;

use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Llm\ChatRequest;
use Mercurius\Llm\ErrorKind;
use Mercurius\Llm\LlmException;
use Mercurius\Llm\Message;
use Mercurius\Llm\ModelCatalog\ModelInfo;
use OpenCCK\App\Agent\Model\FallbackModels;
use OpenCCK\App\Agent\Model\ModelLists;
use OpenCCK\App\Agent\Model\ModelRoles;
use OpenCCK\App\Agent\Model\ProviderPauses;
use OpenCCK\Domain\Agent\ModelRef;
use OpenCCK\Domain\Agent\ModelRole;
use OpenCCK\Infrastructure\Llm\ProviderRouter;
use OpenCCK\Test\Support\InMemoryModelStores;
use OpenCCK\Test\Support\ScriptedLlm;
use Psr\Log\NullLogger;

/**
 * A subscription whose window of the plan is used up is off the choice until it reopens: its calls fail at once, the
 * run moves to the next model of the same category list, and the owner hears once per window.
 */
final class ProviderPausesTest extends AsyncTestCase {
    private const RESET = 1_893_456_000;

    private int $now = 1_893_400_000;
    /** @var list<array{string, string, int}> */
    private array $told = [];

    private function pauses(): ProviderPauses {
        return new ProviderPauses(function (string $provider, string $why, int $until): void {
            $this->told[] = [$provider, $why, $until];
        }, fn(): int => $this->now);
    }

    private static function limit(): LlmException {
        return new LlmException(ErrorKind::RateLimited, 'Claude subscription: limit', 429, null, null, self::RESET);
    }

    public function testTheWordsOfTheProviderReachTheAgentOwnerWithTheNotice(): void {
        // spec: brief/models.md#лимиты-подписки-и-переход-на-модель-категории — seen live: the notice guessed «verify the
        //       account or accept the terms» while Google said the account is not eligible where it is
        $heard = [];
        $pauses = new ProviderPauses(static function (string $provider, string $why, int $until, ?string $said = null) use (&$heard): void {
            $heard[] = [$provider, $why, $said];
        }, fn(): int => $this->now);

        $pauses->pauseFor('antigravity', 3600, ProviderPauses::ACCOUNT, 'Google says this account is not eligible');

        self::assertSame([['antigravity', ProviderPauses::ACCOUNT, 'Google says this account is not eligible']], $heard);
    }

    public function testAUsedUpWindowStopsTheCallsOfItsProviderUntilItReopens(): void {
        $pauses = $this->pauses();
        $claude = new ScriptedLlm([self::limit(), ScriptedLlm::text('after the reset')]);
        $router = new ProviderRouter(['claude' => $claude, 'openrouter' => new ScriptedLlm()], null, $pauses);
        $request = new ChatRequest('claude:claude-sonnet-5-5', [Message::user('hi')]);

        try {
            $router->complete($request);
            self::fail('a used-up window was answered');
        } catch (LlmException $e) {
            self::assertSame(self::RESET, $e->resetsAt);
        }
        try {
            foreach ($router->stream($request) as $event) {
            }
            self::fail('a provider off the choice was called');
        } catch (LlmException $e) {
            self::assertSame([ErrorKind::RateLimited, self::RESET], [$e->kind, $e->resetsAt]);
        }
        self::assertCount(1, $claude->requests, 'the second call sent nothing');
        self::assertSame([['claude:claude-sonnet-5-5', ProviderPauses::LIMIT, self::RESET]], $this->told);

        $this->now = self::RESET;
        self::assertSame('after the reset', $router->complete($request)->text);
        self::assertCount(1, $this->told, 'one notice per window');
    }

    public function testAUsedUpWindowOfKimiCodeStopsEveryModelOfTheSubscription(): void {
        // spec: brief/models.md#подписка-kimi-code-условия-и-лимиты — the windows of Kimi Code are of the account
        $pauses = $this->pauses();
        $kimi = new ScriptedLlm([self::limit()]);
        $router = new ProviderRouter(['kimi' => $kimi], null, $pauses);

        try {
            $router->complete(new ChatRequest('kimi:k3', [Message::user('hi')]));
            self::fail('a used-up window was answered');
        } catch (LlmException) {
        }
        try {
            $router->complete(new ChatRequest('kimi:kimi-for-coding', [Message::user('hi')]));
            self::fail('another model of the subscription was called');
        } catch (LlmException $e) {
            self::assertSame(self::RESET, $e->resetsAt);
        }
        self::assertCount(1, $kimi->requests, 'the second model sent nothing');
        self::assertSame([['kimi', ProviderPauses::LIMIT, self::RESET]], $this->told);
    }

    public function testALostSignInOfASubscriptionPausesItUntilTheAgentOwnerSignsIn(): void {
        $pauses = $this->pauses();
        $auth = new LlmException(ErrorKind::Auth, 'not signed in', 401);
        $router = new ProviderRouter(['claude' => new ScriptedLlm([$auth]), 'openai' => new ScriptedLlm([$auth])], null, $pauses);

        foreach (['claude:claude-sonnet-5-5', 'openai:gpt-6-luna'] as $model) {
            try {
                $router->complete(new ChatRequest($model, [Message::user('hi')]));
            } catch (LlmException) {
            }
        }
        self::assertTrue($pauses->paused('claude'));
        self::assertFalse($pauses->paused('openai'), 'a wrong key is not a subscription to sign in to');
        self::assertSame(ProviderPauses::SIGN_IN, $this->told[0][1]);

        $pauses->resume('claude');
        self::assertFalse($pauses->paused('claude'));
    }

    public function testACopilotModelThePlanRefusesIsPausedAlone(): void {
        // spec: brief/models.md#github-copilot — Copilot Free lists models it answers with a 400 "not supported"
        $pauses = $this->pauses();
        $copilot = new ScriptedLlm([new LlmException(ErrorKind::BadRequest, 'GitHub Copilot (400): The requested model is not supported.', 400)]);
        $router = new ProviderRouter(['copilot' => $copilot], null, $pauses);

        try {
            $router->complete(new ChatRequest('copilot:gpt-6-luna', [Message::user('hi')]));
            self::fail('a model outside the plan answered');
        } catch (LlmException) {
        }
        self::assertSame(ProviderPauses::PLAN, $pauses->blocking(ModelRef::parse('copilot:gpt-6-luna'))['why'] ?? null);
        self::assertNull($pauses->blocking(ModelRef::parse('copilot:gpt-4.1')), 'the other models of the plan go on');
    }

    public function testAModelOutsideThePlanIsPausedAloneForSixHours(): void {
        // spec: brief/models.md#модель-вне-плана-подписки
        $pauses = $this->pauses();
        $outside = new LlmException(ErrorKind::BadRequest, 'Kimi Code (403): Your current subscription does not have access to kimi-for-coding-highspeed.', 403);
        $kimi = new ScriptedLlm([$outside, ScriptedLlm::text('k3 answers')]);
        $router = new ProviderRouter(['kimi' => $kimi], null, $pauses);

        try {
            $router->complete(new ChatRequest('kimi:kimi-for-coding-highspeed', [Message::user('hi')]));
            self::fail('a model outside the plan answered');
        } catch (LlmException) {
        }
        self::assertSame(['until' => $this->now + 6 * 3600, 'why' => ProviderPauses::PLAN], $pauses->blocking(ModelRef::parse('kimi:kimi-for-coding-highspeed')));
        self::assertNull($pauses->blocking(ModelRef::parse('kimi:k3')), 'the other models of the plan go on');
        self::assertSame('k3 answers', $router->complete(new ChatRequest('kimi:k3', [Message::user('hi')]))->text);
        try {
            $router->complete(new ChatRequest('kimi:kimi-for-coding-highspeed', [Message::user('hi')]));
            self::fail('a paused model was called');
        } catch (LlmException $e) {
            self::assertSame([ErrorKind::BadRequest, 403], [$e->kind, $e->status]);
        }
        self::assertCount(2, $kimi->requests, 'the paused model sent nothing');
        self::assertSame([['kimi:kimi-for-coding-highspeed', ProviderPauses::PLAN, $this->now + 6 * 3600]], $this->told);
    }

    public function testAWindowOutsideThePlanPausesNothing(): void {
        $pauses = $this->pauses();
        $window = new LlmException(ErrorKind::BadRequest, 'Kimi Code (403): Your current plan supports only k3 up to 256K context.', 403);
        $router = new ProviderRouter(['kimi' => new ScriptedLlm([$window])], null, $pauses);

        try {
            $router->complete(new ChatRequest('kimi:k3', [Message::user('hi')]));
        } catch (LlmException) {
        }
        self::assertNull($pauses->anyOf('kimi'));
    }

    public function testTheAgentOwnerHearsWhichModelThePlanLacksAndUntilWhen(): void {
        $text = ProviderPauses::notice('kimi:kimi-for-coding-highspeed', ProviderPauses::PLAN, self::RESET, 'Your current subscription does not have access to kimi-for-coding-highspeed.');

        self::assertSame(sprintf(\Mercurius\I18n\t('models.provider_plan'), 'kimi:kimi-for-coding-highspeed', gmdate('Y-m-d H:i', self::RESET) . ' UTC'), explode("\n", $text)[0]);
        self::assertStringContainsString('does not have access to', $text, 'the words of the provider come with the notice');
        self::assertSame(sprintf(\Mercurius\I18n\t('models.provider_limit'), 'claude', gmdate('Y-m-d H:i', self::RESET) . ' UTC'), ProviderPauses::notice('claude', ProviderPauses::LIMIT, self::RESET));
    }

    public function testAModelOutsideThePlanIsNotAPauseOfItsProvider(): void {
        $pauses = $this->pauses();
        $pauses->pauseFor('kimi:kimi-for-coding-highspeed', 3600, ProviderPauses::PLAN);

        self::assertNull($pauses->anyOf('kimi'), 'the subscription serves its other models');
        self::assertSame(['kimi:kimi-for-coding-highspeed' => $this->now + 3600], $pauses->outsidePlan('kimi'));
        self::assertSame([], $pauses->outsidePlan('claude'));
    }

    public function testResumeLiftsThePlanPausesOfTheProviderModels(): void {
        $pauses = $this->pauses();
        $pauses->pauseFor('kimi:kimi-for-coding-highspeed', 6 * 3600, ProviderPauses::PLAN);
        $pauses->pauseFor('claude:claude-opus-5', 3600, ProviderPauses::PLAN);

        $pauses->resume('kimi');

        self::assertSame([], $pauses->outsidePlan('kimi'));
        self::assertNotSame([], $pauses->outsidePlan('claude'), 'another provider keeps its pauses');
    }

    public function testAWindowPausesItsModelAndAWordThatAllowsMoreLiftsIt(): void {
        $word = 'stop|';
        $pauses = new ProviderPauses(null, fn(): int => $this->now, static function (string $provider) use (&$word): string {
            return $word;
        });
        $router = new ProviderRouter(['claude' => new ScriptedLlm([self::limit(), ScriptedLlm::text('sonnet works'), ScriptedLlm::text('opus again')])], null, $pauses);
        try {
            $router->complete(new ChatRequest('claude:claude-opus-5-5', [Message::user('hi')]));
        } catch (LlmException) {
        }

        self::assertNotNull($pauses->blocking(new ModelRef('claude', 'claude-opus-5-5')));
        self::assertSame('sonnet works', $router->complete(new ChatRequest('claude:claude-sonnet-5-5', [Message::user('hi')]))->text, 'a window of one model does not stop the others');
        self::assertSame(ProviderPauses::LIMIT, $pauses->anyOf('claude')['why'] ?? null);

        $word = 'allow|';
        self::assertNull($pauses->blocking(new ModelRef('claude', 'claude-opus-5-5')), 'the owner allowed paid use: the pause is gone at once');
        self::assertSame('opus again', $router->complete(new ChatRequest('claude:claude-opus-5-5', [Message::user('hi')]))->text);
    }

    public function testTheRunMovesOnlyWithinTheListOfTheCategory(): void {
        $stores = new InMemoryModelStores();
        $stores->replace('claude', [new ModelInfo('claude-sonnet-5-5', 'Sonnet', 1_000_000, 0.0, 0.0)]);
        $stores->replace('openrouter', [new ModelInfo('z-ai/glm-5.3-flash', 'GLM', 200_000, 0.000001, 0.000002), new ModelInfo('anthropic/claude-opus-5', 'Opus', 1_000_000, 0.000005, 0.000025)]);
        $lists = new ModelLists([
            ModelRole::CHEAP => [new ModelRef('claude', 'claude-sonnet-5-5')],
            ModelRole::MAIN => [new ModelRef('claude', 'claude-sonnet-5-5'), new ModelRef('openrouter', 'z-ai/glm-5.3-flash')],
            ModelRole::STRONG => [new ModelRef('openrouter', 'anthropic/claude-opus-5')],
        ]);
        $roles = new ModelRoles($stores, $stores, ['openrouter', 'claude'], null, $lists);
        $pauses = $this->pauses();
        $fallback = new FallbackModels($roles, $stores, $stores, new NullLogger(), $pauses);

        $pauses->pause('claude:claude-sonnet-5-5', self::RESET, ProviderPauses::LIMIT);

        self::assertSame('openrouter:z-ai/glm-5.3-flash', $fallback->next('claude:claude-sonnet-5-5', 1), 'the next model of the main list, not the strong role');
        self::assertStringContainsString('main', $stores->decisions[0]->reason, 'the list of the conversation models comes first');
        $only = new FallbackModels(new ModelRoles($stores, $stores, ['openrouter', 'claude'], null, new ModelLists([
            ModelRole::CHEAP => [new ModelRef('claude', 'claude-sonnet-5-5')],
            ModelRole::MAIN => [new ModelRef('openrouter', 'z-ai/glm-5.3-flash')],
            ModelRole::STRONG => [new ModelRef('openrouter', 'anthropic/claude-opus-5')],
        ])), $stores, $stores, new NullLogger(), $pauses);
        self::assertNull($only->next('claude:claude-sonnet-5-5', 1), 'no other model in its list: no switch to another category');
    }

    public function testAModelOutsideThePlanMovesTheRunToTheNextModelOfItsList(): void {
        // spec: brief/models.md#модель-вне-плана-подписки — passed over like a model of a used-up subscription
        $stores = new InMemoryModelStores();
        $stores->replace('kimi', [new ModelInfo('kimi-for-coding-highspeed', 'K2.7 Code Highspeed', 262_144, 0.0, 0.0), new ModelInfo('kimi-for-coding', 'K2.8', 1_048_576, 0.0, 0.0)]);
        $stores->replace('openrouter', [new ModelInfo('nvidia/nemotron-3.5-lightning:free', 'Nemotron', 131_072, 0.0, 0.0)]);
        $roles = new ModelRoles($stores, $stores, ['openrouter', 'kimi'], null, new ModelLists([
            ModelRole::CHEAP => [new ModelRef('kimi', 'kimi-for-coding-highspeed'), new ModelRef('openrouter', 'nvidia/nemotron-3.5-lightning:free')],
            ModelRole::MAIN => [new ModelRef('kimi', 'kimi-for-coding')],
            ModelRole::STRONG => [new ModelRef('kimi', 'kimi-for-coding')],
        ]));
        $pauses = $this->pauses();
        $pauses->pauseFor('kimi:kimi-for-coding-highspeed', 6 * 3600, ProviderPauses::PLAN);

        $next = (new FallbackModels($roles, $stores, $stores, new NullLogger(), $pauses))->next('kimi:kimi-for-coding-highspeed', 1);

        self::assertSame('openrouter:nvidia/nemotron-3.5-lightning:free', $next);
    }
}
