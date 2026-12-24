<?php

declare(strict_types=1);

namespace OpenCCK\App\Machine;

use Closure;
use Mercurius\Messenger\Button;
use Mercurius\Messenger\CallbackHandler;
use Mercurius\Messenger\Messenger;
use Mercurius\Messenger\IncomingCallback;
use Mercurius\Messenger\OutgoingMessage;
use OpenCCK\App\Agent\TakesOwnPresses;
use OpenCCK\App\Service\AgentOwnerDirectory;
use OpenCCK\App\Service\HomeMessenger;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Domain\Repository\MachineRepository;
use OpenCCK\Domain\Repository\MemberRepository;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use function Mercurius\I18n\t;

/**
 * The cards and the news of machines. A member's machine waits for the owner: a card with «Allow» and «Refuse».
 * A machine that got in is announced in the chat it was connected from, with «Disconnect» — for the owner and for the
 * holder of the machine. Host, user and client are the machine's own words: plain text, never markup.
 *
 * spec: brief/connections.md#регистрация-машины
 * ref: references/hermes-agent/gateway/pairing.py@e96221fa:L29-L37 — a newcomer waits for the owner's approval; as
 *      AgentKnocks, a button in the owner's chat instead of a code typed back
 */
final class MachineCards implements CallbackHandler, TakesOwnPresses {
    public const PREFIX = 'ma';
    private const DATA = '/^ma:(\d+):([arx])$/';

