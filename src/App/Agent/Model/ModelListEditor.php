<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Model;

use DomainException;
use InvalidArgumentException;
use OpenCCK\App\Settings\SettingsService;
use OpenCCK\Domain\Agent\ModelRef;
use OpenCCK\Domain\Agent\ModelRole;
use OpenCCK\Domain\Entity\Member;

use function Mercurius\I18n\t;

/**
 * The owner's lists of models by category, changed in the dialog: the agent adds, removes or replaces models at the
 * owner's word. A model of a text category is checked as for a role; the lists are settings, so a text list works at
 * once and the others after a restart, as their settings do.
 *
 * spec: brief/models.md#кто-меняет-списки
 */
final class ModelListEditor {
    /** `up` — each named model one place nearer the start (spec: brief/models.md#списки-категорий-в-клиентском-приложении) */
    public const ACTIONS = ['add', 'remove', 'set', 'up', 'down'];
    /** models in one list at most: the agent chooses among them, a long list is a list nobody reads */
    public const MAX = 20;
    /** what a model of a provider of an MCP must do to stand in a category */
    public const KIND_OF = [
        ModelRole::CHEAP => 'chat', ModelRole::MAIN => 'chat', ModelRole::STRONG => 'chat', ModelLists::FALLBACK_CATEGORY => 'chat', 'sleep' => 'chat', ModelLists::SUGGEST => 'chat',
        'image' => 'image', 'voice' => 'voice', 'film' => 'film', 'speech' => 'speech', 'vision' => 'vision', 'video' => 'video',
    ];

    public function __construct(
        private readonly SettingsService $settings,
        private readonly ModelLists $lists,
        private readonly ModelRoles $roles,
        private readonly ?ProviderPauses $pauses = null,
    ) {}

    /** @return list<string> the categories: the text roles, the fallback one, then the others */
    public static function categories(): array {
        return [...array_keys(ModelLists::TEXT), ModelLists::FALLBACK_CATEGORY, ...array_keys(ModelLists::OTHER)];
    }

    public static function setting(string $category): ?string {
        return ModelLists::TEXT[$category] ?? ($category === ModelLists::FALLBACK_CATEGORY ? ModelLists::FALLBACK : null) ?? ModelLists::OTHER[$category] ?? null;
    }

    /** Every category: its setting and its models now. */
    public function show(): string {
        $lines = [];
        foreach (ModelLists::TEXT as $role => $setting) {
            $lines[] = sprintf('%s — %s: %s', $role, $setting, implode(', ', array_map('strval', $this->lists->of($role))));
        }
        $fallback = $this->lists->fallback();
        $lines[] = sprintf('%s — %s: %s', ModelLists::FALLBACK_CATEGORY, ModelLists::FALLBACK, $fallback === [] ? '—' : implode(', ', array_map('strval', $fallback)));
        foreach (ModelLists::OTHER as $category => $setting) {
            $models = $this->lists->other($category);
            // spec: brief/internet.md#модели-речи-и-их-признаки — a model of speech is shown with what it can do
            $shown = $category === 'speech' ? array_map(\OpenCCK\Infrastructure\Config\SpeechTraits::label(...), $models) : $models;
            $line = sprintf('%s — %s: %s', $category, $setting, $shown === [] ? '—' : implode(', ', $shown));
            // spec: brief/internet.md#сервис-whisper-без-настройки — an empty list of speech while the module answers is
            //       the module recognising speech, not "no speech": the agent asked what it uses is not left to guess
            $local = $models === [] && $category === 'speech' && $this->localSpeech !== null ? ($this->localSpeech)() : null;
            if ($local !== null) {
                $line .= ' ' . sprintf(t('model.lists.local_speech'), \OpenCCK\Infrastructure\Config\SpeechTraits::label($local));
            }
            $given = $models === [] ? $this->ofPeers(self::KIND_OF[$category] ?? '') : [];
            if ($given !== []) {
                $line .= ' ' . sprintf(t('model.lists.from_peers'), implode(', ', $given));
            }
            $lines[] = $line;
            if ($category === 'speech' && $this->speechStream !== null) {
                $lines[] = sprintf(t('model.lists.speech_traits'), ($this->speechStream)() ?? '—');
            }
        }
        return implode("\n", $lines);
    }

    /** @var (\Closure(): ?string)|null the model of the speech module of this host while it answers */
    private ?\Closure $localSpeech = null;

    /** @var (\Closure(): ?string)|null */
    private ?\Closure $speechStream = null;

    /**
     * spec: brief/internet.md#модели-речи-и-их-признаки
     *
     * @param \Closure(): ?string $speechStream the model that recognises a dictation while it is spoken now, else null
     */
    public function useSpeechStream(\Closure $speechStream): void {
        $this->speechStream = $speechStream;
    }

