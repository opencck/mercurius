<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Settings;

use Amp\NullCancellation;
use Amp\PHPUnit\AsyncTestCase;
use DomainException;
use OpenCCK\App\Agent\Tool\Self\SettingsTool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Service\SettingsCommands;
use OpenCCK\App\Settings\Restarter;
use OpenCCK\App\Settings\SettingsService;
use OpenCCK\App\Vault\Vault;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use OpenCCK\Test\Support\InMemorySecretRepository;
use OpenCCK\Test\Support\InMemorySettingRepository;

final class SettingsTest extends AsyncTestCase {
    private InMemorySettingRepository $store;
    private Vault $vault;
    private Member $agentOwner;
    private SettingsService $settings;

    protected function setUp(): void {
        parent::setUp();
        $this->store = new InMemorySettingRepository();
        $this->vault = new Vault(new InMemorySecretRepository(), random_bytes(32));
        $members = new InMemoryMemberRepository();
        $this->agentOwner = $members->ensureAgentOwner('telegram', '42', 'Owner');
        $agentOwner = $this->agentOwner;
        $this->settings = new SettingsService(
            $this->store,
            $this->vault,
            ['OPENROUTER_API_KEY' => 'sk-env', 'QUIET_HOURS' => '23-8', 'TELEGRAM_BOT_TOKEN' => 't'],
            // the start checks: a bad zone does not start
            static fn(array $env): ?string => isset($env['AGENT_OWNER_TIMEZONE']) && $env['AGENT_OWNER_TIMEZONE'] === 'Mars/Base' ? 'AGENT_OWNER_TIMEZONE is invalid' : null,
            static fn(): Member => $agentOwner,
        );
    }

    public function testStoredSettingsGoOverEnvAndSecretsLiveInTheVault(): void {
        $this->settings->set($this->agentOwner, 'QUIET_HOURS', '0-7');
        $this->settings->set($this->agentOwner, 'brave_search_api_key', 'brave-secret');

        $env = $this->settings->overlay();
        self::assertSame('0-7', $env['QUIET_HOURS']);
        self::assertSame('brave-secret', $env['BRAVE_SEARCH_API_KEY']);
        self::assertSame('sk-env', $env['OPENROUTER_API_KEY'], '.env stays the base');
        self::assertSame(['value' => null, 'secret' => true], $this->store->settings['BRAVE_SEARCH_API_KEY']);
        self::assertSame('brave-secret', $this->vault->reveal('setting.BRAVE_SEARCH_API_KEY', $this->agentOwner));

        $text = $this->settings->text();
        self::assertStringContainsString('BRAVE_SEARCH_API_KEY = задан (диалог)', $text);
        self::assertStringContainsString('OPENROUTER_API_KEY = задан (.env)', $text);
        self::assertStringContainsString('QUIET_HOURS = 0-7 (диалог)', $text);
        self::assertStringNotContainsString('brave-secret', $text);
        self::assertStringNotContainsString('sk-env', $text);
    }

    public function testAnUnsetLimitShowsTheValueInEffect(): void {
        $text = $this->settings->text();
        // spec: brief/operations.md#настройки-агента — the agent sees the number it works with, so it can double it
        // spec: brief/agent-loop.md#значения-по-умолчанию — the default limits: 750 turns, 5 million tokens, 8 hours
        self::assertStringContainsString('AGENT_TOKEN_BUDGET = 5000000 (по умолчанию)', $text);
        self::assertStringContainsString('AGENT_MAX_TURNS = 750 (по умолчанию)', $text);
        self::assertStringContainsString('AGENT_RUN_TIMEOUT = 28800 (по умолчанию)', $text);
        self::assertStringContainsString('AGENT_SUBAGENT_MAX_TURNS = 375 (по умолчанию)', $text);
        self::assertStringContainsString('SEARXNG_URL = — (по умолчанию)', $text, 'a setting without a default stays empty');
    }

