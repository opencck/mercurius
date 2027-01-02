<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Agent;

/**
 * A message added to a run that is under way, until the model gets it.
 *
 * spec: brief/agent-loop.md#запуск-и-цикл
 */
final readonly class SteeringNote {
    public function __construct(
        public string $content,
        /** the message of the messenger it came as; null — not from a messenger (a word of the orchestrator) */
        public ?string $messageId = null,
        public SteeringNoteKind $kind = SteeringNoteKind::Outside,
        /** the member who wrote it; null — not a member, or not known */
        public ?int $authorId = null,
        /** where the outside data in it came from; null — none */
        public ?string $outside = null,
        /** the author's own words, which facts of memory are looked up by */
        public string $own = '',
        /** what people said in it, as the conversation keeps it (MemberWords::said); '' — nobody, null — not told */
        public ?string $words = null,
    ) {}

    /**
     * Whose rights limit a run of this member once the model has read the note; 0 — someone who is no member, null —
     * nobody. Data from outside marks the run instead, unless nothing is known of where it came from.
     *
     * spec: brief/channels.md#права-запуска-в-группе
     */
    public function narrows(int $memberId): ?int {
        return match ($this->kind) {
            SteeringNoteKind::System => null,
            SteeringNoteKind::Member => $this->authorId === $memberId ? null : $this->authorId ?? 0,
            SteeringNoteKind::Outside => $this->authorId === null && $this->outside === null ? 0 : null,
        };
    }

    /** @return list<string> where outside data of the note came from: the marks of the run that takes it */
    public function sources(): array {
        if ($this->outside !== null) {
            return explode(', ', $this->outside);
        }
        return $this->kind === SteeringNoteKind::Outside ? ['steering note'] : [];
    }
}