    /** @param \Closure(): ?string $localSpeech the model of the speech module of this host while it answers, else null */
    public function useLocalSpeech(\Closure $localSpeech): void {
        $this->localSpeech = $localSpeech;
    }

    /** how many models of peers an empty category names: enough to choose, short enough to read */
    private const HINTED = 5;

    /**
     * The models of a kind the peers reachable now gave this agent: an empty category names them, so the agent
     * asked for speech or a picture learns where to take a model instead of refusing.
     *
     * spec: brief/network.md#принимающая-сторона
     * @return list<string>
     */
    private function ofPeers(string $kind): array {
        $registry = $this->roles->registry();
        $found = [];
        foreach ($registry === null || $kind === '' ? [] : $registry->all() as $provider => $about) {
            if ($about['source'] !== ProviderRegistry::PEER || !$about['available']) {
                continue;
            }
            foreach ($about['models'] as $model) {
                if ($model->kind === $kind) {
                    $found[] = $provider . ':' . $model->id;
                }
            }
        }
        return count($found) > self::HINTED ? [...array_slice($found, 0, self::HINTED), '…'] : $found;
    }

    /**
     * @param list<string> $models
     * @return string what the settings said: works at once or after a restart
     * @throws DomainException with what is wrong
     */
    public function change(Member $sender, string $category, string $action, array $models): string {
        if (!$sender->isAgentOwner()) {
            throw new DomainException(t('model.lists.owner_only'));
        }
        $setting = self::setting($category);
        if ($setting === null) {
            throw new DomainException(sprintf(t('model.lists.no_category'), $category, implode(', ', self::categories())));
        }
        if (!in_array($action, self::ACTIONS, true)) {
            throw new DomainException(sprintf(t('model.lists.no_action'), $action));
        }
        $text = isset(ModelLists::TEXT[$category]);
        $fallback = $category === ModelLists::FALLBACK_CATEGORY;
        $asked = [];
        foreach ($models as $model) {
            $model = trim($model);
            if ($model === '') {
                continue;
            }
            if ($text || $fallback || $category === ModelLists::SUGGEST) {
                try {
                    $ref = ModelRef::parse($model);
                } catch (InvalidArgumentException) {
                    throw new DomainException(t('model.model_roles.model_ukazyvaetsya_kak_provayder_identif'));
                }
                // removing does not need the model to be callable now: a model gone from the catalog leaves too
                // a fallback model answers in a conversation of any role: it is checked as the main one; a suggestion
                // calls no tools: its model is checked as the cheap one
                if ($action !== 'remove') {
                    $this->roles->check(match (true) {
                        $fallback => ModelRole::MAIN,
                        $category === ModelLists::SUGGEST => ModelRole::CHEAP,
                        default => $category,
                    }, $ref);
                }
                $model = (string) $ref;
            }
            $asked[$model] = true;
        }
        $asked = array_keys($asked);
        if ($category === 'sleep' && $action !== 'remove') {
            foreach ($asked as $model) {
                if (ModelLists::interactiveOnly($model)) {
                    throw new DomainException(sprintf(t('model.lists.sleep_interactive_only'), $model));
                }
            }
        }
        $chat = $this->checkMcp($category, $action, $asked);
        // spec: brief/models.md#что-выдаёт-модель — a model of OpenRouter makes what its category takes
        if ($action !== 'remove' && in_array($category, ['vision', 'image', 'speech', 'voice', 'video', 'film'], true)) {
            foreach ($asked as $model) {
                $this->roles->checkMedia($category, $model);
            }
        }
        // spec: brief/models.md#модели-поиска — a model of the search whose provider has no key would leave no search at all
        if ($category === 'search') {
            foreach ($asked as $model) {
                $provider = \OpenCCK\Infrastructure\Config\SearchSettings::providerOf($model);
                if ($provider !== null && !in_array($provider, $this->roles->providers(), true)) {
                    throw new DomainException(sprintf(t('model.lists.search_no_key'), $model, $provider, implode(', ', array_intersect(\OpenCCK\Infrastructure\Config\SearchSettings::MODEL_PROVIDERS, $this->roles->providers())) ?: '—'));
                }
            }
        }
        $now = match (true) {
            $text => array_map('strval', $this->lists->of($category)),
            $fallback => array_map('strval', $this->lists->fallback()),
            default => $this->lists->other($category),
        };
        $next = match ($action) {
            'add' => array_values(array_unique([...$now, ...$asked])),
            'remove' => array_values(array_diff($now, $asked)),
            'up' => self::raised($now, $asked),
            'down' => array_reverse(self::raised(array_reverse($now), $asked)),
            default => $asked,
        };
        if ($text && $next === []) {
            throw new DomainException(sprintf(t('model.lists.text_not_empty'), $category));
        }
        if (count($next) > self::MAX) {
            throw new DomainException(sprintf(t('model.lists.too_many'), self::MAX));
        }
        $was = $text ? $this->roles->model($category) : null;
        $said = $this->settings->set($sender, $setting, implode(',', $next));
        $this->lists->forget();
        if ($was !== null) {
            // spec: brief/models.md#модель-роли-внутри-списка — the model put first takes the role; a change behind the first
            //      place leaves it, and the answer says which one the role takes now, so nobody tells the owner a guess
            if ($action === 'set' || (in_array($action, ['up', 'down'], true) && $next[0] !== ($now[0] ?? null))) {
                try {
                    $this->roles->takeFirst($category, $was, $sender);
                } catch (DomainException $e) {
                    $said .= "\n" . $e->getMessage();
                }
            }
            $said .= "
" . sprintf(t('model.lists.role_now'), $category, (string) $this->roles->model($category));
        }
        if ($action !== 'remove') {
            // spec: brief/models.md#модель-вне-плана-подписки — kept on the list, but unavailable now
            foreach ($asked as $model) {
                $warning = $this->pauses?->planWarning($model);
                $said .= $warning === null ? '' : "\n" . $warning;
            }
        }
        if ($text && $action !== 'remove') {
            // a name without a provider is a model paid by the token; the agent is told when the subscription has the same
            foreach ($asked as $model) {
                $same = $this->roles->bySubscription(ModelRef::parse($model));
                if ($same !== []) {
                    $said .= "\n" . sprintf(t('model.lists.by_subscription'), $model, implode(', ', $same));
                }
            }
        }
        // spec: brief/skills-mcp.md#провайдеры-моделей-от-mcp — a text model of an MCP sees the whole conversation
        return $chat ? $said . "
" . t('model.catalog.chat_risk') : $said;
    }

