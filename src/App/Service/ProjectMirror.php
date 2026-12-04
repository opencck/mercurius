<?php

declare(strict_types=1);

namespace OpenCCK\App\Service;

use Amp\Future;
use Mercurius\Messenger\Channel;
use Mercurius\Messenger\IncomingMessage;
use Mercurius\Messenger\OutgoingMessage;
use OpenCCK\App\Agent\Tool\Guard\SecretMasker;
use OpenCCK\Domain\Entity\MemberStatus;
use Mercurius\Llm\Role as MessageRole;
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
    /** @var array<string, string> place => how it was called the last time someone wrote there */
    private array $labels = [];

    public function __construct(
        private readonly ProjectRepository $projects,
        private readonly MemberRepository $principals,
        private readonly Channel $channel,
        private readonly ?GroupTalkRepository $talk = null,
        private readonly ?RunRepository $runs = null,
        private readonly ?ConversationRepository $conversations = null,
        private readonly ?TranscriptRepository $transcript = null,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {}

    /**
     * Words of a person in a shared place of a project go to the other places. Commands, edits, the bot's own
     * messages, strangers and guests waiting for a decision, and a text that carries a secret stay where they were.
     *
     * @return list<Future<void>> one delivery per place
     */
    public function heard(IncomingMessage $message): array {
        $thread = MessageMeta::topicKey($message);
        $label = self::messengerOf($message->channel) . (($title = $message->topicName ?? $message->chatTitle) === null || $title === '' ? '' : ', ' . $title);
        $this->labels[self::key($message->channel, $message->chatId, $thread)] = $label;
        $text = trim($message->text);
        if ($message->isPrivateChat || $message->isEdited || $message->fromBot || str_starts_with($text, '/') || SecretMasker::carriesSecret($message->text)) {
            return [];
        }
        $who = $this->principals->findByIdentity($message->channel, $message->userId);
        if ($who === null || $who->status !== MemberStatus::Active) {
            return [];
        }
        $files = array_map(static fn(\Mercurius\Messenger\Attachment $a): string => sprintf(t('mirror.file'), $a->fileName), $message->attachments);
        $body = trim($text . ($files === [] ? '' : "\n" . implode("\n", $files)));
        if ($body === '') {
            return [];
        }
        $name = $who->displayName ?? $message->displayName ?? ('#' . $who->id);
        return $this->spread($message->channel, $message->chatId, $thread, static fn(): string => sprintf(t('mirror.said'), $name, $label, $body));
    }

    /**
     * A run in a shared place of a project ended: the other places get the outcome, signed with whose question it
     * answers and where from. Workers and jobs give none here (a job reports through {@see posted()}).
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
            foreach ($this->transcript->runMessages($run->id) as $message) {
                if ($message->role === MessageRole::Assistant && $message->toolCalls === [] && trim($message->content) !== '') {
                    $answer = $message->content;
                }
            }
            if (trim($answer) === '') {
                return [];
            }
            $who = $this->principals->find($run->principalId);
            $name = $who->displayName ?? ('#' . $run->principalId);
            $label = $this->labels[self::key($meta->channel, $meta->chatId, $meta->threadId)] ?? self::messengerOf($meta->channel);
            return $this->spread($meta->channel, $meta->chatId, $meta->threadId, static fn(): string => sprintf(t('mirror.answer'), $name, $label, SecretMasker::mask(trim($answer))));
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
    public function posted(string $channel, string $chatId, string $threadId, string $text): array {
        $label = $this->labels[self::key($channel, $chatId, $threadId)] ?? self::messengerOf($channel);
        return $this->spread($channel, $chatId, $threadId, static fn(): string => sprintf(t('mirror.job'), $label, SecretMasker::mask(trim($text))));
    }

    /**
     * @param \Closure(): string $text the copy, made once for every place
     * @return list<Future<void>>
     */
    private function spread(string $channel, string $chatId, string $threadId, \Closure $text): array {
        $project = $this->projects->active($channel, $chatId, $threadId);
        if ($project === null) {
            return [];
        }
        $others = array_values(array_filter(
            $this->projects->placesOf($project->id),
            static fn(array $p): bool => ($p['channel'] !== $channel || $p['chatId'] !== $chatId || $p['threadId'] !== $threadId) && PlaceKind::shared($p['chatId'], $p['threadId']),
        ));
        if ($others === []) {
            return [];
        }
        $copy = $text();
        $deliveries = [];
        foreach ($others as $place) {
            $deliveries[] = async(function () use ($place, $copy, $project): void {
                $max = ChannelLimits::of($this->channel, $place['chatId'])->maxMessageLength;
                $line = mb_strlen($copy) > $max ? mb_substr($copy, 0, max(1, $max - 1)) . '…' : $copy;
                try {
                    $result = $this->channel->send(new OutgoingMessage($place['chatId'], $line, threadId: $place['threadId'] === '' ? null : $place['threadId']));
                    if (!$result->success) {
                        $this->logger->warning('A place of the project did not take the copy', ['project' => $project->id, 'channel' => $place['channel'], 'error' => $result->errorKind?->value]);
                        return;
                    }
                    $this->talk?->add($place['channel'], $place['chatId'], $place['threadId'], $line);
                } catch (Throwable $e) {
                    $this->logger->warning('A place of the project did not take the copy', ['project' => $project->id, 'channel' => $place['channel'], 'error' => $e->getMessage()]);
                }
            });
        }
        return $deliveries;
    }

    private static function key(string $channel, string $chatId, string $threadId): string {
        return $channel . "\0" . $chatId . "\0" . $threadId;
    }

    private static function messengerOf(string $channel): string {
        return AccountLinks::messenger($channel);
    }
}
