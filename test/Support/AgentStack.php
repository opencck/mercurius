<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use DateTimeImmutable;
use Mercurius\Messenger\IncomingMessage;
use Mercurius\Messenger\IncomingCallback;
use OpenCCK\App\Agent\AgentLoop;
use OpenCCK\App\Agent\ApprovalService;
use OpenCCK\App\Agent\CallbackRouter;
use OpenCCK\App\Agent\Model\ModelRouter;
use OpenCCK\App\Agent\RunQueue;
use OpenCCK\App\Agent\Tool\ToolExecutor;
use OpenCCK\App\Agent\Tool\ToolRegistry;
use OpenCCK\App\Service\SenderResolver;
use OpenCCK\App\Service\ChatService;
use OpenCCK\App\Service\PolicyService;
use OpenCCK\App\Agent\Trace\RunEvents;
use OpenCCK\App\Agent\Trace\NullRunEvents;
use OpenCCK\App\Service\RunReports;
use OpenCCK\App\Service\VisitorService;
use OpenCCK\Domain\Agent\RunLimits;

/**
 * The whole agent on in-memory stores, a scripted model and a fake channel. Owner is Telegram user 42.
 */
final class AgentStack {
    public readonly InMemoryRunRepository $runs;
    public readonly InMemoryTranscriptRepository $transcript;
    public readonly InMemoryConversationRepository $conversations;
    public readonly InMemoryMemberRepository $members;
    public readonly InMemoryLlmCallRepository $calls;
    public readonly ToolRegistry $registry;
    public readonly FakeMessenger $messenger;
    public readonly RunQueue $scheduler;
    public ChatService $chat;
    public readonly InMemoryApprovalRepository $approvals;
    public readonly ApprovalService $approvalService;
    public readonly CallbackRouter $callbacks;
    public readonly AgentLoop $loop;
    public readonly VisitorService $visitors;
    public readonly PolicyService $policies;
    public readonly InMemoryChangeNoticeRepository $changes;
    private int $messageId = 0;

    public function __construct(
        public readonly ScriptedLlm $llm = new ScriptedLlm(),
        RunLimits $limits = new RunLimits(30, 100_000, 900, 120),
        float $debounce = 0.0,
        /** the quiet window of a free group's talk; 0 — none */
        float $quietDebounce = 0.0,
        int $maxMessageLength = 4096,
        ?ModelRouter $router = null,
        ?RunReports $reports = null,
        RunEvents $events = new NullRunEvents(),
        ?\OpenCCK\App\Agent\Tool\ResultBudget $budget = null,
    ) {
        $this->runs = new InMemoryRunRepository();
        $this->transcript = new InMemoryTranscriptRepository();
        $this->conversations = new InMemoryConversationRepository();
        $this->transcript->runs = $this->runs;
        $this->conversations->transcript = $this->transcript;
        $this->members = new InMemoryMemberRepository();
        $this->calls = new InMemoryLlmCallRepository();
        $this->registry = new ToolRegistry();
        $this->messenger = new FakeMessenger(max(1, $maxMessageLength));
        $this->approvals = new InMemoryApprovalRepository();
        $this->approvalService = new ApprovalService($this->approvals, $this->members, $this->messenger, '42', 1800, events: $events);
        $this->approvalService->useRuns($this->runs);
        $loop = $this->loop = new AgentLoop($this->llm, $this->runs, $this->transcript, $this->conversations, $this->calls, $this->registry, new ToolExecutor(), 100, null, 10, approvals: $this->approvals, gate: $this->approvalService, budget: $budget);
        $this->policies = new PolicyService(new InMemoryPolicyRepository(), $limits);
        $this->changes = new InMemoryChangeNoticeRepository();
        $this->scheduler = new RunQueue(
            $loop,
            $this->runs,
            $this->transcript,
            $this->conversations,
            $this->members,
            $this->policies,
            $this->messenger,
            'test/model',
            debounce: $debounce,
            quietDebounce: $quietDebounce,
            editInterval: 0.0,
            router: $router,
            events: $events,
        );
        $this->scheduler->useApprovals($this->approvalService);
        $this->scheduler->useChanges(new \OpenCCK\App\Agent\ChangeNotices($this->changes));
        $this->approvalService->onDecision($this->scheduler->resumeRun(...));
        $this->visitors = new VisitorService($this->members, $this->messenger, '42', retryDelays: [0.01, 0.01]);
        $this->callbacks = new CallbackRouter($this->messenger, '42', ['ap' => $this->approvalService, 'pg' => $this->approvalService, 'gn' => $this->approvalService, 'pv' => $this->visitors], openPrefixes: ['pv']);
        $this->chat = new ChatService(new SenderResolver($this->members, 'telegram', '42', $this->visitors), $this->conversations, $this->scheduler, $this->messenger, $this->approvalService, reports: $reports);
    }

    /** The chat with the commands of MCP servers. */
    public function useMcp(\OpenCCK\App\Service\McpCommands $mcp): void {
        $this->chat = new ChatService(new SenderResolver($this->members, 'telegram', '42', $this->visitors), $this->conversations, $this->scheduler, $this->messenger, $this->approvalService, mcp: $mcp);
    }

    /** The chat with the commands of servers and secrets. */
    public function useServers(\OpenCCK\App\Service\ServerCommands $servers, ?\OpenCCK\App\Service\ProjectCommands $projects = null): void {
        $this->chat = new ChatService(new SenderResolver($this->members, 'telegram', '42', $this->visitors), $this->conversations, $this->scheduler, $this->messenger, $this->approvalService, servers: $servers, projects: $projects);
    }

    /** The chat where answers to the agent's personal messages go back to who asked. */
    public function useRelays(\OpenCCK\Domain\Repository\MessageRelayRepository $relays, ?\OpenCCK\App\Agent\Media\AttachmentIntake $intake = null): void {
        $service = new \OpenCCK\App\Service\RelayService($relays, $this->members, $this->conversations, $this->scheduler, $this->messenger, intake: $intake, policies: $this->policies);
        $this->chat = new ChatService(new SenderResolver($this->members, 'telegram', '42', $this->visitors), $this->conversations, $this->scheduler, $this->messenger, $this->approvalService, relays: $service);
    }

    /** The chat with group chats behind the gate. */
    public function useGroups(\OpenCCK\App\Service\GroupGate $groups): void {
        $this->scheduler->useGroupSenders($groups->senders(...));
        $this->scheduler->useGroupTalk($groups->unseen(...));
        $this->scheduler->useGroupOutsiders($groups->outsiders(...));
        $this->chat = new ChatService(new SenderResolver($this->members, 'telegram', '42', $this->visitors), $this->conversations, $this->scheduler, $this->messenger, $this->approvalService, groups: $groups);
    }

    /** A press on a button, as the channel delivers it. */
    public function press(string $data, string $userId = '42', string $messageId = '1'): void {
        $this->callbacks->handleCallback(new IncomingCallback('telegram', 'cb' . ++$this->messageId, '42', $userId, 'Owner', $messageId, $data, (string) $this->messageId));
    }

    public function message(string $text, string $userId = '42', bool $private = true): IncomingMessage {
        $id = (string) ++$this->messageId;
        return new IncomingMessage('telegram', $private ? $userId : '-100500', $userId, 'owner', 'Owner', $text, $id, null, $private, new DateTimeImmutable(), $id);
    }

    /** A message in a group chat. */
    public function sayInGroup(string $text, string $userId = '42'): void {
        $this->chat->handle($this->message($text, $userId, false));
    }

    public function say(string $text, string $userId = '42'): void {
        $this->chat->handle($this->message($text, $userId));
    }
}
