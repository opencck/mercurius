<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Model;

/**
 * A module of this host that serves a model is a provider of it in the registry: seen in the list of providers, called
 * by `<module>:<model>`, given to peers like a model of any provider. While the module is down the provider stays
 * known and is not called.
 *
 * spec: brief/internet.md#сервис-whisper-без-настройки
 */
final class ModuleProviders {
    /**
     * @param ?string $model the model of the module; null — the module is not set up and is no provider
     */
    public static function sync(ProviderRegistry $registry, string $name, ?string $model, bool $up, string $about): void {
        if ($model === null) {
            return;
        }
        $models = [new OfferedModel($model, 'speech', ucfirst($name) . ' ' . $model, ['audio'], null, [], true, false, paid: 'none')];
        if ($up) {
            $registry->add($name, ProviderRegistry::MODULE, 'module:' . $name, $about, $models);
            return;
        }
        $registry->known($name, ProviderRegistry::MODULE, 'module:' . $name, $about, $models, 'the module does not answer');
    }
}
