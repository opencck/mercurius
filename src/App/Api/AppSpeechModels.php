<?php

declare(strict_types=1);

namespace OpenCCK\App\Api;

use Closure;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Infrastructure\Config\SpeechTraits;

/**
 * The models a member may dictate with: the models of the list of speech and the speech services of this host that
 * answer now, each with its traits — `stream` only where a stream of it can be opened here — and the one the server
 * would take. The choice is the device's; the server only checks a model asked for is on this list.
 *
 * spec: brief/client-app.md#выбор-модели-диктовки
 */
final class AppSpeechModels {
    /**
     * @param Closure(Member): list<string> $candidates the models of speech for the member, in the server's order
     * @param Closure(string): bool $streamable whether a stream of this model can be opened here now
     * @param Closure(): ?string $streamDefault the model the server streams with; null — none
     */
    public function __construct(
        private readonly Closure $candidates,
        private readonly Closure $streamable,
        private readonly Closure $streamDefault,
    ) {}

    /**
     * @return array{models: list<array{id: string, title: string, traits: list<string>}>, default: ?string}
     */
    public function of(Member $m): array {
        $refs = ($this->candidates)($m);
        $stream = ($this->streamDefault)();
        if ($stream !== null && !in_array($stream, $refs, true)) {
            $refs[] = $stream;
        }
        $models = [];
        foreach ($refs as $ref) {
            $traits = array_values(array_filter(
                SpeechTraits::of($ref),
                fn(string $t): bool => $t !== SpeechTraits::STREAM || ($this->streamable)($ref),
            ));
            if ($traits === []) {
                continue;
            }
            $models[] = ['id' => $ref, 'title' => self::title($ref), 'traits' => $traits];
        }
        return ['models' => $models, 'default' => $stream ?? ($refs[0] ?? null)];
    }

    /**
     * The traits of a model on the member's list; null — not on it.
     *
     * @return ?list<string>
     */
    public function traitsOf(Member $m, string $ref): ?array {
        foreach ($this->of($m)['models'] as $model) {
            if ($model['id'] === $ref) {
                return $model['traits'];
            }
        }
        return null;
    }

    /**
     * A model as a person reads it: `model (provider)`; a name of OpenRouter without its provider
     * (`author/model:free`) stays as it is.
     */
    public static function title(string $ref): string {
        return preg_match('~^([a-z][a-z0-9_-]*):(.+)$~', $ref, $parts) === 1 ? $parts[2] . ' (' . $parts[1] . ')' : $ref;
    }
}
