<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent\Model;

use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Llm\ErrorKind;
use Mercurius\Llm\LlmException;
use Mercurius\Llm\ModelCatalog\ModelInfo;
use OpenCCK\App\Agent\Model\ModelChainCheck;
use OpenCCK\App\Agent\Model\ModelLists;
use OpenCCK\App\Agent\Model\ProviderPauses;
use OpenCCK\Domain\Agent\ModelRef;
use OpenCCK\Domain\Agent\ModelRole;
use OpenCCK\Test\Support\InMemoryModelStores;
use OpenCCK\Test\Support\ScriptedLlm;

use function Mercurius\I18n\t;

/**
 * spec: brief/models.md#проверка-цепочки-моделей
 */
final class ModelChainCheckTest extends AsyncTestCase {
    public function testEachModelSaysWhyItWouldNotBeCalledAndTheLiveCheckAsksTheRest(): void {
        $stores = new InMemoryModelStores();
        $stores->replace('openrouter', [
            new ModelInfo('z-ai/glm-5.3-flash', 'GLM', 200_000, 0.000001, 0.000002, ['text'], ['text'], ['tools']),
            new ModelInfo('x/no-tools', 'No tools', 32_000, 0.0, 0.0),
        ]);
        $stores->replace('groq', [new ModelInfo('openai/gpt-oss-120b', 'GPT-OSS', 131_072, 0.0, 0.0, ['text'], ['text'], ['tools'])]);
        $lists = new ModelLists([
            ModelRole::MAIN => [new ModelRef('openrouter', 'z-ai/glm-5.3-flash'), new ModelRef('openrouter', 'x/no-tools'), new ModelRef('openrouter', 'x/gone')],
            ModelRole::STRONG => [new ModelRef('claude', 'claude-opus-5-5'), new ModelRef('groq', 'openai/gpt-oss-120b')],
        ], [], [new ModelRef('groq', 'openai/gpt-oss-120b')]);
        $pauses = new ProviderPauses(null, static fn(): int => 1_000);
        $openrouter = new ScriptedLlm([ScriptedLlm::text('OK')]);
        $groq = new ScriptedLlm([new LlmException(ErrorKind::Auth, 'Groq (401): invalid key', 401)]);
        $check = new ModelChainCheck($lists, static fn(): array => ['openrouter', 'groq'], $stores, ['openrouter' => $openrouter, 'groq' => $groq], $pauses);

        $static = $check->run(false);
        self::assertStringContainsString('main: openrouter:z-ai/glm-5.3-flash — ' . t('model.check.ready_static'), $static);
        self::assertStringContainsString('main: openrouter:x/no-tools — ' . t('model.check.no_tools'), $static);
        self::assertStringContainsString('main: openrouter:x/gone — ' . t('model.check.not_in_catalog'), $static);
        self::assertStringContainsString('strong: claude:claude-opus-5-5 — ' . sprintf(t('model.check.no_provider'), 'claude'), $static);
        self::assertStringContainsString('fallback: groq:openai/gpt-oss-120b', $static);
        self::assertSame([], $openrouter->requests, 'the static check asks no model');

        $live = $check->run(true);
        self::assertStringContainsString('main: openrouter:z-ai/glm-5.3-flash — ✓', $live);
        self::assertStringContainsString('groq:openai/gpt-oss-120b — ✗ ' . substr(sprintf(t('model.check.failed'), 'auth', ''), 4), $live);
        self::assertCount(1, $groq->requests, 'a model in two categories is asked once');
        self::assertSame('openai/gpt-oss-120b', $groq->requests[0]->model, 'straight to its client, without the provider');

        $pauses->pause('openrouter', 5_000, ProviderPauses::LIMIT);
        self::assertStringContainsString(sprintf(t('model.check.paused'), ProviderPauses::LIMIT, gmdate('Y-m-d H:i', 5_000) . ' UTC'), $check->run(false));
    }

    /** spec: brief/models.md#проверка-цепочки-моделей — one named model is asked alone: a new model is tried without touching a role */
    public function testANamedModelIsCheckedAloneAndOneOutsideTheListsIsNotAsked(): void {
        $stores = new InMemoryModelStores();
        $stores->replace('openrouter', [
            new ModelInfo('a/one', 'One', 200_000, 0.000001, 0.000002, ['text'], ['text'], ['tools']),
            new ModelInfo('a/two', 'Two', 200_000, 0.000001, 0.000002, ['text'], ['text'], ['tools']),
            new ModelInfo('a/out', 'Out', 200_000, 0.000001, 0.000002, ['text'], ['text'], ['tools']),
        ]);
        $lists = new ModelLists([ModelRole::MAIN => [new ModelRef('openrouter', 'a/one')], ModelRole::CHEAP => [new ModelRef('openrouter', 'a/two')]], [], []);
        $llm = new ScriptedLlm([ScriptedLlm::text('OK')]);
        $check = new ModelChainCheck($lists, static fn(): array => ['openrouter'], $stores, ['openrouter' => $llm]);

        $report = $check->run(true, null, ['openrouter:a/two', 'openrouter:a/out']);

        self::assertStringContainsString('cheap: openrouter:a/two — ✓', $report);
        self::assertStringNotContainsString('a/one', $report);
        self::assertSame(['a/two'], array_map(static fn($r): string => $r->model, $llm->requests), 'only the named model of a list is asked');
        self::assertStringContainsString('openrouter:a/out — ' . t('model.check.not_listed'), $report, 'the agent calls only the models of the categories');
    }

    public function testNoModelsSaySo(): void {
        $check = new ModelChainCheck(new ModelLists([]), static fn(): array => [], new InMemoryModelStores(), []);
        self::assertSame(t('model.check.empty'), $check->run(false));
    }
}
