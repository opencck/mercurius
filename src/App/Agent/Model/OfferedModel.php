<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Model;

/**
 * A model a provider of the registry offers, whatever brought it — an MCP server or a neighbour agent: its name, kind,
 * what it reads, its window and price. How it is called is the business of its source.
 *
 * spec: brief/models.md#реестр-провайдеров
 */
final class OfferedModel {
    /**
     * @param list<string> $input what the model reads
     * @param array<string, float> $price usd by unit: mtok_in, mtok_out, call, second
     */
    public function __construct(
        public readonly string $id,
        /** chat, image, voice, film, speech, vision, video, music */
        public readonly string $kind,
        public readonly string $title,
        public readonly array $input,
        public readonly ?int $context,
        public readonly array $price,
        public readonly bool $default = false,
        public readonly bool $tools = true,
        public readonly ?int $maxOutput = null,
        /** who pays for a call as the source said it: key — the one who gives, none — nobody; null — not said, the price tells */
        public readonly ?string $paid = null,
    ) {}
}
