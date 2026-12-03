<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Media;

use Amp\Cancellation;
use DomainException;

/**
 * Media models of the providers of the registry — of an MCP server or of a neighbour: a picture, speech, a video from a
 * description; reading a picture, a video or a sound. The categories of media hold them like any other model; the
 * source calls them its own way. Files of a request come as the MCP contract passes them: name, type, bytes in base64.
 *
 * spec: brief/models.md#реестр-провайдеров
 */
interface RegistryMedia {
    /** Whether the model named by $ref is of a provider of this source. */
    public function owns(string $ref): bool;

    /**
     * Calls a model of a kind and gives its answer: text, files, and the price of the call (null — unknown); a model of
     * a neighbour also tells what the call cost the neighbour (remote).
     *
     * @param array<string, mixed> $args the arguments of the kind
     * @return array{text: string, files: list<array{name: string, type: string, bytes: string}>, cost: ?float, remote?: ?float, input?: int, output?: int}
     * @throws DomainException with why the model did not answer
     */
    public function call(string $ref, string $kind, array $args, Cancellation $cancellation): array;
}