    public function testTheDefaultsShownAreTheOnesTheAgentStartsWith(): void {
        $agent = \OpenCCK\Infrastructure\Config\AgentSettings::fromEnv([]);
        $defaults = \OpenCCK\App\Settings\SettingsCatalog::DEFAULTS;
        self::assertSame((string) $agent->maxTurns, $defaults['AGENT_MAX_TURNS']);
        self::assertSame((string) $agent->tokenBudget, $defaults['AGENT_TOKEN_BUDGET']);
        self::assertSame((string) $agent->runTimeout, $defaults['AGENT_RUN_TIMEOUT']);
        self::assertSame((string) $agent->toolTimeout, $defaults['AGENT_TOOL_TIMEOUT']);
        self::assertSame((string) $agent->approvalTimeout, $defaults['AGENT_APPROVAL_TIMEOUT']);
        self::assertSame((string) $agent->subagentMaxTurns, $defaults['AGENT_SUBAGENT_MAX_TURNS']);
        self::assertSame((string) $agent->subagentTokenBudget, $defaults['AGENT_SUBAGENT_TOKEN_BUDGET']);
        self::assertSame((string) $agent->maxSubagentsPerRun, $defaults['AGENT_MAX_SUBAGENTS_PER_RUN']);
        foreach (array_keys($defaults) as $key) {
            self::assertTrue(\OpenCCK\App\Settings\SettingsCatalog::has($key), $key);
        }
    }

    /** spec: brief/client-app.md#места-мессенджеров-в-клиентском-приложении — the feed of places is the history of places in the client app */
    public function testTheFeedOfPlacesIsKeptForEverByDefault(): void {
        $defaults = (new \ReflectionClassConstant(\OpenCCK\App\Settings\SettingsCatalog::class, 'DEFAULTS'))->getValue();
        self::assertIsArray($defaults);
        self::assertSame('0', $defaults['PLACE_FEED_DAYS'] ?? null);
    }

    public function testAValueThatWouldStopTheStartIsRefusedAndEmptyGoesBackToEnv(): void {
        try {
            $this->settings->set($this->agentOwner, 'AGENT_OWNER_TIMEZONE', 'Mars/Base');
            self::fail('a bad zone is refused');
        } catch (DomainException $e) {
            self::assertStringContainsString('агент не запустится', $e->getMessage());
        }
        self::assertSame([], $this->store->settings);

        foreach ([['NO_SUCH', 'x'], ['AGENT_MAX_TURNS', 'много'], ['MEMORY_HRR_WEIGHT', 'half']] as [$key, $value]) {
            try {
                $this->settings->set($this->agentOwner, $key, $value);
                self::fail($key);
            } catch (DomainException) {
            }
        }

        $this->settings->set($this->agentOwner, 'QUIET_HOURS', '0-7');
        self::assertStringContainsString('сброшена', $this->settings->set($this->agentOwner, 'QUIET_HOURS', ''));
        self::assertSame('23-8', $this->settings->overlay()['QUIET_HOURS']);
    }

    public function testTheToolTakesSecretsByNameAndWaitsForTheAgentOwner(): void {
        $restarter = new Restarter();
        $tool = new SettingsTool($this->settings, $restarter);
        $context = new ToolContext(1, 1, $this->agentOwner, new NullCancellation());

        self::assertSame(DangerClass::Read, $tool->danger(['action' => 'list']));
        self::assertSame(DangerClass::Irreversible, $tool->danger(['action' => 'set']));
        self::assertSame(DangerClass::Irreversible, $tool->danger(['action' => 'restart']));

        self::assertTrue($tool->execute(['action' => 'set', 'key' => 'TAVILY_API_KEY', 'value' => 'tvly-in-dialog'], $context)->isError, 'a key never goes through the dialog');
        self::assertTrue($tool->execute(['action' => 'set', 'key' => 'TAVILY_API_KEY', 'secret' => 'missing'], $context)->isError);
        $this->vault->put('tavily', 'token', 'tvly-value', $this->agentOwner);
        self::assertFalse($tool->execute(['action' => 'set', 'key' => 'TAVILY_API_KEY', 'secret' => 'tavily'], $context)->isError);
        self::assertSame('tvly-value', $this->settings->overlay()['TAVILY_API_KEY']);

        $guest = (new InMemoryMemberRepository())->ensureAgentOwner('telegram', '43', 'x');
        $notAgentOwner = new Member($guest->id + 1, $guest->type, \OpenCCK\Domain\Entity\Role::user(), 'Гость');
        self::assertTrue($tool->execute(['action' => 'list'], new ToolContext(1, 1, $notAgentOwner, new NullCancellation()))->isError);

        $tool->execute(['action' => 'restart'], $context);
        \Amp\delay(1.1);
        self::assertTrue($restarter->requested()->isComplete(), 'the restart comes a second later');
    }