    public function __construct(
        private readonly MachineRepository $machines,
        private readonly MachineHub $hub,
        private readonly MemberRepository $members,
        private readonly Messenger $messenger,
        private readonly AgentOwnerDirectory|string $agentOwner,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {}

    /** A machine of a member waits: the owner decides. */
    public function pending(Machine $m): void {
        $text = sprintf(t('machine.card'), $this->who($m->memberId), self::about($m), $m->fingerprint);
        $sent = $this->messenger->send(new OutgoingMessage(AgentOwnerDirectory::chat($this->agentOwner), $text, disableLinkPreview: true, buttons: [[
            new Button(t('machine.allow'), sprintf('%s:%d:a', self::PREFIX, $m->id)),
            new Button(t('machine.refuse'), sprintf('%s:%d:r', self::PREFIX, $m->id)),
        ]]));
        if (!$sent->success) {
            $this->logger->warning('Machine card was not delivered', ['machine' => $m->id]);
        }
    }

    private ?string $home = null;
    /** @var (Closure(int): void)|null told the number of a machine the owner let in */
    private ?Closure $onActive = null;

    /**
     * spec: brief/skills-mcp.md#раскрытие-по-проводу — a machine let in has its skills listed without coming again
     *
     * @param Closure(int): void $onActive
     */
    public function useOnActive(Closure $onActive): void {
        $this->onActive = $onActive;
    }

    /** The home messenger of the agent: news of a new device of the client app go there too. */
    public function useHome(string $home): void {
        $this->home = $home;
    }

    /**
     * The word of the news of a connection: a device of the client app is a device, not a machine, and has no connect
     * client whose printed key one would compare.
     *
     * spec: brief/client-app.md#вход-в-клиентское-приложение
     */
    private static function word(Machine $m, string $what): string {
        return ($m->type === Machine::TYPE_CHAT ? 'device.' : 'machine.') . $what;
    }

    /**
     * A new machine got in: the chat where it was asked for hears of it. A new device of the client app is also told to
     * all the member's devices of the client app and to the member's messenger, with the button that revokes it: a
     * sign-in someone tricked the member into is seen where the member looks.
     *
     * spec: brief/client-app.md#вход-в-клиентское-приложение
     */
    public function enrolled(Machine $m): void {
        $text = sprintf(t(self::word($m, $m->status === Machine::PENDING ? 'waits' : 'connected')), self::about($m), $m->fingerprint, $m->id);
        $this->news($m, $text);
        if ($m->type !== Machine::TYPE_CHAT) {
            return;
        }
        $told = [$m->chatId => true];
        $more = ['ws:p' . $m->memberId];
        foreach ([null, $this->home] as $messenger) {
            if ($this->home !== null) {
                $more[] = HomeMessenger::personChat($this->members, $m->memberId, $this->home, $messenger)[1] ?? null;
            }
        }
        foreach ($more as $chat) {
            if ($chat !== null && !isset($told[$chat])) {
                $told[$chat] = true;
                $this->news($m, $text, true, $chat);
            }
        }
    }

    public function ownPress(IncomingCallback $callback): bool {
        if (preg_match(self::DATA, $callback->data, $match) !== 1 || $match[2] !== 'x') {
            return false;
        }
        $machine = $this->machines->byId((int) $match[1]);
        $presser = $this->members->findByMessengerAccount($callback->messenger, $callback->userId);
        return $machine !== null && $presser !== null && $presser->id === $machine->memberId;
    }

    public function handleCallback(IncomingCallback $callback): void {
        if (preg_match(self::DATA, $callback->data, $match) !== 1) {
            $this->messenger->answerCallback($callback->callbackId);
            return;
        }
        $machine = $this->machines->byId((int) $match[1]);
        $by = $this->members->findByMessengerAccount($callback->messenger, $callback->userId)?->id;
        $status = $match[2] === 'a' ? Machine::ACTIVE : Machine::REVOKED;
        if ($machine === null || !$this->machines->setStatus($machine->id, $status, $by)) {
            $this->messenger->answerCallback($callback->callbackId, t('machine.decided'));
            return;
        }
        // a revoked device goes; an approved desktop client is closed too, so it comes back and is served
        if ($status === Machine::REVOKED || $machine->type === Machine::TYPE_CHAT) {
            $this->hub->close($machine->id);
        } elseif ($this->onActive !== null) {
            ($this->onActive)($machine->id);
        }
        $outcome = sprintf(t(match ($match[2]) {
            'a' => 'machine.allowed',
            'r' => 'machine.refused',
            default => 'machine.disconnected',
        }), $machine->name, $machine->id);
        $this->messenger->answerCallback($callback->callbackId, mb_substr($outcome, 0, 190));
        if ($callback->messageId !== null) {
            // the card stays in the owner's chat as the record of the decision: it keeps whose machine it was, so a
            // question in reply to it has the member in front of the agent
            $this->messenger->edit($callback->chatId, $callback->messageId, $match[2] === 'x' ? $outcome : $outcome . ' ' . sprintf(t('machine.holder'), $this->who($machine->memberId), $machine->memberId));
        }
        if ($match[2] !== 'x') {
            // the chat where the machine was asked for learns the owner's decision
            $this->news($machine, $match[2] === 'a' ? sprintf(t(self::word($machine, 'connected')), self::about($machine), $machine->fingerprint, $machine->id) : $outcome, $match[2] === 'a');
        }
        $this->logger->info('Machine decided', ['machine' => $machine->id, 'status' => $status, 'by' => $by]);
    }

    /**
     * One line of a machine for lists: number, name, what it is, the state. Host and user are its own words.
     *
     * spec: brief/connections.md#наблюдаемость-машин
     */
    public static function line(Machine $m, bool $online, int $losses = 0): string {
        return sprintf(t('machine.line'), $m->id, $m->name, self::about($m), t('machine.status.' . $m->status), $online ? t('machine.online') : t('machine.offline')) . self::shaky($losses);
    }

    /**
     * With which rights the client works there, for the lines and the cards; empty — a client that does not say it.
     *
     * spec: brief/connections.md#права-администратора-на-машине
     */
    public static function rights(Machine $m): string {
        return match (true) {
            $m->type !== Machine::TYPE_MACHINE => '',
            $m->admin() => t('machine.rights.admin'),
            in_array('resume', $m->capabilities, true) => t('machine.rights.user'),
            default => '',
        };
    }

    /** That the link of a machine is often lost: three times in ten minutes or more. */
    public static function shaky(int $losses): string {
        return $losses < 3 ? '' : sprintf(t('machine.shaky'), $losses);
    }

    private static function about(Machine $m): string {
        // the web app tells no system of its own: a browser, a PWA or the Mini App (spec: brief/connections.md#веб-приложение)
        if ($m->type === Machine::TYPE_CHAT && $m->info['os'] === 'web') {
            return t('machine.web');
        }
        $about = sprintf('%s/%s, %s@%s', $m->info['os'], $m->info['arch'], $m->info['user'], $m->info['host']);
        // a desktop client shares the list and the revoke of machines, but it is not one the tools work on
        return $m->type === Machine::TYPE_CHAT ? t('machine.desktop') . ', ' . $about : $about . self::rights($m);
    }

    /**
     * The holder hears in private what another person did with their machine.
     *
     * spec: brief/connections.md#список-машин-и-отзыв
     */
    public function told(Machine $m, string $text): void {
        $chat = $this->home === null ? null : HomeMessenger::personChat($this->members, $m->memberId, $this->home)[1] ?? null;
        $this->news($m, $text, false, $chat ?? 'ws:p' . $m->memberId);
    }

    /** The name of the holder of a machine, as lists show it. */
    public function holder(int $memberId): string {
        return sprintf('%s (#%d)', $this->who($memberId), $memberId);
    }

    private function who(int $memberId): string {
        $p = $this->members->find($memberId);
        return $p->displayName ?? '#' . $memberId;
    }

    private function news(Machine $m, string $text, bool $withButton = true, ?string $chat = null): void {
        $buttons = $withButton ? [[new Button(t('machine.disconnect'), sprintf('%s:%d:x', self::PREFIX, $m->id))]] : [];
        $sent = $this->messenger->send(new OutgoingMessage($chat ?? $m->chatId, $text, threadId: $chat === null ? $m->threadId : null, disableLinkPreview: true, buttons: $buttons));
        if (!$sent->success) {
            $this->logger->warning('Machine news were not delivered', ['machine' => $m->id]);
        }
    }
}
