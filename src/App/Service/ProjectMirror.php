<?php

declare(strict_types=1);

namespace OpenCCK\App\Service;

use Amp\Future;
use Mercurius\Messenger\Messenger;
use Mercurius\Messenger\IncomingMessage;
use Mercurius\Messenger\OutgoingMessage;
use Mercurius\Messenger\ParseMode;
use Mercurius\Llm\MessageRole;
use OpenCCK\App\Agent\Tool\Guard\SecretMasker;
use OpenCCK\App\Peer\ProjectEvents;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Repository\ConversationRepository;
use OpenCCK\Domain\Repository\GroupTalkRepository;
use OpenCCK\Domain\Repository\MemberRepository;
use OpenCCK\Domain\Repository\ProjectRepository;
use OpenCCK\Domain\Repository\RunRepository;
use OpenCCK\Domain\Repository\TranscriptRepository;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

use function Amp\async;
use function Mercurius\I18n\t;

/**
 * A project bound to several places (topics, groups, later channels of Slack) gets everything in each: the words of
 * people, the outcome of the agent's answer, the outcomes of jobs. The run stays where the question was asked; the
 * other places get a copy from the bot, which no messenger hands back as an incoming message, so nothing goes round.
 * Each place is written to on its own: a slow or gone place holds nobody. The copy is also kept as the observed talk of
 * the place, so the next run there sees it as data of the group.
 *
 * spec: brief/channels.md#поток-проекта-в-нескольких-местах
 */
final class ProjectMirror {
    /** files of one message copied to the other places: a whole album */
    private const FILES_MAX = 10;
    /** the files of one message held in the memory together, bytes */
    private const TOTAL_MAX = 100_000_000;
    /** the largest file copied, bytes */
    private const FILE_MAX = 20_000_000;

    /** @var array<string, string> place => how it was called the last time someone wrote there */
    private array $labels = [];

