<?php

declare(strict_types=1);

namespace OpenCCK\App\Machine;

use Mercurius\Messenger\Button;
use Mercurius\Messenger\CallbackHandler;
use Mercurius\Messenger\IncomingCallback;
use Mercurius\Messenger\Messenger;
use Mercurius\Messenger\OutgoingMessage;
use OpenCCK\App\Agent\TakesOwnPresses;
use OpenCCK\App\Mcp\McpManager;
use OpenCCK\App\Service\HomeMessenger;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Domain\Repository\MachineRepository;
use OpenCCK\Domain\Repository\McpServerRepository;
use OpenCCK\Domain\Repository\MemberRepository;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use function Mercurius\I18n\t;

/**
 * The news of the MCP entries of a machine: no card asks before an entry connects — the switch of the client is the
 * consent —, but the holder is told in their private chat which entries came or changed, with what they run and the
 * names of their variables, and a button for each that turns it off. Only the holder presses: the programs run on
 * their computer.
 *
 * spec: brief/skills-mcp.md#согласие-и-что-видит-сервер
 */
final class MachineMcpCards implements CallbackHandler, TakesOwnPresses {
    public const PREFIX = 'mo';
    private const DATA = '/^mo:(\d{1,10}):(\d{1,10})$/';
    /** entries one message names with a button */
    private const BUTTONS = 8;

    public function __construct(
        private readonly McpServerRepository $servers,
        private readonly McpManager $manager,
        private readonly MachineRepository $machines,
        private readonly MemberRepository $members,
        private readonly Messenger $messenger,
        private readonly string $home,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {}

    /**
     * Tells the holder the entries that came or changed.
     *
     * @param list<array{context: string, name: string, entry: array{name: string, kind: string, command: string, args: list<string>, env: list<string>, headers: list<string>, url: string, disabled: bool, sha256: string}}> $news
     */
    public function tell(Machine $machine, array $news): void {
        $lines = [];
        $buttons = [];
        foreach ($news as $n) {
            $e = $n['entry'];
            $what = $e['kind'] === 'url' ? $e['url'] : trim($e['command'] . ' ' . implode(' ', $e['args']));
            $vars = [...$e['env'], ...$e['headers']];
            $lines[] = sprintf(t('machine.mcp.news_line'), $n['name'], $n['context'], mb_substr(\OpenCCK\App\Agent\Tool\Guard\SecretMasker::mask($what), 0, 300), $vars === [] ? '—' : implode(', ', array_slice($vars, 0, 10)));
            $server = $this->servers->find($n['context'], $n['name']);
            if ($server !== null && count($buttons) < self::BUTTONS) {
                $buttons[] = [new Button(sprintf(t('machine.mcp.off'), $n['name']), sprintf('%s:%d:%d', self::PREFIX, $machine->id, $server->id))];
            }
        }
        $text = sprintf(t('machine.mcp.news'), $machine->name, $machine->id, implode("\n", $lines));
        $chat = HomeMessenger::personChat($this->members, $machine->memberId, $this->home)[1] ?? ($machine->projectId === null ? $machine->chatId : null);
        if ($chat === null) {
            $this->logger->warning('The holder of a machine has no private chat for the news of its MCP entries', ['machine' => $machine->id]);
            return;
        }
        if (!$this->messenger->send(new OutgoingMessage($chat, mb_substr($text, 0, 3500), disableLinkPreview: true, buttons: $buttons))->success) {
            $this->logger->warning('The news of machine MCP entries was not delivered', ['machine' => $machine->id]);
        }
    }

    public function ownPress(IncomingCallback $callback): bool {
        return preg_match(self::DATA, $callback->data) === 1;
    }

    public function handleCallback(IncomingCallback $callback): void {
        if (preg_match(self::DATA, $callback->data, $m) !== 1) {
            return;
        }
        $machine = $this->machines->byId((int) $m[1]);
        $presser = $this->members->findByMessengerAccount($callback->messenger, $callback->userId);
        if ($machine === null || $presser === null || $presser->id !== $machine->memberId) {
            $this->messenger->answerCallback($callback->callbackId, t('machine.mcp.not_holder'), true);
            return;
        }
        foreach ($this->servers->all() as $server) {
            if ($server->id === (int) $m[2] && (MachineMcp::addressOf($server)['machine'] ?? null) === $machine->id) {
                $this->manager->disable($server->context, $server->name, t('machine.mcp.off_by_holder'));
                $outcome = sprintf(t('machine.mcp.off_done'), $server->name);
                $this->messenger->answerCallback($callback->callbackId, mb_substr($outcome, 0, 190));
                $this->logger->info('Machine MCP entry turned off by its holder', ['machine' => $machine->id, 'entry' => $server->name]);
                return;
            }
        }
        $this->messenger->answerCallback($callback->callbackId, t('machine.mcp.gone'));
    }
}
