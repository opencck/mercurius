<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent\Model;

use Amp\NullCancellation;
use Amp\PHPUnit\AsyncTestCase;
use DomainException;
use Mercurius\Llm\ModelCatalog\ModelInfo;
use OpenCCK\App\Agent\Model\ModelListEditor;
use OpenCCK\App\Agent\Model\ModelLists;
use OpenCCK\App\Agent\Model\ModelRoles;
use OpenCCK\App\Agent\Model\ProviderPauses;
use OpenCCK\App\Agent\Tool\Self\ModelListTool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Settings\SettingsService;
use OpenCCK\App\Vault\Vault;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Agent\ModelRole;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Test\Support\InMemoryModelStores;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use OpenCCK\Test\Support\InMemorySecretRepository;
use OpenCCK\Test\Support\InMemorySettingRepository;

use function Mercurius\I18n\t;

/**
 * The lists of models by category change in the dialog: the agent edits them at the owner's word, a text list works
 * at once, and a model the owner names for a role joins its list instead of being refused.
 *
 * spec: brief/models.md#кто-меняет-списки
 */
final class ModelListEditTest extends AsyncTestCase {
    private InMemoryModelStores $catalog;
    private SettingsService $settings;
    private ModelLists $lists;
    private ModelRoles $roles;
    private ModelListEditor $editor;
    private Member $agentOwner;
    private float $now = 1000.0;

    protected function setUp(): void {
        parent::setUp();
        $this->catalog = new InMemoryModelStores();
        $this->catalog->replace('openrouter', [
            self::info('author/a'), self::info('author/b'), self::info('author/c'),
            new ModelInfo('author/notools', 'author/notools', 100000, 0.000001, 0.000002, ['text'], ['text'], [], 4096),
        ]);
        $members = new InMemoryMemberRepository();
        $this->agentOwner = $members->ensureAgentOwner('telegram', '42', 'Owner');
        $agentOwner = $this->agentOwner;
        $this->settings = new SettingsService(new InMemorySettingRepository(), new Vault(new InMemorySecretRepository(), random_bytes(32)), ['LLM_MAIN_MODELS' => 'author/a'], static fn(array $env): ?string => null, static fn(): Member => $agentOwner);
        $this->lists = ModelLists::live(fn(string $setting): ?string => $this->settings->current($setting), 'author/a', fn(): float => $this->now);
        $this->roles = new ModelRoles($this->catalog, $this->catalog, ['openrouter'], null, $this->lists);
        $this->roles->seed();
        $this->editor = $editor = new ModelListEditor($this->settings, $this->lists, $this->roles);
        $this->roles->widenWith(static function (string $role, string $model, Member $by) use ($editor): void {
            $editor->change($by, $role, 'add', [$model]);
        });
    }

    private static function info(string $id): ModelInfo {
        return new ModelInfo($id, $id, 100000, 0.000001, 0.000002, ['text'], ['text'], ['tools'], 4096);
    }

    private function later(): void {
        $this->now += ModelLists::REREAD + 1.0;
    }

    public function testAModelOutsideThePlanIsAddedWithAWarning(): void {
        // spec: brief/models.md#модель-вне-плана-подписки — kept on the list, but the answer says it is unavailable now
        $this->catalog->replace('kimi', [self::info('kimi-for-coding-highspeed')]);
        $roles = new ModelRoles($this->catalog, $this->catalog, ['openrouter', 'kimi'], null, $this->lists);
        $pauses = new ProviderPauses(null, static fn(): int => 1000);
        $pauses->pause('kimi:kimi-for-coding-highspeed', 4600, ProviderPauses::PLAN);
        $editor = new ModelListEditor($this->settings, $this->lists, $roles, $pauses);

        $said = $editor->change($this->agentOwner, ModelRole::CHEAP, 'add', ['kimi:kimi-for-coding-highspeed']);

        self::assertStringContainsString(sprintf(t('settings.saved_live'), 'LLM_CHEAP_MODELS'), $said);
        self::assertStringContainsString(sprintf(t('model.lists.paused_plan'), 'kimi:kimi-for-coding-highspeed', gmdate('Y-m-d H:i', 4600) . ' UTC'), $said);
    }