    public function testACommandWithAKeyIsKnownToCarryASecret(): void {
        self::assertTrue(SettingsCommands::carriesSecret(' openai_api_key sk-xyz'));
        self::assertFalse(SettingsCommands::carriesSecret('OPENAI_API_KEY'));
        self::assertFalse(SettingsCommands::carriesSecret('QUIET_HOURS 0-7'));
        $commands = new SettingsCommands($this->settings, new Restarter());
        self::assertStringContainsString('QUIET_HOURS сохранена', $commands->set($this->agentOwner, 'QUIET_HOURS 0-7'));
        self::assertStringContainsString('/set <ключ> <значение>', $commands->show('время'));
    }

    public function testAStoredKeyNoLongerKnownIsNamedAndCanBeRemoved(): void {
        // spec: brief/operations.md#настройки-агента — a key renamed or removed in a release is not applied and not hidden
        $this->store->set('OLD_LIMIT', '5', false, null);
        $this->settings->set($this->agentOwner, 'QUIET_HOURS', '0-7');

        self::assertSame(['OLD_LIMIT'], $this->settings->unknown());
        self::assertArrayNotHasKey('OLD_LIMIT', $this->settings->overlay(), 'an unknown key is not applied');

        self::assertSame(sprintf(\Mercurius\I18n\t('settings.unknown_removed'), 'OLD_LIMIT'), $this->settings->set($this->agentOwner, 'old_limit', ''));
        self::assertSame([], $this->settings->unknown());
        self::assertArrayHasKey('QUIET_HOURS', $this->store->all(), 'the known ones stay');
    }

    /** spec: brief/models.md#тариф-ключа-gemini */
    public function testTheBillingOfTheGeminiKeyIsOneOfThreeWordsAndWorksAtOnce(): void {
        self::assertSame('auto', $this->settings->current('GEMINI_BILLING'));
        self::assertSame(sprintf(\Mercurius\I18n\t('settings.saved_live'), 'GEMINI_BILLING'), $this->settings->set($this->agentOwner, 'gemini_billing', 'free'));
        self::assertSame('free', $this->settings->current('GEMINI_BILLING'));
        try {
            $this->settings->set($this->agentOwner, 'GEMINI_BILLING', 'cheap');
            self::fail('only auto, free and paid');
        } catch (\DomainException $e) {
            self::assertSame(\Mercurius\I18n\t('settings.settings_catalog.gemini_billing'), $e->getMessage());
        }
        // what the application saw itself lies in the same store and is not a setting left by an old release
        $this->store->set(\OpenCCK\App\Agent\Model\GeminiBilling::SEEN, '{"tier":"free","closed":[]}', false, null);
        self::assertSame([], $this->settings->unknown());
    }

    public function testEveryListOfModelsWorksAtOnce(): void {
        // spec: brief/models.md#когда-список-начинает-действовать — a list of models is read at each use: no restart is promised
        foreach ([...array_values(\OpenCCK\App\Agent\Model\ModelLists::TEXT), ...array_values(\OpenCCK\App\Agent\Model\ModelLists::OTHER), \OpenCCK\App\Agent\Model\ModelLists::FALLBACK] as $setting) {
            self::assertContains($setting, \OpenCCK\App\Settings\SettingsCatalog::LIVE, $setting);
        }
    }
}
