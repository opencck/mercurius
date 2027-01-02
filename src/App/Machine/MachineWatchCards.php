<?php

declare(strict_types=1);

namespace OpenCCK\App\Machine;

use Mercurius\Messenger\Button;
use Mercurius\Messenger\CallbackHandler;
use Mercurius\Messenger\IncomingCallback;
use Mercurius\Messenger\Messenger;
use Mercurius\Messenger\OutgoingMessage;
use OpenCCK\App\Agent\TakesOwnPresses;
use OpenCCK\App\Service\HomeMessenger;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Domain\Repository\MachineRepository;
use OpenCCK\Domain\Repository\MemberRepository;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use function Mercurius\I18n\t;

/**
 * The card that asks the holder of a machine whether a person of a project may see its screen or hear its sound live,
 * and the news that somebody looks now. Only the holder decides: it is their screen and the people around them.
 *
 * spec: brief/connections.md#живой-экран-и-звук
 */
final class MachineWatchCards implements CallbackHandler, TakesOwnPresses {
    public const PREFIX = 'mw';
    private const DATA = '/^mw:(\d{1,10}):(\d{1,10}):([sa]):([ofdn])$/D';
    private const DECISIONS = ['o' => 'once', 'f' => 'always', 'd' => 'no', 'n' => 'never'];

    public function __construct(
        private readonly MachineWatch $watch,
        private readonly MachineRepository $machines,
        private readonly MemberRepository $members,
        private readonly Messenger $messenger,
        private readonly string $home,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {}

    /** Asks the holder; false — the card did not reach them. */
    public function ask(Machine $machine, Member $viewer, string $kind, ?int $project): bool {
        $button = static fn(string $text, string $d): Button => new Button(t($text), sprintf('%s:%d:%d:%s:%s', self::PREFIX, $machine->id, $viewer->id, $kind === MachineWatch::SCREEN ? 's' : 'a', $d));
        return $this->send($machine, sprintf(t('machine.watch.card.' . $kind), $viewer->displayName ?? '#' . $viewer->id, $viewer->id, $machine->name, $machine->id, (int) $project), [
            [$button('machine.watch.once', 'o'), $button('machine.watch.always', 'f')],
            [$button('machine.watch.no', 'd'), $button('machine.watch.never', 'n')],
        ]);
    }

    /** Tells the holder that a person sees the screen or hears the sound now. */
    public function tell(Machine $machine, Member $viewer, string $kind): void {
        $this->send($machine, sprintf(t('machine.watch.now.' . $kind), $viewer->displayName ?? '#' . $viewer->id, $viewer->id, $machine->name, $machine->id), []);
    }

    public function ownPress(IncomingCallback $callback): bool {
        return preg_match(self::DATA, $callback->data) === 1;
    }

    public function handleCallback(IncomingCallback $callback): void {
        if (preg_match(self::DATA, $callback->data, $x) !== 1) {
            return;
        }
        $machine = $this->machines->byId((int) $x[1]);
        $presser = $this->members->findByMessengerAccount($callback->messenger, $callback->userId);
        if ($machine === null || $presser === null || $presser->id !== $machine->memberId) {
            $this->messenger->answerCallback($callback->callbackId, t('machine.watch.not_holder'), true);
            return;
        }
        $kind = $x[3] === 's' ? MachineWatch::SCREEN : MachineWatch::AUDIO;
        $decision = self::DECISIONS[$x[4]];
        $taken = $this->watch->decide($machine, (int) $x[2], $kind, $decision);
        $outcome = $taken ? sprintf(t('machine.watch.done.' . $decision), $this->members->find((int) $x[2])->displayName ?? '#' . $x[2], $machine->name) : t('machine.watch.old');
        $this->messenger->answerCallback($callback->callbackId, mb_substr($outcome, 0, 190));
        if ($callback->messageId !== null) {
            $this->messenger->edit($callback->chatId, $callback->messageId, $outcome);
        }
        if ($taken) {
            $this->logger->info('Watching a machine decided by its holder', ['machine' => $machine->id, 'member' => (int) $x[2], 'kind' => $kind, 'decision' => $decision]);
        }
    }

    /** @param list<list<Button>> $buttons */
    private function send(Machine $machine, string $text, array $buttons): bool {
        $chat = HomeMessenger::personChat($this->members, $machine->memberId, $this->home)[1] ?? 'ws:p' . $machine->memberId;
        if ($this->messenger->send(new OutgoingMessage($chat, mb_substr($text, 0, 3500), disableLinkPreview: true, buttons: $buttons))->success) {
            return true;
        }
        $this->logger->warning('The holder of a machine did not get the word of a live view', ['machine' => $machine->id]);
        return false;
    }
}