    /**
     * Each of the named models one place nearer the start; a model not on the list is refused.
     *
     * @param list<string> $list
     * @param list<string> $named
     * @return list<string>
     */
    private static function raised(array $list, array $named): array {
        foreach ($named as $model) {
            $at = array_search($model, $list, true);
            if ($at === false) {
                throw new DomainException(sprintf(t('model.lists.not_listed'), $model));
            }
            if ($at > 0) {
                [$list[$at - 1], $list[$at]] = [$list[$at], $list[$at - 1]];
            }
        }
        return array_values($list);
    }

    /**
     * Every category with its setting and its models in order, as the section of management shows them.
     *
     * spec: brief/models.md#списки-категорий-в-клиентском-приложении
     *
     * @return list<array{category: string, setting: string, models: list<string>}>
     */
    public function lists(): array {
        $out = [];
        foreach (self::categories() as $category) {
            $models = match (true) {
                isset(ModelLists::TEXT[$category]) => array_map('strval', $this->lists->of($category)),
                $category === ModelLists::FALLBACK_CATEGORY => array_map('strval', $this->lists->fallback()),
                default => $this->lists->other($category),
            };
            $out[] = ['category' => $category, 'setting' => (string) self::setting($category), 'models' => $models];
        }
        return $out;
    }

    /** A model of a provider of the registry: of an MCP server or of a peer, by the prefix of its name. */
    public static function ofRegistry(string $name): bool {
        return str_starts_with($name, \OpenCCK\App\Mcp\McpModelProviders::PREFIX) || str_starts_with($name, ProviderRegistry::PEER . '-');
    }

    /**
     * A model of a provider of the registry (an MCP, a peer) stands only in a category its kind fits, and only
     * while its provider is known. A text model of either sees the whole conversation.
     *
     * spec: brief/network.md#принимающая-сторона
     *
     * spec: brief/skills-mcp.md#провайдеры-моделей-от-mcp
     *
     * @param list<string> $models
     * @return bool whether a text model of an MCP is put in
     * @throws DomainException
     */
    private function checkMcp(string $category, string $action, array $models): bool {
        $chat = false;
        $registry = $this->roles->registry();
        foreach ($models as $name) {
            if (!self::ofRegistry($name) || $action === 'remove') {
                continue;
            }
            [$provider, $id] = explode(':', $name, 2) + [1 => ''];
            $need = self::KIND_OF[$category] ?? null;
            $model = $need === null ? null : $registry?->model($provider, $id, $need);
            $model ??= $registry?->model($provider, $id);
            if ($model === null) {
                $known = $registry === null ? [] : array_keys($registry->all());
                throw new DomainException(sprintf(t('model.lists.mcp_unknown'), $name, implode(', ', $known) ?: '—'));
            }
            if ($need !== $model->kind) {
                $fit = array_keys(array_filter(self::KIND_OF, static fn(string $kind): bool => $kind === $model->kind));
                throw new DomainException(sprintf(t('model.lists.mcp_kind'), $name, $model->kind, $category, implode(', ', $fit) ?: '—'));
            }
            $chat = $chat || $model->kind === 'chat';
        }
        return $chat;
    }
}
