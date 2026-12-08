<?php

declare(strict_types=1);

namespace OpenCCK\App\Service;

use DomainException;
use Mercurius\Messenger\Messenger;
use Mercurius\Messenger\ForumMessenger;
use Mercurius\Messenger\OutgoingMessage;
use OpenCCK\Domain\Agent\ConversationMeta;
use OpenCCK\Domain\Group\Group;
use OpenCCK\Domain\Project\Project;
use OpenCCK\Domain\Repository\GroupRepository;
use OpenCCK\Domain\Repository\ProjectRepository;
use Psr\Log\LoggerInterface;

use function Mercurius\I18n\t;

/**
 * In a forum every project has a topic of its own. A project started in the forum gets a new topic (or the topic it was
 * started in, when that one has no project yet); a finished project closes its topic and a return reopens it; a topic
 * someone opened becomes a draft project. Topic changes are writes: they go without a card and are logged.
 *
 * spec: brief/channels.md#форум-темы--проекты
 * ref: references/hermes-agent/plugins/platforms/telegram/adapter.py@e96221fa:L2297-L2330 (_create_dm_topic) — a topic
 *      that cannot be created (not a forum, no rights) is logged and the work goes on without it; hermes maps topics to
 *      sessions by name in its config, we map them to projects in the base
 */
final class ForumTopics {
    public function __construct(
        private readonly Messenger $messenger,
        private readonly GroupRepository $groups,
        private readonly ProjectRepository $projects,
        private readonly LoggerInterface $logger,
    ) {}

    /** After a project was created in a conversation; a line for the agent, '' when the chat is not a forum. */
    public function created(Project $project, ConversationMeta $meta): string {
        // spec: brief/channels.md#форум-темы--проекты — topics are an optional part of a channel
        if (!$this->messenger instanceof ForumMessenger || !$this->forum($meta->messenger, $meta->chatId)) {
            return '';
        }
        if ($meta->threadId !== '' && $this->projects->active($meta->messenger, $meta->chatId, $meta->threadId) === null) {
            $this->messenger->editTopic($meta->chatId, $meta->threadId, $project->name);
            $this->projects->activate($meta->messenger, $meta->chatId, $project->id, $meta->threadId);
            $this->logger->notice('Forum topic linked to a project', ['chat' => $meta->chatId, 'thread' => $meta->threadId, 'project' => $project->id]);
            return sprintf(t('service.forum_topics.eta_tema_teper_proekt'), $project->name);
        }
        $thread = $this->messenger->createTopic($meta->chatId, $project->name);
        if ($thread === null) {
            return t('service.forum_topics.temu_dlya_proekta_sozdat_ne');
        }
        $this->projects->activate($meta->messenger, $meta->chatId, $project->id, $thread);
        $this->messenger->send(new OutgoingMessage($meta->chatId, sprintf(t('service.forum_topics.tema_proekta_zdes_ego_beseda'), $project->name), threadId: $thread));
        $this->logger->notice('Forum topic created for a project', ['chat' => $meta->chatId, 'thread' => $thread, 'project' => $project->id]);
        return sprintf(t('service.forum_topics.sozdal_temu_dlya_proekta'), $project->name);
    }

    /**
     * A project got a new name: its topics are renamed too. Best effort, as every topic call; the counts let the agent
     * say what happened instead of claiming it.
     *
     * spec: brief/channels.md#форум-темы--проекты
     *
     * @return array{int, int} topics renamed, topics not renamed
     */
    public function renamed(int $projectId, string $name): array {
        if (!$this->messenger instanceof ForumMessenger) {
            return [0, 0];
        }
        $counts = [0, 0];
        foreach ($this->projects->topicsOf($projectId) as $topic) {
            $done = $this->messenger->editTopic($topic['chatId'], $topic['threadId'], $name);
            $counts[$done ? 0 : 1]++;
            $this->logger->notice('Forum topic renamed with its project', ['chat' => $topic['chatId'], 'thread' => $topic['threadId'], 'project' => $projectId, 'done' => $done]);
        }
        return $counts;
    }

    /**
     * The topics of a project that is being deleted, deleted too — only when that was asked. Telegram lets only an
     * administrator allowed to manage topics delete them.
     *
     * spec: brief/participants.md#удаление-проекта
     *
     * @return array{int, int} topics deleted, topics not deleted
     */
    public function removeTopics(int $projectId): array {
        if (!$this->messenger instanceof ForumMessenger) {
            return [0, count($this->projects->topicsOf($projectId))];
        }
        $counts = [0, 0];
        foreach ($this->projects->topicsOf($projectId) as $topic) {
            $done = $this->messenger->deleteTopic($topic['chatId'], $topic['threadId']);
            $counts[$done ? 0 : 1]++;
            $this->logger->notice('Forum topic deleted with its project', ['chat' => $topic['chatId'], 'thread' => $topic['threadId'], 'project' => $projectId, 'done' => $done]);
        }
        return $counts;
    }

    /** A project's status changes from $before->status to $status: done closes its topics, a return reopens them. */
    public function statusChanged(Project $before, string $status): void {
        $closing = $status === Project::DONE && $before->status !== Project::DONE;
        $reopening = $before->status === Project::DONE && $status !== Project::DONE;
        if ((!$closing && !$reopening) || !$this->messenger instanceof ForumMessenger) {
            return;
        }
        foreach ($this->projects->topicsOf($before->id) as $topic) {
            $done = $closing ? $this->messenger->closeTopic($topic['chatId'], $topic['threadId']) : $this->messenger->reopenTopic($topic['chatId'], $topic['threadId']);
            $this->logger->notice($closing ? 'Forum topic closed' : 'Forum topic reopened', ['chat' => $topic['chatId'], 'thread' => $topic['threadId'], 'project' => $before->id, 'done' => $done]);
        }
    }

    /**
     * Someone opened a topic in an approved forum: it becomes a draft project with the topic's name, and the topic is
     * told so. Null when the topic already has a project or the chat is not such a forum.
     *
     * @param int|null $ownerId null — the agent's owner; otherwise the member who opened it
     */
    public function opened(string $messenger, string $chatId, string $threadId, string $name, ?int $ownerId): ?Project {
        if (!$this->forum($messenger, $chatId) || $this->projects->active($messenger, $chatId, $threadId) !== null) {
            return null;
        }
        $name = mb_substr(trim($name), 0, Project::NAME_MAX);
        try {
            $project = $this->projects->create($name === '' ? t('service.forum_topics.tema') . $threadId : $name, '', $ownerId);
        } catch (DomainException) {
            // the name is taken: the topic joins the existing project of this owner
            $project = $this->projects->byName($name, $ownerId);
            if ($project === null) {
                return null;
            }
        }
        $this->projects->activate($messenger, $chatId, $project->id, $threadId);
        $this->messenger->send(new OutgoingMessage($chatId, sprintf(t('service.forum_topics.svyazal_temu_s_proektom_tsel'), $project->name), threadId: $threadId));
        $this->logger->notice('Forum topic became a project', ['chat' => $chatId, 'thread' => $threadId, 'project' => $project->id]);
        return $project;
    }

    private function forum(string $messenger, string $chatId): bool {
        $group = $this->groups->find($messenger, $chatId);
        return $group !== null && $group->forum && $group->status === Group::APPROVED;
    }
}
