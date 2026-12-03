<?php

declare(strict_types=1);

namespace OpenCCK\App\Peer;

use Closure;
use DateTimeImmutable;
use Mercurius\Messenger\Channel;
use Mercurius\Messenger\OutgoingMessage;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Repository\AgentPostRepository;
use Psr\Log\LoggerInterface;

use function Mercurius\I18n\t;

/**
 * An agent of the network writes into a place it may write to: the message goes into the chat or topic from the bot
 * under the header with the agent's name, a note of it goes into the conversation of the place, and the other agents
 * listening to the place or its project hear of it. The agent of the place is not started: its next run there sees the
 * note. A message number already used gets the same answer, not a second message.
 *
 * spec: brief/network.md#сообщения-агента-в-места
 */
final class AgentPosts {
    public const KIND_POST = 'post';
    public const KIND_ASK = 'ask';
    public const TEXT_MAX = 4000;
    public const PER_MINUTE = 20;

    /** @var array<int, list<int>> the moments of the latest messages of each agent */
    private array $hits = [];
    /** @var Closure(): DateTimeImmutable */
    private readonly Closure $now;

    /**
     * @param Closure(AgentPlace, string, Member): void $note writes what the agent said into the conversation of the place
     * @param (Closure(): DateTimeImmutable)|null $now
     */
    public function __construct(
        private readonly AgentPlaces $places,
        private readonly AgentPostRepository $posts,
        private readonly Channel $channel,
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
     * @throws AgentPostRefused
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
            ($this->note)($place, $files === [] ? $text : $text . "\n" . sprintf(t('tool.send_message.with_files'), implode(', ', array_column($files, 'name'))), $agent);
            $this->events->posted($agent, $text, $place, $place->project);
        }
        if ($places === [] && $project !== null) {
            // a project without places in a messenger: only its agents hear of it
            $this->events->posted($agent, $text, null, $project);
        }
        if ($posted === [] && $places !== []) {
            $this->posts->release($agent->id, $messageId);
            throw new AgentPostRefused('the message was not delivered: ' . $failed);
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
            throw new AgentPostRefused('messageId is required, up to 200 characters');
        }
        if ($text === '' && $files === []) {
            throw new AgentPostRefused('text is required');
        }
        if (mb_strlen($text) > self::TEXT_MAX) {
            throw new AgentPostRefused('text is longer than ' . self::TEXT_MAX . ' characters: send it shorter or as a file');
        }
        if (count($files) > A2aFiles::COUNT_MAX) {
            throw new AgentPostRefused('no more than ' . A2aFiles::COUNT_MAX . ' files');
        }
        return [$messageId, $text];
    }

    /**
     * The places a message goes to and the project it was meant for.
     *
     * @param array<array-key, mixed> $params
     * @return array{list<AgentPlace>, ?int}
     */
    public function target(Member $agent, array $params): array {
        $place = isset($params['place']) && (is_string($params['place']) || is_int($params['place'])) ? trim((string) $params['place']) : '';
        $project = isset($params['project']) && (is_string($params['project']) || is_int($params['project'])) ? trim((string) $params['project']) : '';
        if (($place === '') === ($project === '')) {
            throw new AgentPostRefused('name either a place or a project (ListPlaces)');
        }
        if ($place !== '') {
            $found = $this->places->find($agent, $place);
            return $found === null ? throw new AgentPostRefused('this agent may not write to this place (ListPlaces)') : [[$found], $found->project];
        }
        $found = $this->places->ofProject($agent, $project);
        if (is_string($found)) {
            throw new AgentPostRefused($found);
        }
        return [$found[1], $found[0]];
    }

    /** Counts a message against the limit of a minute, or refuses it. */
    public function spend(Member $agent): void {
        $now = ($this->now)()->getTimestamp();
        $recent = array_values(array_filter($this->hits[$agent->id] ?? [], static fn(int $t): bool => $t > $now - 60));
        if (count($recent) >= self::PER_MINUTE) {
            $this->hits[$agent->id] = $recent;
            throw new AgentPostRefused('no more than ' . self::PER_MINUTE . ' messages a minute');
        }
        $recent[] = $now;
        $this->hits[$agent->id] = $recent;
    }

    /**
     * Sends the message and its files into the place under the header with the agent's name; null — sent, else why not.
     *
     * @param list<array{name: string, bytes: string, mediaType?: string}> $files
     */
    public function deliver(Member $agent, AgentPlace $place, string $text, array $files): ?string {
        $thread = $place->threadId === '' ? null : $place->threadId;
        $sent = $this->channel->send(new OutgoingMessage($place->chatId, sprintf(t('peer.post.header'), $agent->displayName ?? '#' . $agent->id) . $text, threadId: $thread));
        if (!$sent->success) {
            $this->logger->notice('A message of an agent was not delivered', ['agent' => $agent->id, 'error' => $sent->error]);
            return $sent->error ?? 'the messenger refused it';
        }
        foreach ($files as $file) {
            $attached = $this->channel->sendFile($place->chatId, $file['name'], $file['bytes'], null, $thread);
            if (!$attached->success) {
                $this->logger->notice('A file of an agent was not delivered', ['agent' => $agent->id, 'error' => $attached->error]);
            }
        }
        return null;
    }

    /** @return list<string> */
    private static function placesIn(string $place): array {
        return $place === '' ? [] : explode(',', $place);
    }
}
