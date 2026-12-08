<?php

declare(strict_types=1);

namespace OpenCCK\App\Peer;

use Closure;
use DateTimeImmutable;
use Mercurius\Llm\Role as MessageRole;
use Mercurius\Messenger\Messenger;
use Mercurius\Messenger\IncomingMessage;
use Mercurius\Messenger\OutgoingMessage;
use OpenCCK\App\Agent\Tool\Guard\SecretMasker;
use OpenCCK\App\Agent\Tool\Guard\UntrustedWrapper;
use OpenCCK\Domain\Agent\RunStatus;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Peer\A2aTask;
use OpenCCK\Domain\Repository\PeerPostRepository;
use OpenCCK\Domain\Repository\ConversationRepository;
use OpenCCK\Domain\Repository\PeerRepository;
use OpenCCK\Domain\Repository\RunRepository;
use OpenCCK\Domain\Repository\TranscriptRepository;
use Psr\Log\LoggerInterface;

use function Mercurius\I18n\t;

/**
 * An agent of the network writes into a place it may write to: the message goes into the chat or topic from the bot
 * under the header with the agent's name, a note of it goes into the conversation of the place, and the other agents
 * listening to the place or its project hear of it. The agent of the place is not started: its next run there sees the
 * note. A message number already used gets the same answer, not a second message.
 *
 * A question goes into the place the same way and then starts the agent of the place in the conversation of the place
 * on behalf of the asking agent, its words wrapped as outside data; the question is an A2A task that the run closes
 * with its answer. The run knows its question by the number of the task in the line the server puts before the words.
 *
 * spec: brief/network.md#сообщения-агента-в-места
 */
final class PeerPosts {
    public const KIND_POST = 'post';
    public const KIND_ASK = 'ask';
    public const TEXT_MAX = 4000;
    public const PER_MINUTE = 20;
    public const OPEN_ASKS = 5;

    /** @var array<int, list<int>> the moments of the latest messages of each agent */
    private array $hits = [];
    /** @var Closure(): DateTimeImmutable */
    private readonly Closure $now;

    /**
     * @param Closure(PeerPlaceAccess, string, Member): void $note writes what the agent said into the conversation of the place
     * @param (Closure(): DateTimeImmutable)|null $now
     */
    public function __construct(
        private readonly PeerPlaceAccesses $places,
        private readonly PeerPostRepository $posts,
        private readonly Messenger $messenger,
        private readonly ProjectEvents $events,
        private readonly Closure $note,
        private readonly LoggerInterface $logger,
        ?Closure $now = null,
    ) {
        $this->now = $now ?? static fn(): DateTimeImmutable => new DateTimeImmutable();
    }

    /**
     * PostMessage: {place | project, text, messageId}; the files come already read from the message.
     *
     * @param array<array-key, mixed> $params
     * @param list<array{name: string, bytes: string, mediaType?: string}> $files
     * @return array{posted: list<string>}
     * @throws PeerPostRefused
     */
    public function post(Member $agent, array $params, array $files = []): array {
        [$messageId, $text] = $this->checked($agent, $params, $files);
        $done = $this->posts->find($agent->id, $messageId);
        if ($done !== null) {
            return ['posted' => self::placesIn($done['place'])];
        }
        [$places, $project] = $this->target($agent, $params);
        $this->spend($agent);
        if (!$this->posts->claim($agent->id, $messageId, self::KIND_POST)) {
            return ['posted' => self::placesIn($this->posts->find($agent->id, $messageId)['place'] ?? '')];
        }
        $posted = [];
        $failed = '';
        foreach ($places as $place) {
            $why = $this->deliver($agent, $place, $text, $files);
            if ($why !== null) {
                $failed = $why;
                continue;
            }
            $posted[] = $place->id;
            $words = $files === [] ? $text : $text . "\n" . sprintf(t('tool.send_message.with_files'), implode(', ', array_column($files, 'name')));
            // in the history of the place the words of the agent are outside data, as in a question: a forged note is data
            ($this->note)($place, UntrustedWrapper::wrap('agent:' . ($agent->displayName ?? '#' . $agent->id), mb_substr(SecretMasker::mask($words), 0, 2000)), $agent);
            $this->events->posted($agent, $text, $place, $place->project);
        }
        if ($places === [] && $project !== null) {
            // a project without places in a messenger: only its agents hear of it
            $this->events->posted($agent, $text, null, $project);
        }
        if ($posted === [] && $places !== []) {
            $this->posts->release($agent->id, $messageId);
            throw new PeerPostRefused('the message was not delivered: ' . $failed);
        }
        $this->posts->settle($agent->id, $messageId, implode(',', $posted));
        $this->logger->info('An agent of the network posted into places', ['agent' => $agent->id, 'places' => count($posted)]);
        return ['posted' => $posted];
    }

