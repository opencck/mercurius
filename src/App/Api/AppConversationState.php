<?php

declare(strict_types=1);

namespace OpenCCK\App\Api;

use Closure;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Infrastructure\Media\SpeechStream;
use OpenCCK\Infrastructure\Media\VoiceprintStream;

/**
 * One live conversation of a device while it lasts: the stream of the utterance under way, the voices beside it, and
 * the counters of the sound (in samples and milliseconds) that cut it into utterances.
 *
 * spec: brief/client-app.md#живой-разговор
 */
final class AppConversationState {
    public ?SpeechStream $speech = null;
    /** samples heard since the conversation opened */
    public int $samples = 0;
    /** the sample the utterance under way starts at */
    public int $from = 0;
    public int $speaking = 0;
    public int $silence = 0;
    public int $quiet = 0;
    /** loud pieces in a row */
    public int $loud = 0;
    /** the last two pieces: the start of the words before a stream opens */
    public string $before = '';
    public string $last = '';
    public string $idle = '';
    /**
     * @var list<string> what other voices said since the member last spoke: the chat shows it, the agent hears it with
     *      the member's next words
     */
    public array $overheard = [];

    /**
     * @param Closure(string, ?string, bool): void $say what the chat shows, what the agent gets when it differs, and
     *        whether the agent answers it (another voice is shown and not answered)
     * @param array<string, string> $names
     * @param ?Closure(string): void $end
     */
    public function __construct(
        public readonly Member $member,
        public readonly int $device,
        public readonly string $chat,
        public readonly string $ref,
        public readonly Closure $say,
        public readonly ?VoiceprintStream $voices,
        public readonly array $names,
        public readonly ?string $own,
        public readonly ?Closure $end,
    ) {}
}
