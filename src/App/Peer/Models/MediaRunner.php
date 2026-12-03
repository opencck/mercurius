<?php

declare(strict_types=1);

namespace OpenCCK\App\Peer\Models;

use Amp\Cancellation;
use DomainException;

/**
 * The models of media of this agent, called for a neighbour as its own tools call them: a picture (`image`), speech
 * (`voice`), a video from a description (`film`), a sound read as text (`speech`), a picture or a video read
 * (`vision`, `video`).
 *
 * spec: brief/network.md#виды-моделей-и-файлы-соседа
 */
interface MediaRunner {
    /**
     * @param array<string, mixed> $args the arguments of the kind: prompt, aspect_ratio, text, voice, instructions,
     *        duration, resolution, question; files — list<array{name: string, mime: string, bytes: string}>
     * @return array{text: ?string, files: list<array{name: string, type: string, bytes: string}>, usd: ?float, input?: int, output?: int}
     *         what the model made, what the call cost (null — unknown) and its tokens, when the provider counts them
     * @throws DomainException with why the model did not answer
     * @throws \Amp\CancelledException the call was stopped
     */
    public function run(string $kind, string $ref, array $args, Cancellation $cancellation): array;
}