    /**
     * The message number and the text of a message, or why it does not go.
     *
     * @param array<array-key, mixed> $params
     * @param list<array{name: string, bytes: string, mediaType?: string}> $files
     * @return array{string, string}
     */
    public function checked(Member $agent, array $params, array $files): array {
        $messageId = isset($params['messageId']) && is_string($params['messageId']) ? trim($params['messageId']) : '';
        $text = isset($params['text']) && is_string($params['text']) ? trim($params['text']) : '';
        if ($messageId === '' || strlen($messageId) > 200) {
            throw new PeerPostRefused('messageId is required, up to 200 characters');
        }
        if ($text === '' && $files === []) {
            throw new PeerPostRefused('text is required');
        }
        if (mb_strlen($text) > self::TEXT_MAX) {
            throw new PeerPostRefused('text is longer than ' . self::TEXT_MAX . ' characters: send it shorter or as a file');
        }
        if (count($files) > A2aFiles::COUNT_MAX) {
            throw new PeerPostRefused('no more than ' . A2aFiles::COUNT_MAX . ' files');
        }
        return [$messageId, $text];
    }

    /**
     * The places a message goes to and the project it was meant for.
     *
     * @param array<array-key, mixed> $params
     * @return array{list<PeerPlaceAccess>, ?int}
     */
    public function target(Member $agent, array $params): array {
        $place = isset($params['place']) && (is_string($params['place']) || is_int($params['place'])) ? trim((string) $params['place']) : '';
        $project = isset($params['project']) && (is_string($params['project']) || is_int($params['project'])) ? trim((string) $params['project']) : '';
        if (($place === '') === ($project === '')) {
            throw new PeerPostRefused('name either a place or a project (ListPlaces)');
        }
        if ($place !== '') {
            $found = $this->places->find($agent, $place);
            return $found === null ? throw new PeerPostRefused('this agent may not write to this place (ListPlaces)') : [[$found], $found->project];
        }
        $found = $this->places->ofProject($agent, $project);
        if (is_string($found)) {
            throw new PeerPostRefused($found);
        }
        return [$found[1], $found[0]];
    }

    /** Counts a message against the limit of a minute, or refuses it. */
    public function spend(Member $agent): void {
        $now = ($this->now)()->getTimestamp();
        $recent = array_values(array_filter($this->hits[$agent->id] ?? [], static fn(int $t): bool => $t > $now - 60));
        if (count($recent) >= self::PER_MINUTE) {
            $this->hits[$agent->id] = $recent;
            throw new PeerPostRefused('no more than ' . self::PER_MINUTE . ' messages a minute');
        }
        $recent[] = $now;
        $this->hits[$agent->id] = $recent;
    }