    public function __construct(
        private readonly ProjectRepository $projects,
        private readonly MemberRepository $members,
        private readonly Messenger $messenger,
        private readonly ?GroupTalkRepository $talk = null,
        private readonly ?RunRepository $runs = null,
        private readonly ?ConversationRepository $conversations = null,
        private readonly ?TranscriptRepository $transcript = null,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {}

    /**
     * Whether a place takes part in the mirror of its project: as it was told, else by its kind — a shared chat of the
     * client app is a conversation of the project of its own, a place of a messenger shows the stream of the project.
     *
     * spec: brief/channels.md#зеркало-места
     */
    public function mirrors(string $messenger, string $chatId, string $threadId = ''): bool {
        return $this->projects->mirrorOf($messenger, $chatId, $threadId) ?? self::byDefault($messenger);
    }

    /** The mirror of a place no one told about: off for a chat of the client app, on for a place of a messenger. */
    public static function byDefault(string $messenger): bool {
        return $messenger !== \Mercurius\Messenger\Websocket\WebsocketMessenger::NAME;
    }

    /**
     * Words of a person in a shared place of a project go to the other places. Commands, edits, the bot's own
     * messages, visitors and guests waiting for a decision, and a text that carries a secret stay where they were.
     *
     * @return list<Future<void>> one delivery per place
     */
    public function heard(IncomingMessage $message): array {
        // the message is handled on whatever happens here: a copy never stops the place it came from
        try {
            $thread = MessageMeta::topicKey($message);
            // a name and a title are the sender's words: one line, so they cannot fake another sender there
            $title = MessageMeta::inline($message->topicName ?? $message->chatTitle ?? '', 80);
            $label = self::messengerOf($message->messenger) . ($title === '' ? '' : ', ' . $title);
            $this->labels[self::key($message->messenger, $message->chatId, $thread)] = $label;
            $text = trim($message->text);
            if ($message->isPrivateChat || $message->isEdited || $message->fromBot || str_starts_with($text, '/') || SecretMasker::carriesSecret($message->text)) {
                return [];
            }
            $sender = $this->members->findByMessengerAccount($message->messenger, $message->userId);
            if ($sender === null || $sender->status !== MemberStatus::Active) {
                return [];
            }
            $files = array_map(static fn(\Mercurius\Messenger\Attachment $a): string => sprintf(t('mirror.file'), MessageMeta::inline($a->fileName, 120)), $message->attachments);
            $body = trim($text . ($files === [] ? '' : "\n" . implode("\n", $files)));
            if ($body === '') {
                return [];
            }
            $name = MessageMeta::inline($sender->displayName ?? $message->displayName ?? ('#' . $sender->id), 80);
            return $this->spread($message->messenger, $message->chatId, $thread, null, static fn(): string => sprintf(t('mirror.said'), $name, $label, $body), $message->attachments, outsider: $message->forwarded);
        } catch (Throwable $e) {
            $this->logger->warning('Words were not copied to the places of the project', ['channel' => $message->messenger, 'error' => $e->getMessage()]);
            return [];
        }
    }

    /**
     * A run in a shared place of a project ended: the other places get the outcome, signed with whose question it
     * answers and where from. Subagents and jobs give none here (a job reports through {@see posted()}).
     *
     * @return list<Future<void>>
     */
    public function finished(int $runId): array {
        if ($this->runs === null || $this->conversations === null || $this->transcript === null) {
            return [];
        }
        try {
            $run = $this->runs->find($runId);
            $meta = $run === null || $run->parentRunId !== null ? null : $this->conversations->meta($run->conversationId);
            if ($run === null || $meta === null || !PlaceKind::shared($meta->chatId, $meta->threadId)) {
                return [];
            }
            $answer = '';
            $asked = '';
            foreach ($this->transcript->runMessages($run->id) as $message) {
                if ($message->role === MessageRole::User && $asked === '') {
                    $asked = $message->content;
                }
                if ($message->role === MessageRole::Assistant && $message->toolCalls === [] && trim($message->content) !== '') {
                    $answer = $message->content;
                }
            }
            // a silent turn showed nothing in its place and shows nothing elsewhere; the marker itself is never shown
            $answer = trim($answer);
            if (str_starts_with($answer, '[SILENT]')) {
                $answer = trim(substr($answer, strlen('[SILENT]')));
            }
            // spec: brief/network.md#потоки-мест-для-агентов — an exchange about a secret does not leave its place
            if ($answer === '' || ProjectEvents::carriedSecret($asked)) {
                return [];
            }
            $target = $this->members->find($run->memberId);
            $name = MessageMeta::inline($target->displayName ?? ('#' . $run->memberId), 80);
            $label = $this->labels[self::key($meta->messenger, $meta->chatId, $meta->threadId)] ?? self::messengerOf($meta->messenger);
            return $this->spread($meta->messenger, $meta->chatId, $meta->threadId, null, static fn(): string => sprintf(t('mirror.answer'), $name, $label, SecretMasker::mask($answer)));
        } catch (Throwable $e) {
            $this->logger->warning('The answer was not copied to the places of the project', ['run' => $runId, 'error' => $e->getMessage()]);
            return [];
        }
    }

    /**
     * Something the agent wrote into one place of a project (the outcome of a job) goes to the other places too.
     *
     * @return list<Future<void>>
     */
    public function posted(int $projectId, string $chatId, string $threadId, string $text): array {
        try {
            // the place is found among the places of the job's project: a private chat or a place of another project
            // is not where the report came from, and its messenger is the one of that place
            $place = null;
            foreach ($this->projects->placesOf($projectId) as $candidate) {
                if ($candidate['chatId'] === $chatId && $candidate['threadId'] === $threadId) {
                    $place = $candidate;
                }
            }
            if ($place === null) {
                return [];
            }
            $messenger = $place['messenger'];
            $label = $this->labels[self::key($messenger, $chatId, $threadId)] ?? self::messengerOf($messenger);
            return $this->spread($messenger, $chatId, $threadId, $projectId, static fn(): string => sprintf(t('mirror.job'), $label, SecretMasker::mask(trim($text))), mode: ParseMode::Markdown);
        } catch (Throwable $e) {
            $this->logger->warning('A job report was not copied to the places of the project', ['project' => $projectId, 'error' => $e->getMessage()]);
            return [];
        }
    }

    /**
     * @param int|null $projectId the project the copy must come from; null — the one bound to the place
     * @param \Closure(): string $text the copy, made once for every place
     * @param list<\Mercurius\Messenger\Attachment> $attachments files of the person: taken once and sent after the line
     * @param ParseMode $mode Markdown only for what the model wrote: the words of people go as they are
     * @param bool $outsider a forwarded text stays somebody else's where it is copied (spec: brief/agent-loop.md#чужое-сообщение-в-группе)
     * @return list<Future<void>>
     */
    private function spread(string $messenger, string $chatId, string $threadId, ?int $projectId, \Closure $text, array $attachments = [], ParseMode $mode = ParseMode::Plain, bool $outsider = false): array {
        // spec: brief/channels.md#поток-проекта-в-нескольких-местах — a private chat with an active project is not a place
        if (!PlaceKind::shared($chatId, $threadId)) {
            return [];
        }
        $project = $this->projects->active($messenger, $chatId, $threadId);
        if ($project === null || ($projectId !== null && $project->id !== $projectId)) {
            return [];
        }
        // a thread of a channel without topics is that channel: the copy does not go back where it came from
        $here = PlaceKind::placeThread($chatId, $threadId);
        // spec: brief/channels.md#зеркало-места — a place out of the mirror neither gives nor takes
        if (!$this->mirrors($messenger, $chatId, $here)) {
            return [];
        }
        $others = array_values(array_filter(
            $this->projects->placesOf($project->id),
            fn(array $p): bool => ($p['messenger'] !== $messenger || $p['chatId'] !== $chatId || $p['threadId'] !== $here) && PlaceKind::shared($p['chatId'], $p['threadId'])
                && $this->mirrors($p['messenger'], $p['chatId'], $p['threadId']),
        ));
        if ($others === []) {
            return [];
        }
        $copy = $text();
        $files = $this->take($chatId, $attachments);
        $deliveries = [];
        foreach ($others as $place) {
            $deliveries[] = async(function () use ($place, $copy, $project, $files, $mode, $outsider): void {
                try {
                    $max = MessengerLimits::of($this->messenger, $place['chatId'])->maxMessageLength;
                    $line = mb_strlen($copy) > $max ? mb_substr($copy, 0, max(1, $max - 1)) . '…' : $copy;
                    $result = $this->messenger->send(new OutgoingMessage($place['chatId'], $line, parseMode: $mode, threadId: $place['threadId'] === '' ? null : $place['threadId']));
                    if (!$result->success) {
                        $this->logger->warning('A place of the project did not take the copy', ['project' => $project->id, 'channel' => $place['messenger'], 'error' => $result->errorKind?->value]);
                        return;
                    }
                    $this->talk?->add($place['messenger'], $place['chatId'], $place['threadId'], $line, outsider: $outsider);
                    foreach ($files as [$name, $bytes]) {
                        if (strlen($bytes) > MessengerLimits::of($this->messenger, $place['chatId'])->uploadLimitBytes) {
                            continue;
                        }
                        $sent = $this->messenger->sendFile($place['chatId'], $name, $bytes, null, $place['threadId'] === '' ? null : $place['threadId']);
                        if (!$sent->success) {
                            $this->logger->notice('A file did not reach a place of the project', ['project' => $project->id, 'channel' => $place['messenger'], 'error' => $sent->errorKind?->value]);
                        }
                    }
                } catch (Throwable $e) {
                    $this->logger->warning('A place of the project did not take the copy', ['project' => $project->id, 'channel' => $place['messenger'], 'error' => $e->getMessage()]);
                }
            });
        }
        return $deliveries;
    }

    /**
     * The files of a message, taken from its messenger once for every place: up to ten, each up to 20 MB and
     * 100 MB together; a file that cannot be taken stays only a line of the copy.
     *
     * @param list<\Mercurius\Messenger\Attachment> $attachments
     * @return list<array{string, string}> name and bytes
     */
    private function take(string $chatId, array $attachments): array {
        $files = [];
        $total = 0;
        $most = min(self::FILE_MAX, MessengerLimits::of($this->messenger, $chatId)->downloadLimitBytes);
        foreach (array_slice($attachments, 0, self::FILES_MAX) as $attachment) {
            $limit = min($most, self::TOTAL_MAX - $total);
            if ($limit <= 0) {
                break;
            }
            if ($attachment->size !== null && $attachment->size > $limit) {
                continue;
            }
            try {
                $bytes = $this->messenger->download($attachment->fileId, $limit);
            } catch (Throwable $e) {
                $this->logger->notice('A file of a place was not taken', ['error' => $e::class]);
                continue;
            }
            if ($bytes !== null && $bytes !== '') {
                $total += strlen($bytes);
                $files[] = [$attachment->fileName, $bytes];
            }
        }
        return $files;
    }

    private static function key(string $messenger, string $chatId, string $threadId): string {
        return (string) new \OpenCCK\Domain\Messenger\Place($messenger, $chatId, $threadId);
    }

    private static function messengerOf(string $messenger): string {
        return AccountLinks::messengerTitle($messenger);
    }
}