    public function testAPaidModelIsAddedWithAWordAboutTheSameOneByTheSubscription(): void {
        $this->catalog->replace('openrouter', [self::info('author/a'), self::info('anthropic/claude-sonnet-4.5'), self::info('z-ai/glm-5.3-flash')]);
        $this->catalog->replace('claude', [self::info('claude-opus-5-5'), self::info('claude-sonnet-5-5'), self::info('claude-haiku-5-5')]);
        $roles = new ModelRoles($this->catalog, $this->catalog, ['openrouter', 'claude'], null, $this->lists);
        $editor = new ModelListEditor($this->settings, $this->lists, $roles);

        $said = $editor->change($this->agentOwner, ModelRole::CHEAP, 'add', ['anthropic/claude-sonnet-4.5']);
        self::assertStringContainsString(sprintf(t('settings.saved_live'), 'LLM_CHEAP_MODELS'), $said, 'the model the agent named is added all the same');
        self::assertStringContainsString('claude:claude-sonnet-5-5', $said, 'and the agent learns the subscription has the same model');
        self::assertStringNotContainsString('claude-opus', $said);

        $plain = explode("\n", $editor->change($this->agentOwner, ModelRole::CHEAP, 'add', ['z-ai/glm-5.3-flash']));
        self::assertSame(sprintf(t('settings.saved_live'), 'LLM_CHEAP_MODELS'), $plain[0]);
        self::assertCount(2, $plain, 'nothing to say about a model the subscription has not, only the model of the role');
        self::assertCount(2, explode("\n", $editor->change($this->agentOwner, ModelRole::CHEAP, 'add', ['claude:claude-sonnet-5-5'])), 'nor about the model of the subscription itself');
    }

    public function testATextListWorksAtOnceWithoutARestart(): void {
        self::assertSame(['openrouter:author/a'], array_map('strval', $this->lists->of(ModelRole::MAIN)));

        $said = $this->editor->change($this->agentOwner, ModelRole::MAIN, 'add', ['author/b']);

        self::assertStringStartsWith(sprintf(t('settings.saved_live'), 'LLM_MAIN_MODELS'), $said);
        self::assertSame(['openrouter:author/a', 'openrouter:author/b'], array_map('strval', $this->lists->of(ModelRole::MAIN)), 'the editor sees its own change at once');
        $this->settings->set($this->agentOwner, 'LLM_MAIN_MODELS', 'author/c');
        $this->later();
        self::assertSame(['openrouter:author/c'], array_map('strval', $this->lists->of(ModelRole::MAIN)), '/set too works without /restart');
    }