    /**
     * Sends the message and its files into the place under the header with the agent's name; null — sent, else why not.
     *
     * @param list<array{name: string, bytes: string, mediaType?: string}> $files
     */
    public function deliver(Member $agent, PeerPlaceAccess $place, string $text, array $files, bool $asks = false): ?string {
        $thread = $place->threadId === '' ? null : $place->threadId;
        // spec: brief/network.md#сообщения-агента-в-места — the header tells people a question (the agent answers it
        //       here) from a message (nobody answers it)
        $header = t($asks ? 'peer.ask.header' : 'peer.post.header');
        $sent = $this->messenger->send(new OutgoingMessage($place->chatId, sprintf($header, $agent->displayName ?? '#' . $agent->id) . $text, threadId: $thread));
        if (!$sent->success) {
            $this->logger->notice('A message of an agent was not delivered', ['agent' => $agent->id, 'error' => $sent->error]);
            return $sent->error ?? 'the messenger refused it';
        }
        foreach ($files as $file) {
            $attached = $this->messenger->sendFile($place->chatId, $file['name'], $file['bytes'], null, $thread);
            if (!$attached->success) {
                $this->logger->notice('A file of an agent was not delivered', ['agent' => $agent->id, 'error' => $attached->error]);
            }
        }
        return null;
    }

    private ?PeerRepository $peers = null;
    private ?RunRepository $runs = null;
    private ?TranscriptRepository $transcript = null;
    private ?ConversationRepository $conversations = null;
    /** @var (Closure(Member, IncomingMessage, int, bool, ?string): void)|null */
    private ?Closure $submit = null;
    /** @var (Closure(A2aTask, string): void)|null */
    private ?Closure $told = null;

    /**
     * What questions need: the tasks, the runs and their words, the conversations of places, how a run is started and
     * how the asking agent learns its question was answered.
     *
     * @param Closure(Member, IncomingMessage, int, bool, ?string): void $submit starts a run of the question, as RunScheduler::submitApart
     * @param Closure(A2aTask, string): void $told tells the asking agent over its live connections
     */
    public function useAsks(PeerRepository $peers, RunRepository $runs, TranscriptRepository $transcript, ConversationRepository $conversations, Closure $submit, Closure $told): void {
        [$this->peers, $this->runs, $this->transcript, $this->conversations, $this->submit, $this->told] = [$peers, $runs, $transcript, $conversations, $submit, $told];
    }

    /**
     * AskMessage: {place | project, text, messageId}. The task of the question, or null when the project has no places:
     * then the question is a task of the project, as SendMessage with metadata.project.
     *
     * @param array<array-key, mixed> $params
     * @param list<array{name: string, bytes: string, mediaType?: string}> $files
     * @param list<string> $path the chain of the task, this agent included
     * @throws PeerPostRefused
     */
    public function ask(Member $agent, array $params, array $files, int $depth, array $path): ?A2aTask {
        [$peers, $submit, $conversations] = [$this->peers, $this->submit, $this->conversations];
        if ($peers === null || $submit === null || $conversations === null) {
            throw new PeerPostRefused('questions in places are not available');
        }
        [$messageId, $text] = $this->checked($agent, $params, $files);
        $done = $this->posts->find($agent->id, $messageId);
        if ($done !== null) {
            $task = $done['taskId'] === null ? null : $peers->task($done['taskId']);
            return $task ?? throw new PeerPostRefused('this messageId was used for a message, not a question');
        }
        [$places, $project] = $this->target($agent, $params);
        if ($places === [] && $project !== null) {
            return null;
        }
        if (count($places) > 1) {
            throw new PeerPostRefused('the project has several places, name one of them: ' . implode(', ', array_map(static fn(PeerPlaceAccess $p): string => $p->id . ' (' . $p->title . ')', $places)));
        }
        $open = array_filter($this->posts->asks($agent->id, 50), fn(string $id): bool => $peers->task($id)?->state === A2aTask::WORKING);
        if (count($open) >= self::OPEN_ASKS) {
            throw new PeerPostRefused('no more than ' . self::OPEN_ASKS . ' open questions: wait for an answer (GetTask)');
        }
        $place = $places[0] ?? throw new PeerPostRefused('there is no place to ask in (ListPlaces)');
        if (!$place->asks()) {
            throw new PeerPostRefused('questions are not taken in a private chat: post there instead');
        }
        $this->spend($agent);
        if (!$this->posts->claim($agent->id, $messageId, self::KIND_ASK)) {
            $taken = $this->posts->find($agent->id, $messageId)['taskId'] ?? null;
            return ($taken === null ? null : $peers->task($taken)) ?? throw new PeerPostRefused('this question is being asked');
        }
        $why = $this->deliver($agent, $place, $text, $files, true);
        if ($why !== null) {
            $this->posts->release($agent->id, $messageId);
            throw new PeerPostRefused('the question was not delivered: ' . $why);
        }
        $taskId = 'task-' . bin2hex(random_bytes(8));
        $peers->createTask($taskId, $agent->id, 'ask-' . $taskId, $messageId, A2aTask::WORKING, $depth, $path);
        $this->posts->settle($agent->id, $messageId, $place->id, $taskId);
        $name = $agent->displayName ?? '#' . $agent->id;
        $words = $files === [] ? $text : $text . "\n" . sprintf(t('tool.send_message.with_files'), implode(', ', array_column($files, 'name')));
        // the line with the task stands outside the frame: inside it the words of the agent are data, a number there is not believed
        $body = sprintf(t('peer.ask.marker'), $taskId) . "\n" . UntrustedWrapper::wrap('agent:' . $name, $words);
        $conversation = $conversations->openConversation($agent->id, $place->messenger, $place->chatId, $place->threadId);
        $now = ($this->now)();
        $submit($agent, new IncomingMessage(
            $place->messenger,
            $place->chatId,
            '',
            null,
            $name,
            $body,
            '0',
            null,
            !\OpenCCK\App\Service\PlaceKind::shared($place->chatId),
            $now,
            'ask-' . $taskId,
            $place->threadId === '' ? null : $place->threadId,
        ), $conversation, false, 'agent:' . $name);
        $this->logger->info('An agent of the network asked in a place', ['agent' => $agent->id, 'task' => $taskId]);
        return $peers->task($taskId);
    }

