<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent\Model;

use DomainException;
use Mercurius\Llm\ModelCatalog\ModelInfo;
use OpenCCK\App\Agent\Model\ModelCatalogView;
use OpenCCK\App\Agent\Model\ProviderPauses;
use OpenCCK\Test\Support\InMemoryModelStores;
use PHPUnit\Framework\TestCase;

/**
 * The agent reads which providers of models it has and what each of them offers: the owner chooses the models of a
 * category from that, not from the lists that stand now.
 *
 * spec: brief/models.md#каталог-провайдеров-для-агента
 */
final class ModelCatalogViewTest extends TestCase {
    private InMemoryModelStores $catalog;
    private ProviderPauses $pauses;
    private ModelCatalogView $view;

    protected function setUp(): void {
        $this->catalog = new InMemoryModelStores();
        $this->catalog->replace('openrouter', [
            new ModelInfo('z-ai/glm-5.3-flash', 'GLM 5.3 Flash', 200000, 0.00000007, 0.0000003, ['text'], ['text'], ['tools'], 4096),
            new ModelInfo('nvidia/nemotron-vl:free', 'Nemotron VL', 131072, 0.0, 0.0, ['text', 'image'], ['text'], ['tools'], 4096),
            new ModelInfo('author/plain', 'Plain', 8000, 0.000001, 0.000002, ['text'], ['text'], [], 1024),
        ]);
        $this->catalog->replace('antigravity', [
            new ModelInfo('gemini-3.8-flash', 'gemini-3.8-flash', 60000, 0.0, 0.0, ['text'], ['text'], ['tools'], null),
        ]);
        $this->pauses = new ProviderPauses(null, static fn(): int => 1000);
        $this->view = new ModelCatalogView($this->catalog, ['openrouter', 'antigravity'], $this->pauses);
    }

    public function testTheProvidersTheAgentHasAreListedWithWhatEachIs(): void {
        $text = $this->view->providers();

        self::assertMatchesRegularExpression('~openrouter[^\n]*3~', $text, 'a provider by a key and the size of its catalog');
        self::assertMatchesRegularExpression('~antigravity[^\n]*/antigravity~', $text, 'a subscription names the command of its sign-in');
        self::assertStringContainsString('gemini', $text, 'a provider that is not connected is named too');
        self::assertStringContainsString('vertex', $text);
        self::assertSame(1, preg_match_all('~^- antigravity~m', $text), 'and a connected one is not said to be missing');
    }

    public function testTheListSaysWhichProvidersAreAvailableAndWhereAnUnavailableOneStands(): void {
        // spec: brief/models.md#каталог-провайдеров-для-агента — the owner: a model of an MCP that is off is not erased
        //       from its category, but the list of providers makes plain which providers can be called
        $registry = new \OpenCCK\App\Agent\Model\ProviderRegistry(ModelCatalogView::known());
        $model = new \OpenCCK\App\Agent\Model\OfferedModel('tts-1', 'voice', '', ['text'], null, [], true);
        $registry->add('mcp-voices', \OpenCCK\App\Agent\Model\ProviderRegistry::MCP, 'owners|voices', 'MCP voices', [$model]);
        $registry->add('mcp-chat', \OpenCCK\App\Agent\Model\ProviderRegistry::MCP, 'owners|chat', 'MCP chat', [new \OpenCCK\App\Agent\Model\OfferedModel('c', 'chat', '', ['text'], null, [], true)]);
        $registry->suspend('owners|voices', 'выключен владельцем');
        $view = new ModelCatalogView($this->catalog, ['openrouter'], $this->pauses, $registry, static fn(): array => ['voice' => ['mcp-voices:tts-1'], 'image' => ['author/img']]);

        $text = $view->providers();

        self::assertMatchesRegularExpression('~available_head|доступные сейчас|available now~u', $text);
        $head = \Mercurius\I18n\t('model.catalog.unavailable_head');
        $at = mb_strpos($text, $head);
        self::assertNotFalse($at);
        [$available, $rest] = [mb_substr($text, 0, $at), mb_substr($text, $at)];
        self::assertStringContainsString('- openrouter', $available);
        self::assertStringContainsString('- mcp-chat', $available);
        self::assertStringContainsString(\Mercurius\I18n\t('model.catalog.chat_risk'), $available, 'a chat model of an MCP warns of what it sees');
        self::assertStringContainsString('- mcp-voices', $rest, 'an MCP that is off is unavailable, not gone');
        self::assertStringContainsString('выключен владельцем', $rest);
        self::assertStringContainsString(sprintf(\Mercurius\I18n\t('model.catalog.placed'), 'voice', 'mcp-voices:tts-1'), $rest);
        self::assertStringNotContainsString('author/img', $rest);
        try {
            $view->catalog('mcp-voices', null, null, 10);
            self::fail('the catalog of an unavailable provider is not read');
        } catch (DomainException $e) {
            self::assertStringContainsString('выключен владельцем', $e->getMessage());
        }
    }

