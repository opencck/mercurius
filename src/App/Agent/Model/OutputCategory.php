<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Model;

use Mercurius\Llm\ModelCatalog\ModelInfo;

/**
 * Which category of media a model of the catalog belongs to by what it outputs: pictures — image, speech — voice,
 * video — film, a text heard in audio — speech. A model of OpenRouter put in one of these categories must output its
 * kind: a model of video generation in the category of video understanding would never be called right.
 *
 * spec: brief/models.md#категории-моделей
 */
final class OutputCategory {
    /** the category => what its models output */
    public const OUTPUT = ['image' => 'image', 'voice' => 'speech', 'film' => 'video', 'speech' => 'transcription'];

    /** The media category the model makes; null — it writes text or makes nothing a category takes. */
    public static function of(ModelInfo $model): ?string {
        foreach (self::OUTPUT as $category => $output) {
            if ($model->outputs($output)) {
                return $category;
            }
        }
        return null;
    }

    /**
     * Whether the model fits the category: the media ones by their output; vision and video — a model that writes text
     * and reads that input. The text categories are checked as roles.
     */
    public static function fits(string $category, ModelInfo $model): bool {
        if (isset(self::OUTPUT[$category])) {
            // speech is heard by a speech-to-text model: /audio/transcriptions serves only them
            return $model->outputs(self::OUTPUT[$category]);
        }
        return match ($category) {
            'vision' => $model->writesText() && in_array('image', $model->inputModalities, true),
            'video' => $model->writesText() && in_array('video', $model->inputModalities, true),
            default => true,
        };
    }
}