    /**
     * A run ended: the questions it carried (lines with a task outside the frames of outside data) are answered with its
     * last words, or fail when it did not end well.
     */
    public function finished(int $runId): void {
        $run = $this->runs?->find($runId);
        [$peers, $transcript] = [$this->peers, $this->transcript];
        if ($run === null || $run->parentRunId !== null || $transcript === null || $peers === null) {
            return;
        }
        $messages = $transcript->runMessages($runId);
        $answer = '';
        foreach ($messages as $message) {
            if ($message->role === MessageRole::Assistant && $message->toolCalls === [] && trim($message->content) !== '') {
                $answer = $message->content;
            }
        }
        foreach (self::askedIn($messages) as $taskId) {
            $task = $peers->task($taskId);
            if ($task === null) {
                continue;
            }
            if ($task->state !== A2aTask::WORKING || !str_starts_with($task->contextId, 'ask-')) {
                continue;
            }
            [$state, $result] = $run->status === RunStatus::Done && trim($answer) !== ''
                ? [A2aTask::COMPLETED, SecretMasker::forAgents(trim($answer))]
                : [A2aTask::FAILED, 'the agent of the place did not answer: the run ended ' . $run->status->value];
            $peers->updateTask($taskId, $state, $runId, $result);
            if ($this->told !== null) {
                ($this->told)($task, $state);
            }
        }
    }

    /**
     * The questions a run carries: lines with a task outside the frames of outside data, in the messages of people.
     *
     * @param list<\Mercurius\Llm\Message> $messages
     * @return list<string> task ids
     */
    public static function askedIn(array $messages): array {
        $marker = '~^' . str_replace('%s', '(task-[0-9a-f]{16})', preg_quote(t('peer.ask.marker'), '~')) . '~mu';
        $asked = [];
        foreach ($messages as $message) {
            if ($message->role !== MessageRole::User) {
                continue;
            }
            $outside = preg_replace('~<untrusted-data\b.*?</untrusted-data>~su', '', $message->content) ?? '';
            // messages that came together are joined into one: a question may start any line of it
            if (preg_match_all($marker, $outside, $m) > 0) {
                array_push($asked, ...$m[1]);
            }
        }
        return array_values(array_unique($asked));
    }

    /** @return list<string> */
    private static function placesIn(string $place): array {
        return $place === '' ? [] : explode(',', $place);
    }
}
