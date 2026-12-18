<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Service;

use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\App\Agent\Model\ModelRoles;
use Mercurius\Llm\ModelCatalog\ModelInfo;
use OpenCCK\Test\Support\AgentStack;
use OpenCCK\Test\Support\InMemoryModelStores;
use OpenCCK\Test\Support\ScriptedLlm;

/**
 * spec: brief/self-improvement.md#самоулучшение — /models shows the roles and their history, rollback brings one back
 */
final class ModelsCommandTest extends AsyncTestCase {
    public function testTheAgentOwnerSeesTheHistoryAndRollsARoleBack(): void {
        $stack = new AgentStack(new ScriptedLlm([]));
        $agentOwner = $stack->members->ensureAgentOwner('telegram', '42', 'Owner');
        $stores = new InMemoryModelStores();
        $stores->replace('openrouter', [
            new ModelInfo('x/tools', 'tools', 100_000, 0.0000001, 0.0000004, ['text'], ['text'], ['tools']),
            new ModelInfo('x/other', 'other', 100_000, 0.0000001, 0.0000004, ['text'], ['text'], ['tools']),
        ]);
        $roles = new ModelRoles($stores, $stores);
        $roles->seed();
        $stack->chat->useModelRoles($roles);
        $roles->set('cheap', 'openrouter:x/tools', 'первая модель для простого', $agentOwner, false);
        $roles->set('cheap', 'openrouter:x/other', 'вторая модель для сравнения', $agentOwner, false);

        $stack->say('/models');
        $list = implode("\n", $stack->messenger->texts('send'));
        self::assertStringContainsString('cheap: openrouter:x/other', $list);
        self::assertStringContainsString('#1 cheap → openrouter:x/tools', $list);

        $stack->say('/models rollback 1');
        self::assertSame('openrouter:x/tools', (string) $roles->model('cheap'));
        self::assertStringContainsString('#1', $stack->messenger->texts('send')[1] ?? '');

        $lists = static fn(): int => count(array_filter($stack->messenger->texts('send'), static fn(string $t): bool => str_contains($t, 'cheap: openrouter')));
        $before = $lists();
        $stack->say('/models', '77');
        self::assertSame($before, $lists(), 'someone else does not get the list');
    }

    /** spec: brief/models.md#списки-категорий-в-клиентском-приложении — /models changes a list as the tool model_list does */
    public function testTheAgentOwnerChangesTheListOfACategoryByTheCommand(): void {
        $stack = new AgentStack(new ScriptedLlm([]));
        $agentOwner = $stack->members->ensureAgentOwner('telegram', '42', 'Owner');
        $stores = new InMemoryModelStores();
        $stores->replace('openrouter', [new ModelInfo('x/paint', 'paint', null, null, null, ['text'], ['image'], [])]);
        $settings = new \OpenCCK\App\Settings\SettingsService(
            new \OpenCCK\Test\Support\InMemorySettingRepository(),
            new \OpenCCK\App\Vault\Vault(new \OpenCCK\Test\Support\InMemorySecretRepository(), random_bytes(32)),
            [], static fn(array $env): ?string => null, static fn(): \OpenCCK\Domain\Entity\Member => $agentOwner,
        );
        $lists = \OpenCCK\App\Agent\Model\ModelLists::live(static fn(string $setting): ?string => $settings->current($setting), 'openrouter:x/paint');
        $roles = new ModelRoles($stores, $stores, ['openrouter'], null, $lists);
        $stack->chat->useModelRoles($roles);
        $stack->chat->useModelLists(new \OpenCCK\App\Agent\Model\ModelListEditor($settings, $lists, $roles));

        $stack->say('/models add image openrouter:x/paint');
        self::assertSame('openrouter:x/paint', $settings->current('MEDIA_IMAGE_MODELS'));
        $stack->say('/models lists');
        self::assertStringContainsString('image — MEDIA_IMAGE_MODELS: openrouter:x/paint', $stack->messenger->texts('send')[1] ?? '');
        $stack->say('/models remove image openrouter:x/paint');
        self::assertSame('', (string) $settings->current('MEDIA_IMAGE_MODELS'));
        $stack->say('/models add image openrouter:x/paint', '77');
        self::assertSame('', (string) $settings->current('MEDIA_IMAGE_MODELS'), 'someone else changes nothing');
    }

    public function testARoleWhoseModelThePlanLacksSaysSo(): void {
        // spec: brief/models.md#модель-вне-плана-подписки
        $stack = new AgentStack(new ScriptedLlm([]));
        $agentOwner = $stack->members->ensureAgentOwner('telegram', '42', 'Owner');
        $stores = new InMemoryModelStores();
        $stores->replace('openrouter', [new ModelInfo('x/tools', 'tools', 100_000, 0.0000001, 0.0000004, ['text'], ['text'], ['tools'])]);
        $roles = new ModelRoles($stores, $stores);
        $roles->seed();
        $roles->set('cheap', 'openrouter:x/tools', 'первая модель для простого', $agentOwner, false);
        $until = time() + 3600;
        $pauses = new \OpenCCK\App\Agent\Model\ProviderPauses();
        $pauses->pause('openrouter:x/tools', $until, \OpenCCK\App\Agent\Model\ProviderPauses::PLAN);
        $stack->chat->useModelRoles($roles, $pauses);

        $stack->say('/models');

        self::assertStringContainsString(sprintf(\Mercurius\I18n\t('model.lists.paused_plan'), 'openrouter:x/tools', gmdate('Y-m-d H:i', $until) . ' UTC'), implode("\n", $stack->messenger->texts('send')));
    }
}