    /** spec: brief/models.md#список-поиска — the search takes a model of OpenRouter only; another one left it with no search */
    public function testAModelOfAnMcpStandsOnlyInACategoryItsKindFits(): void {
        // spec: brief/skills-mcp.md#провайдеры-моделей-от-mcp
        $registry = new \OpenCCK\App\Agent\Model\ProviderRegistry();
        $registry->add('mcp-pics', \OpenCCK\App\Agent\Model\ProviderRegistry::MCP, 'owners|pics', 'MCP pics', [
            new \OpenCCK\App\Agent\Model\OfferedModel('pic-1', 'image', '', ['text'], null, [], true),
            new \OpenCCK\App\Agent\Model\OfferedModel('talk', 'chat', '', ['text'], null, []),
        ]);
        $this->catalog->replace('mcp-pics', [self::info('talk')]);
        $this->roles->useRegistry($registry);

        self::assertStringStartsWith(sprintf(t('settings.saved_live'), 'MEDIA_IMAGE_MODELS'), $this->editor->change($this->agentOwner, 'image', 'set', ['mcp-pics:pic-1']));
        foreach ([['voice', 'mcp-pics:pic-1'], ['image', 'mcp-pics:nothing'], ['image', 'mcp-gone:pic-1']] as [$category, $model]) {
            try {
                $this->editor->change($this->agentOwner, $category, 'set', [$model]);
                self::fail($model . ' went into ' . $category);
            } catch (DomainException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }
        $said = $this->editor->change($this->agentOwner, ModelRole::MAIN, 'add', ['mcp-pics:talk']);
        self::assertStringContainsString(t('model.catalog.chat_risk'), $said, 'a text model of an MCP: the owner hears what it sees');
        $tool = new ModelListTool($this->editor);
        self::assertStringContainsString(t('model.catalog.chat_risk'), $tool->describe(['action' => 'add', 'category' => 'main', 'models' => ['mcp-pics:talk']]), 'the card says it too');
        self::assertStringNotContainsString(t('model.catalog.chat_risk'), $tool->describe(['action' => 'add', 'category' => 'image', 'models' => ['mcp-pics:pic-1']]));
    }

    /**
     * spec: brief/network.md#принимающая-сторона — an empty category of media names the models of its kind the
     *       peers gave: the agent asked to make speech learns where to take a model instead of refusing
     */
    public function testEmptyCategoryNamesTheModelsOfPeers(): void {
        $registry = new \OpenCCK\App\Agent\Model\ProviderRegistry();
        $registry->add('peer-north', \OpenCCK\App\Agent\Model\ProviderRegistry::PEER, 'peer|SHA256:aa', 'north', [
            new \OpenCCK\App\Agent\Model\OfferedModel('mcp-g:tts', 'voice', '', ['text'], null, []),
            new \OpenCCK\App\Agent\Model\OfferedModel('pic', 'image', '', ['text'], null, []),
        ]);
        $registry->known('peer-south', \OpenCCK\App\Agent\Model\ProviderRegistry::PEER, 'peer|SHA256:bb', 'south', [
            new \OpenCCK\App\Agent\Model\OfferedModel('tts-2', 'voice', '', ['text'], null, []),
        ], 'no link');
        $this->roles->useRegistry($registry);
        $this->settings->set($this->agentOwner, 'MEDIA_IMAGE_MODELS', 'peer-north:pic');
        $this->later();

        $lines = explode("\n", $this->editor->show());
        $voice = array_values(array_filter($lines, static fn(string $l): bool => str_starts_with($l, 'voice — ')));
        $image = array_values(array_filter($lines, static fn(string $l): bool => str_starts_with($l, 'image — ')));

        self::assertCount(1, $voice);
        self::assertStringContainsString(sprintf(t('model.lists.from_peers'), 'peer-north:mcp-g:tts'), $voice[0]);
        self::assertStringContainsString('model_list add', $voice[0], 'the hint says how to take one');
        self::assertStringNotContainsString('peer-south', $voice[0], 'a peer out of reach is not offered');
        self::assertSame(['image — MEDIA_IMAGE_MODELS: peer-north:pic'], $image, 'a category with models gets no hint');
    }

    /** spec: brief/models.md#медиа-у-провайдеров-по-ключу — a provider stands in a list of media only for a kind it gives */
    public function testAModelOfAProviderStandsOnlyInAKindTheProviderGives(): void {
        $this->catalog->replace('groq', [
            self::info('qwen/qwen3.8-27b'),
            new ModelInfo('whisper-large-v3-turbo', 'whisper-large-v3-turbo', 448, null, null, ['audio'], ['transcription'], []),
        ]);
        $roles = new ModelRoles($this->catalog, $this->catalog, ['openrouter', 'groq'], null, $this->lists);
        $editor = new ModelListEditor($this->settings, $this->lists, $roles);

        $said = $editor->change($this->agentOwner, 'speech', 'add', ['groq:whisper-large-v3-turbo']);
        self::assertStringContainsString('MEDIA_SPEECH_MODELS', $said);

        $refused = [];
        foreach ([['image', 'groq:flux'], ['speech', 'groq:qwen/qwen3.8-27b']] as [$category, $model]) {
            try {
                $editor->change($this->agentOwner, $category, 'add', [$model]);
            } catch (\DomainException $e) {
                $refused[$model] = $e->getMessage();
            }
        }
        self::assertSame(sprintf(t('media.models.provider_no_kind'), 'groq', 'image', 'openai, xai, deepinfra, zai, nebius, nvidia'), $refused['groq:flux'] ?? null);
        self::assertStringContainsString('qwen/qwen3.8-27b', $refused['groq:qwen/qwen3.8-27b'] ?? '', 'a model of the catalog that writes text does not hear');
    }

    /** spec: brief/internet.md#модели-речи-и-их-признаки — a model of speech is shown with what it can do, and who takes the stream */
    public function testModelsOfSpeechAreShownWithTheirTraits(): void {
        $this->editor->change($this->agentOwner, 'speech', 'set', ['openai:gpt-4o-transcribe-diarize', 'openai:gpt-live-transcribe']);
        $this->editor->useSpeechStream(static fn(): string => 'openai:gpt-live-transcribe');
        $shown = $this->editor->show();
        self::assertStringContainsString('speech — MEDIA_SPEECH_MODELS: openai:gpt-4o-transcribe-diarize (file, speakers), openai:gpt-live-transcribe (stream)', $shown);
        self::assertStringContainsString(sprintf(t('model.lists.speech_traits'), 'openai:gpt-live-transcribe'), $shown);

        $this->editor->useSpeechStream(static fn(): ?string => null);
        self::assertStringContainsString(sprintf(t('model.lists.speech_traits'), '—'), $this->editor->show());
    }

    /** spec: brief/internet.md#сервис-whisper-без-настройки — an empty list of speech is not "no speech" while the module answers */
    public function testAnEmptySpeechListSaysTheWhisperModuleRecognisesSpeech(): void {
        $this->editor->useLocalSpeech(static fn(): string => 'custom:whisper/small');
        $speech = static fn(string $shown): array => array_values(array_filter(explode("\n", $shown), static fn(string $l): bool => str_starts_with($l, 'speech — ')));

        $line = $speech($this->editor->show());
        self::assertCount(1, $line);
        self::assertStringContainsString(sprintf(t('model.lists.local_speech'), 'custom:whisper/small (file)'), $line[0]);

        $this->editor->useLocalSpeech(static fn(): ?string => null);
        self::assertSame(['speech — MEDIA_SPEECH_MODELS: —'], $speech($this->editor->show()), 'a module that does not answer is not named');

        $this->editor->useLocalSpeech(static fn(): string => 'custom:whisper/small');
        $this->settings->set($this->agentOwner, 'MEDIA_SPEECH_MODELS', 'openrouter:openai/whisper-1');
        $this->later();
        self::assertSame(['speech — MEDIA_SPEECH_MODELS: openrouter:openai/whisper-1 (file)'], $speech($this->editor->show()), 'a list the owner filled comes first');
    }

    /** spec: brief/network.md#принимающая-сторона — a model of a peer stands like a model of an MCP: by its kind */
    public function testPeerModelOnlyIntoItsKind(): void {
        $registry = new \OpenCCK\App\Agent\Model\ProviderRegistry();
        $registry->add('peer-north', \OpenCCK\App\Agent\Model\ProviderRegistry::PEER, 'peer|SHA256:aa', 'north', [
            new \OpenCCK\App\Agent\Model\OfferedModel('pic', 'image', '', ['text'], null, []),
            new \OpenCCK\App\Agent\Model\OfferedModel('claude:opus', 'chat', '', ['text'], 200_000, []),
        ]);
        $this->catalog->replace('peer-north', [self::info('claude:opus')]);
        $this->roles->useRegistry($registry);

        try {
            $this->editor->change($this->agentOwner, ModelRole::MAIN, 'set', ['peer-north:pic']);
            self::fail('a picture model is not a text one');
        } catch (DomainException $e) {
            self::assertNotSame('', $e->getMessage());
        }
        self::assertStringStartsWith(sprintf(t('settings.saved_live'), 'MEDIA_IMAGE_MODELS'), $this->editor->change($this->agentOwner, 'image', 'set', ['peer-north:pic']));
        $said = $this->editor->change($this->agentOwner, ModelRole::MAIN, 'add', ['peer-north:claude:opus']);
        self::assertStringContainsString(t('model.catalog.chat_risk'), $said, 'the peer sees the conversation too');
    }

    public function testTheFallbackCategoryIsEditedLikeATextOne(): void {
        // spec: brief/models.md#запасные-модели
        self::assertContains('fallback', ModelListEditor::categories());
        self::assertSame('LLM_FALLBACK_MODELS', ModelListEditor::setting('fallback'));

        $said = $this->editor->change($this->agentOwner, 'fallback', 'set', ['author/b']);

        self::assertSame(sprintf(t('settings.saved_live'), 'LLM_FALLBACK_MODELS'), $said);
        self::assertSame(['openrouter:author/b'], array_map('strval', $this->lists->fallback()));
        self::assertStringContainsString('fallback — LLM_FALLBACK_MODELS: openrouter:author/b', $this->editor->show());
        try {
            $this->editor->change($this->agentOwner, 'fallback', 'add', ['author/notools']);
            self::fail('a fallback model answers in a conversation: it must call tools');
        } catch (DomainException) {
        }
        $this->editor->change($this->agentOwner, 'fallback', 'set', []);
        self::assertSame([], $this->lists->fallback(), 'the fallback category may be emptied');
    }

    /** spec: brief/models.md#модели-подсказки */
    public function testTheOwnerNamesTheModelsOfSuggestionsAndAMemberChoosesAmongThem(): void {
        $texts = new \OpenCCK\App\Agent\Model\ChatModels(new \OpenCCK\Test\Support\InMemoryChatModelRepository(), $this->lists, new \OpenCCK\Test\Support\InMemoryConversationRepository(), static fn(): string => 'openrouter:author/a');
        $models = new \OpenCCK\App\Agent\Model\SuggestModels($this->lists, $texts, static fn(\OpenCCK\Domain\Agent\ModelRef $m): bool => $m->provider === 'openrouter');
        $guest = new Member(9, \OpenCCK\Domain\Entity\MemberType::Human, \OpenCCK\Domain\Entity\Role::reader(), 'Гость');
        self::assertSame(['openrouter:author/a'], $models->of($this->agentOwner), 'the text models while the list is empty');
        self::assertSame([], $models->of($guest), 'no right to models');

        $said = $this->editor->change($this->agentOwner, 'suggest', 'set', ['author/notools', 'author/b']);

        self::assertSame(sprintf(t('settings.saved_live'), 'LLM_SUGGEST_MODELS'), $said);
        self::assertSame(['openrouter:author/notools', 'openrouter:author/b'], $models->of($guest), 'the list is for everyone, and tools are not needed');
        self::assertSame('openrouter:author/b', $models->chosen($guest, 'openrouter:author/b'));
        self::assertNull($models->chosen($guest, 'openrouter:author/a'));
        try {
            $this->editor->change($this->agentOwner, 'suggest', 'add', ['author/nosuch']);
            self::fail('a model the catalog has not');
        } catch (DomainException) {
        }
        $this->editor->change($this->agentOwner, 'suggest', 'set', []);
        self::assertSame([], $this->lists->other('suggest'));
    }

    /** spec: brief/models.md#списки-категорий-в-клиентском-приложении — a model moves one place up; the lists as data */
    public function testAModelMovesUpAndTheListsAreGivenAsData(): void {
        $this->editor->change($this->agentOwner, 'main', 'set', ['author/a', 'author/b', 'author/c']);
        $this->editor->change($this->agentOwner, 'main', 'up', ['author/c']);
        self::assertSame(['openrouter:author/a', 'openrouter:author/c', 'openrouter:author/b'], array_map('strval', $this->lists->of('main')));
        $this->editor->change($this->agentOwner, 'main', 'up', ['author/a']);
        self::assertSame(['openrouter:author/a', 'openrouter:author/c', 'openrouter:author/b'], array_map('strval', $this->lists->of('main')), 'the first stays first');
        $this->editor->change($this->agentOwner, 'main', 'down', ['author/a']);
        self::assertSame(['openrouter:author/c', 'openrouter:author/a', 'openrouter:author/b'], array_map('strval', $this->lists->of('main')), 'a model moves one place down');
        $this->editor->change($this->agentOwner, 'main', 'down', ['author/b']);
        self::assertSame(['openrouter:author/c', 'openrouter:author/a', 'openrouter:author/b'], array_map('strval', $this->lists->of('main')), 'the last stays last');
        $this->editor->change($this->agentOwner, 'main', 'up', ['author/a']);
        try {
            $this->editor->change($this->agentOwner, 'main', 'up', ['author/notools']);
            self::fail('a model not on the list does not move');
        } catch (DomainException $e) {
            self::assertStringContainsString('openrouter:author/notools', $e->getMessage());
        }
        $lists = $this->editor->lists();
        self::assertSame(ModelListEditor::categories(), array_column($lists, 'category'));
        self::assertSame(['category' => 'main', 'setting' => 'LLM_MAIN_MODELS', 'models' => ['openrouter:author/a', 'openrouter:author/c', 'openrouter:author/b']], $lists[1]);
    }

    /** spec: brief/models.md#модель-роли-внутри-списка — the model the owner of the agent put first answers in the role */
    public function testTheModelPutFirstInATextListTakesTheRole(): void {
        $this->roles->set(ModelRole::MAIN, 'author/a', 'the choice of the role', $this->agentOwner, false);

        $said = $this->editor->change($this->agentOwner, ModelRole::MAIN, 'set', ['author/b', 'author/a', 'author/c']);
        self::assertSame('openrouter:author/b', (string) $this->roles->model(ModelRole::MAIN));
        self::assertStringContainsString(sprintf(t('model.lists.role_now'), ModelRole::MAIN, 'openrouter:author/b'), $said, 'and the answer names it');

        $this->editor->change($this->agentOwner, ModelRole::MAIN, 'up', ['author/a']);
        self::assertSame('openrouter:author/a', (string) $this->roles->model(ModelRole::MAIN), 'moved to the first place');
        $this->editor->change($this->agentOwner, ModelRole::MAIN, 'down', ['author/a']);
        self::assertSame('openrouter:author/b', (string) $this->roles->model(ModelRole::MAIN), 'the one that became the first');
    }

    /** spec: brief/models.md#модель-роли-внутри-списка — a change behind the first place leaves a choice made for the role */
    public function testAChangeBehindTheFirstPlaceKeepsTheModelOfTheRole(): void {
        $this->editor->change($this->agentOwner, ModelRole::MAIN, 'set', ['author/a', 'author/b']);
        $this->roles->set(ModelRole::MAIN, 'author/b', 'the choice of the role', $this->agentOwner, true);

        $said = $this->editor->change($this->agentOwner, ModelRole::MAIN, 'add', ['author/c']);
        self::assertSame('openrouter:author/b', (string) $this->roles->model(ModelRole::MAIN));
        self::assertStringContainsString(sprintf(t('model.lists.role_now'), ModelRole::MAIN, 'openrouter:author/b'), $said);
        $this->editor->change($this->agentOwner, ModelRole::MAIN, 'up', ['author/c']);
        self::assertSame('openrouter:author/b', (string) $this->roles->model(ModelRole::MAIN));

        // the same first model named again in a whole list is the word of the owner of the agent too
        $this->editor->change($this->agentOwner, ModelRole::MAIN, 'set', ['author/a', 'author/b']);
        $row = $this->roles->all()[ModelRole::MAIN];
        self::assertSame('openrouter:author/a', (string) $row->model);
        self::assertSame(ModelRole::SET_BY_OWNER, $row->setBy, 'a role fixed by the owner of the agent stays fixed');
    }

    /** spec: brief/models.md#модель-роли-внутри-списка — open conversations follow, also when the old model left the list */
    public function testOpenConversationsFollowTheModelPutFirst(): void {
        // the other roles stand on another model: the conversation is of the main one
        $this->editor->change($this->agentOwner, ModelRole::CHEAP, 'set', ['author/c']);
        $this->editor->change($this->agentOwner, ModelRole::STRONG, 'set', ['author/c']);
        $conversations = new \OpenCCK\Test\Support\InMemoryConversationRepository();
        $conversations->switchModel($conversations->openConversation($this->agentOwner->id, 'telegram', '1'), 'openrouter:author/a');
        $roles = new ModelRoles($this->catalog, $this->catalog, ['openrouter'], new \OpenCCK\App\Agent\Model\RoleConversations($conversations, $this->catalog, new \Psr\Log\NullLogger()), $this->lists);
        $roles->set(ModelRole::MAIN, 'author/a', 'the choice of the role', $this->agentOwner, false);
        $editor = new ModelListEditor($this->settings, $this->lists, $roles);

        $editor->change($this->agentOwner, ModelRole::MAIN, 'set', ['author/b']);
        self::assertSame(['openrouter:author/b'], array_values($conversations->openModels()));
    }

    public function testTheSleepOfMemoryTakesNoModelOfTheKimiSubscription(): void {
        // spec: brief/models.md#подписка-kimi-code-условия-и-лимиты — the subscription is for a living conversation only
        try {
            $this->editor->change($this->agentOwner, 'sleep', 'set', ['kimi:k3']);
            self::fail('a model of the subscription was taken for the sleep');
        } catch (DomainException $e) {
            self::assertStringContainsString('kimi:k3', $e->getMessage());
        }
        self::assertSame([], ModelLists::fromEnv(['MEMORY_SLEEP_MODELS' => 'kimi:k3'], 'author/start')->other('sleep'), 'nor from the settings');
        self::assertSame(['moonshot:kimi-k3'], ModelLists::fromEnv(['MEMORY_SLEEP_MODELS' => 'kimi:k3, moonshot:kimi-k3'], 'author/start')->other('sleep'), 'the platform paid by the token may sleep');
    }

    public function testTheSearchTakesOnlyAModelItCanCall(): void {
        foreach (['claude:claude-opus-5-5', 'chatgpt:gpt-5', 'z-ai/glm-5.3-flash,claude:claude-opus-5-5'] as $list) {
            try {
                $this->editor->change($this->agentOwner, 'search', 'set', explode(',', $list));
                self::fail($list . ' was taken');
            } catch (DomainException $e) {
                self::assertStringContainsString('z-ai/glm-5.3-flash', $e->getMessage(), 'the refusal names what the search takes');
            }
            try {
                $this->settings->set($this->agentOwner, 'WEB_SEARCH_MODELS', $list);
                self::fail('/set took ' . $list);
            } catch (DomainException) {
            }
        }
        self::assertSame(sprintf(t('settings.saved_live'), 'WEB_SEARCH_MODELS'), $this->editor->change($this->agentOwner, 'search', 'set', ['openrouter:z-ai/glm-5.3-flash']));
        self::assertSame(sprintf(t('settings.saved_live'), 'WEB_SEARCH_MODELS'), $this->settings->set($this->agentOwner, 'WEB_SEARCH_MODELS', 'perplexity/sonar'));
        $this->settings->set($this->agentOwner, 'WEB_SEARCH_MODELS', '');
        try {
            $this->editor->change($this->agentOwner, 'search', 'set', ['gemini:gemini-3.8-flash']);
            self::fail('a model of a provider without a key was taken for the search');
        } catch (DomainException $e) {
            self::assertStringContainsString('gemini', $e->getMessage());
            self::assertStringContainsString('openrouter', $e->getMessage(), 'and the refusal names the providers there are');
        }
    }

    public function testTheEditorChecksTheModelsOfATextCategory(): void {
        foreach ([['openrouter:author/missing', 'model.model_roles.modeli_net_v_kataloge_provaydera'], ['author/notools', 'model.model_roles.model_ne_vyzyvaet_instrumenty_a']] as [$model, $why]) {
            try {
                $this->editor->change($this->agentOwner, ModelRole::MAIN, 'add', [$model]);
                self::fail($model . ' was taken');
            } catch (DomainException $e) {
                self::assertStringStartsWith(explode('%', t($why))[0], $e->getMessage());
            }
        }
        self::assertStringStartsWith(sprintf(t('settings.saved_live'), 'LLM_CHEAP_MODELS'), $this->editor->change($this->agentOwner, ModelRole::CHEAP, 'set', ['author/notools']), 'the cheap role calls no tools');
        $this->expectException(DomainException::class);
        $this->editor->change($this->agentOwner, ModelRole::MAIN, 'remove', ['author/a']);
    }

    public function testAModelTheAgentOwnerNamesForARoleJoinsItsList(): void {
        $change = $this->roles->set(ModelRole::MAIN, 'author/b', 'по просьбе владельца', $this->agentOwner, false);

        self::assertSame('openrouter:author/b', (string) $change->model);
        self::assertSame('openrouter:author/b', (string) $this->roles->model(ModelRole::MAIN));
        self::assertTrue($this->lists->allows(ModelRole::MAIN, \OpenCCK\Domain\Agent\ModelRef::parse('author/b')));

        $agent = new Member(2, MemberType::Agent, Role::admin(), 'agent');
        try {
            $this->roles->set(ModelRole::MAIN, 'author/c', 'хочу другую модель', $agent, false);
            self::fail('another member widened the list');
        } catch (DomainException $e) {
            self::assertStringContainsString('LLM_MAIN_MODELS', $e->getMessage());
        }
    }

    public function testTheToolReadsTheProvidersAndTheCatalogWithoutACard(): void {
        // spec: brief/models.md#каталог-провайдеров-для-агента — what to choose from is read, not changed
        $tool = new ModelListTool($this->editor, new \OpenCCK\App\Agent\Model\ModelCatalogView($this->catalog, ['openrouter']));
        $agentOwner = new ToolContext($this->agentOwner->id, 1, $this->agentOwner, new NullCancellation());

        self::assertSame(DangerClass::Read, $tool->danger(['action' => 'providers']));
        self::assertSame(DangerClass::Read, $tool->danger(['action' => 'catalog', 'provider' => 'openrouter']));
        self::assertNull($tool->wideGrant(['action' => 'catalog', 'provider' => 'openrouter']));
        self::assertStringContainsString('- openrouter:', $tool->execute(['action' => 'providers'], $agentOwner)->content);
        $catalog = $tool->execute(['action' => 'catalog', 'provider' => 'openrouter', 'query' => 'author/b'], $agentOwner);
        self::assertFalse($catalog->isError, $catalog->content);
        self::assertStringContainsString('openrouter:author/b', $catalog->content);
        self::assertStringNotContainsString('author/c', $catalog->content);
        self::assertTrue($tool->execute(['action' => 'catalog', 'provider' => 'gemini'], $agentOwner)->isError, 'a provider the agent has not');
    }

    public function testTheToolEditsTheListsOfEveryCategoryOnlyForTheAgentOwner(): void {
        $tool = new ModelListTool($this->editor);
        $agentOwner = new ToolContext($this->agentOwner->id, 1, $this->agentOwner, new NullCancellation());
        $guest = new Member(9, MemberType::Human, Role::user(), null);

        self::assertSame(DangerClass::Read, $tool->danger(['action' => 'list']));
        self::assertSame(DangerClass::Irreversible, $tool->danger(['action' => 'add', 'category' => 'main', 'models' => ['author/b']]));
        self::assertStringContainsString('LLM_MAIN_MODELS: openrouter:author/a', $tool->execute(['action' => 'list'], $agentOwner)->content);

        $this->catalog->replace('openrouter', [...$this->catalog->models('openrouter'), new ModelInfo('author/eyes', 'eyes', 100000, 0.000001, 0.000002, ['text', 'image'], ['text'])]);
        $vision = $tool->execute(['action' => 'set', 'category' => 'vision', 'models' => ['openrouter:author/eyes']], $agentOwner);
        self::assertFalse($vision->isError, $vision->content);
        self::assertSame(sprintf(t('settings.saved_live'), 'MEDIA_VISION_MODELS'), $vision->content, 'a list of media works at once, like a text one');
        self::assertSame('openrouter:author/eyes', $this->settings->current('MEDIA_VISION_MODELS'));

        $added = $tool->execute(['action' => 'add', 'category' => 'strong', 'models' => ['author/c']], $agentOwner);
        self::assertFalse($added->isError);
        self::assertStringContainsString(sprintf(t('model.lists.check_hint'), 'openrouter:author/c'), $added->content, 'a model added to a text category is tried by the check, not by a role');
        self::assertSame(['openrouter:author/a', 'openrouter:author/c'], array_map('strval', $this->lists->of(ModelRole::STRONG)), 'an unfilled list starts from the starting model');
        self::assertTrue($tool->execute(['action' => 'add', 'category' => 'main', 'models' => ['author/b']], new ToolContext(9, 2, $guest, new NullCancellation()))->isError);
    }

    /** spec: brief/models.md#что-выдаёт-модель — a model of OpenRouter stands where what it makes is taken */
    public function testAModelOfMediaStandsOnlyInTheCategoryOfWhatItMakes(): void {
        $this->catalog->replace('openrouter', [
            self::info('author/a'),
            new ModelInfo('heygen/heygen-voice-1-turbo:free', 'HeyGen', null, 0.0, 0.0, ['text'], ['speech']),
            new ModelInfo('alibaba/wan-3.0', 'Wan', null, null, null, ['text', 'image'], ['video']),
            new ModelInfo('openai/whisper-1', 'Whisper', null, 0.0001, 0.0, ['audio'], ['transcription']),
        ]);

        self::assertStringStartsWith(sprintf(t('settings.saved_live'), 'MEDIA_AUDIO_GEN_MODELS'), $this->editor->change($this->agentOwner, 'voice', 'set', ['heygen/heygen-voice-1-turbo:free']));
        self::assertStringStartsWith(sprintf(t('settings.saved_live'), 'MEDIA_SPEECH_MODELS'), $this->editor->change($this->agentOwner, 'speech', 'set', ['openrouter:openai/whisper-1']));
        self::assertStringStartsWith(sprintf(t('settings.saved_live'), 'MEDIA_VIDEO_GEN_MODELS'), $this->editor->change($this->agentOwner, 'film', 'set', ['alibaba/wan-3.0', 'alibaba:wan3.0-video']), 'a model of Alibaba is checked where it is called');
        foreach ([['video', 'alibaba/wan-3.0', 'film'], ['voice', 'openai/whisper-1', 'speech'], ['image', 'heygen/heygen-voice-1-turbo:free', 'voice']] as [$category, $model, $its]) {
            try {
                $this->editor->change($this->agentOwner, $category, 'add', [$model]);
                self::fail($model . ' in ' . $category);
            } catch (DomainException $e) {
                self::assertStringContainsString($its, $e->getMessage(), 'the refusal names the category of the model');
            }
        }
        try {
            $this->editor->change($this->agentOwner, 'voice', 'add', ['heygen/heygen-voice-2']);
            self::fail('a model the catalog has not');
        } catch (DomainException $e) {
            self::assertStringContainsString('heygen/heygen-voice-1-turbo:free', $e->getMessage(), 'a like one of the category is offered');
        }
        try {
            $this->editor->change($this->agentOwner, ModelRole::CHEAP, 'add', ['heygen/heygen-voice-1-turbo:free']);
            self::fail('a speech model in a text role');
        } catch (DomainException $e) {
            self::assertStringContainsString('voice', $e->getMessage());
        }
    }
}
