<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Llm;

use Mercurius\Llm\ModelCatalog\ModelInfo;

/**
 * A subscription is paid ahead: its models cost nothing per token in the choice, as the ones of ChatGPT and Claude;
 * the rest of what the catalog says of them stays.
 *
 * spec: brief/models.md#способ-оплаты-провайдера
 */
final class PaidAhead {
    /**
     * @param list<ModelInfo> $models
     * @return list<ModelInfo>
     */
    public static function catalog(array $models): array {
        return array_map(
            static fn(ModelInfo $m): ModelInfo => new ModelInfo($m->id, $m->name, $m->contextLength, 0.0, 0.0, $m->inputModalities, $m->outputModalities, $m->supportedParameters, $m->maxCompletionTokens, 0.0, 0.0, $m->intelligenceIndex, $m->codingIndex, $m->agenticIndex, $m->reasoningMandatory),
            $models,
        );
    }
}