    public function testEveryProviderSaysHowItIsPaidAndWhetherItWasCheckedLive(): void {
        // spec: brief/models.md#способ-оплаты-провайдера
        $text = (new ModelCatalogView($this->catalog, ['openrouter', 'gmi', 'zai-coding-plan', 'codex', 'nvidia']))->providers();
        $line = static function (string $provider) use ($text): string {
            foreach (explode("\n", $text) as $row) {
                if (str_starts_with($row, '- ' . $provider . ':')) {
                    return $row;
                }
            }
            self::fail('no line of ' . $provider);
        };
        self::assertStringContainsString(\Mercurius\I18n\t('model.catalog.billing.metered'), $line('openrouter'));
        self::assertStringNotContainsString(\Mercurius\I18n\t('model.catalog.not_live'), $line('openrouter'));
        self::assertStringContainsString(\Mercurius\I18n\t('model.catalog.billing.metered'), $line('gmi'));
        self::assertStringContainsString(\Mercurius\I18n\t('model.catalog.not_live'), $line('gmi'), 'made without a check by a key');
        self::assertStringContainsString(\Mercurius\I18n\t('model.catalog.billing.subscription'), $line('zai-coding-plan'), 'a plan by a key is paid ahead');
        // spec: brief/models.md#провайдер-nvidia — the API of NVIDIA is free with limits
        self::assertStringContainsString(\Mercurius\I18n\t('model.catalog.billing.free'), $line('nvidia'));
        self::assertStringNotContainsString(\Mercurius\I18n\t('model.catalog.not_live'), $line('nvidia'), 'checked live 2026-12-12');
        self::assertStringContainsString(\Mercurius\I18n\t('model.catalog.billing.subscription'), $line('codex'));
        self::assertStringContainsString('deepseek', $text, 'the providers not connected are named');
    }

    public function testAProviderTakenOffTheChoiceSaysSo(): void {
        $this->pauses->pause('antigravity', 4600, ProviderPauses::SIGN_IN);

        self::assertMatchesRegularExpression('~antigravity[^\n]*/antigravity login~', $this->view->providers());
    }

    public function testAModelOutsideThePlanIsMarkedAndItsProviderStaysAvailable(): void {
        // spec: brief/models.md#модель-вне-плана-подписки
        $this->pauses->pause('antigravity:gemini-3.8-flash', 4600, ProviderPauses::PLAN);
        $mark = sprintf(\Mercurius\I18n\t('model.catalog.paused_plan'), gmdate('Y-m-d H:i', 4600) . ' UTC');

        self::assertStringContainsString('antigravity:gemini-3.8-flash; ctx 60000; in: text; $0/$0; tools; ' . $mark, $this->view->catalog('antigravity', null, null, 10));
        self::assertStringNotContainsString(\Mercurius\I18n\t('model.catalog.unavailable_head'), $this->view->providers(), 'one model off its plan does not take the provider off');
    }

    public function testTheCatalogOfAProviderIsReadWithFullNames(): void {
        $text = $this->view->catalog('openrouter', null, null, 40);

        self::assertStringContainsString('openrouter:z-ai/glm-5.3-flash', $text, 'the name is the one a list takes');
        self::assertStringContainsString('openrouter:nvidia/nemotron-vl:free', $text);
        self::assertMatchesRegularExpression('~nemotron-vl:free[^\n]*image~', $text, 'what the model reads is told');
        self::assertMatchesRegularExpression('~glm-5.3-flash[^\n]*0\.07[^\n]*0\.3~', $text, 'the price is per million tokens');
        self::assertMatchesRegularExpression('~glm-5.3-flash[^\n]*tools~', $text);
        self::assertDoesNotMatchRegularExpression('~author/plain[^\n]*tools~', $text);
    }

    public function testTheCatalogIsNarrowedByWordsAndByWhatTheModelReads(): void {
        self::assertStringNotContainsString('nemotron', $this->view->catalog('openrouter', 'GLM flash', null, 40), 'words are looked for in the id and the name');
        $vision = $this->view->catalog('openrouter', null, 'image', 40);
        self::assertStringContainsString('nemotron-vl', $vision);
        self::assertStringNotContainsString('glm', $vision);
    }

    public function testNothingFoundIsSaidInWords(): void {
        $text = $this->view->catalog('antigravity', null, 'image', 40);

        self::assertStringNotContainsString('antigravity:gemini', $text);
        self::assertStringContainsString('image', $text, 'the model learns that no model of the plan reads pictures');
    }

    public function testALongCatalogIsCutAndSaysHowManyThereAre(): void {
        $text = $this->view->catalog('openrouter', null, null, 2);

        self::assertSame(2, preg_match_all('~^- openrouter:~m', $text));
        self::assertStringContainsString('3', $text, 'the count of all that fit');
    }

    public function testAProviderTheAgentDoesNotHaveIsRefusedWithTheOnesItHas(): void {
        try {
            $this->view->catalog('gemini', null, null, 40);
            self::fail('a provider without a key has no catalog to read');
        } catch (DomainException $e) {
            self::assertStringContainsString('openrouter', $e->getMessage());
            self::assertStringContainsString('antigravity', $e->getMessage());
        }
    }

    /** spec: brief/models.md#что-выдаёт-модель — the models of speech, pictures and video are found by what they make */
    public function testTheCatalogIsSearchedByWhatAModelMakes(): void {
        $this->catalog->replace('openrouter', [
            ...$this->catalog->models('openrouter'),
            new ModelInfo('heygen/heygen-voice-1-turbo:free', 'HeyGen Voice Turbo (free)', null, 0.0, 0.0, ['text'], ['speech']),
            new ModelInfo('google/nano-image', 'Nano image', 32000, 0.0000003, 0.0000025, ['text', 'image'], ['image', 'text']),
        ]);

        $speech = $this->view->catalog('openrouter', null, null, 40, 'speech');
        self::assertStringContainsString('heygen/heygen-voice-1-turbo:free', $speech);
        self::assertStringContainsString('out: speech → voice', $speech, 'a model that writes no text says its category');
        self::assertStringNotContainsString('glm', $speech);
        $text = $this->view->catalog('openrouter', null, null, 40, 'text');
        self::assertStringNotContainsString('heygen', $text);
        self::assertStringContainsString('out: image,text → image', $text, 'a model of pictures that writes text too is one of text as well');
    }
}
