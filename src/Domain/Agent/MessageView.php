<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Agent;

/**
 * What a user message of the history is: the words of a member, a note of the application or an assignment, and the
 * blocks the application put after the words.
 *
 * spec: brief/agent-loop.md#вид-сообщения-для-модели
 */
final class MessageView {
    public const MEMBER = 'member';
    public const SYSTEM = 'system';
    public const ASSIGNMENT = 'assignment';

    /**
     * @param list<string> $blocks in the order of the text
     * @param list<int> $authors members whose words may be in the text besides the member of the run; 0 — someone unknown
     */
    public function __construct(public readonly string $kind, public readonly array $blocks = [], public readonly array $authors = []) {}

    public static function system(): self {
        return new self(self::SYSTEM);
    }

    public static function assignment(): self {
        return new self(self::ASSIGNMENT);
    }

    public function toJson(): string {
        return json_encode(['kind' => $this->kind, 'blocks' => $this->blocks] + ($this->authors === [] ? [] : ['authors' => $this->authors]), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
}
