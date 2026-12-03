<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent\Model;

use OpenCCK\App\Agent\Model\ModuleProviders;
use OpenCCK\App\Agent\Model\ProviderRegistry;
use PHPUnit\Framework\TestCase;

/**
 * A module of this host that serves a model is a provider of it: the whisper module — its model of speech, called while
 * the module answers and given to neighbours like any model.
 *
 * spec: brief/internet.md#модуль-whisper-без-настройки
 */
final class ModuleProvidersTest extends TestCase {
    public function testTheModuleIsAProviderWhileItAnswers(): void {
        $registry = new ProviderRegistry();
        $changes = new \ArrayObject();
        $registry->onChange(static function () use ($changes): void {
            $changes->append(true);
        });

        ModuleProviders::sync($registry, 'whisper', 'small', true, 'speech on this host');
        self::assertSame(ProviderRegistry::MODULE, $registry->source('whisper'));
        self::assertTrue($registry->isAvailable('whisper'));
        $model = $registry->model('whisper', 'small', 'speech');
        self::assertNotNull($model);
        self::assertSame(['audio'], $model->input);
        self::assertCount(1, $changes);

        ModuleProviders::sync($registry, 'whisper', 'small', true, 'speech on this host');
        self::assertCount(1, $changes, 'the same state: nobody is told');

        ModuleProviders::sync($registry, 'whisper', 'small', false, 'speech on this host');
        self::assertSame(ProviderRegistry::MODULE, $registry->source('whisper'), 'known while down');
        self::assertFalse($registry->isAvailable('whisper'));

        $other = new ProviderRegistry();
        ModuleProviders::sync($other, 'whisper', null, true, 'x');
        self::assertNull($other->source('whisper'), 'a module not set up is no provider');
    }
}
