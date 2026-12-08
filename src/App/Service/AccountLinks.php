<?php

declare(strict_types=1);

namespace OpenCCK\App\Service;

use Closure;
use Mercurius\Messenger\Button;
use Mercurius\Messenger\CallbackHandler;
use Mercurius\Messenger\Messenger;
use Mercurius\Messenger\IncomingCallback;
use Mercurius\Messenger\OutgoingMessage;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Domain\Repository\AccountLinkRepository;
use OpenCCK\Domain\Repository\MemberRepository;
use OpenCCK\Domain\Repository\MemberMerge;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

use function Mercurius\I18n\t;

/**
 * One person in several messengers is one member: /link gives a one-time code, /link <code> in another messenger
 * gives that account to whoever issued the code; a member who already held the account is merged in. A link that
 * touches an owner waits for an owner's card: the code may have leaked, and the account would get every right of the
 * owner. Nothing here knows a messenger: an account is a channel and an id.
 *
 * spec: brief/participants.md#связь-аккаунтов
 */
final class AccountLinks implements CallbackHandler {
    public const PREFIX = 'lk';
    /** ref: references/hermes-agent/gateway/pairing.py@e96221f:L29-L30 (ALPHABET, CODE_LENGTH) — no letters that look alike */
    public const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    public const LENGTH = 8;
    /** a code lives ten minutes (hermes: an hour — there a visitor waits for the owner, here the person types it) */
    public const TTL = 600;
    /** attempts to enter a code from one account in an hour, right or wrong */
    public const ATTEMPTS = 5;

    /**
     * @param AgentOwnerDirectory|string $agentOwners where an owner's card goes
     * @param (Closure(int): string)|null $readPersonal the personal memory file of a member ('' — none)
     * @param (Closure(int, string): void)|null $appendPersonal adds a text to the personal memory file of a member
     */
    public function __construct(
        private readonly MemberRepository $members,
        private readonly AccountLinkRepository $links,
        private readonly MemberMerge $merge,
        private readonly Messenger $messenger,
        private readonly AgentOwnerDirectory|string $agentOwners,
        private readonly ?Closure $readPersonal = null,
        private readonly ?Closure $appendPersonal = null,
        private readonly LoggerInterface $logger = new NullLogger(),
        /** the owner's accounts from .env: never unlinked, and their member is never merged away */
        private readonly ?AgentOwnerAccounts $configured = null,
    ) {}

    /**
     * A code shown where others read it is spent at once: anyone there could enter it and take the issuer's account.
     */
    public function burn(string $code): void {
        $this->links->take(self::hash($code));
    }

    /** The answer to /link without a code: a new code; the former one stops working. */
    public function issue(Member $sender): string {
        if ($sender->type !== MemberType::Human) {
            return t('link.agent');
        }
        $code = '';
        for ($i = 0; $i < self::LENGTH; $i++) {
            $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }
        // only the hash is kept: a leaked database gives no living code
        $this->links->issue($sender->id, self::hash($code), self::TTL);
        return sprintf(t('link.code'), $code, intdiv(self::TTL, 60));
    }

    /** The answer to /link <code> from an account. */
    public function redeem(string $messenger, string $externalId, ?string $name, string $code): string {
        if ($this->links->attempts($messenger, $externalId, time() - 3600) >= self::ATTEMPTS) {
            return t('link.too_many');
        }
        $this->links->attempt($messenger, $externalId);
        $issuer = ($id = $this->links->take(self::hash($code))) === null ? null : $this->members->find($id);
        if ($issuer === null) {
            return t('link.bad_code');
        }
        $holder = $this->members->findByMessengerAccount($messenger, $externalId);
        if ($holder?->id === $issuer->id) {
            return t('link.already');
        }
        if ($issuer->type !== MemberType::Human || ($holder !== null && $holder->type !== MemberType::Human)) {
            return t('link.agent');
        }
        // an account the owner refused stays refused: a member's code does not let it in
        $heldByAgentOwner = $holder !== null && $holder->isAgentOwner();
        if ($holder !== null && $holder->status === MemberStatus::Rejected) {
            return t('link.rejected');
        }
        // the owner's account joins nobody: whoever got the owner to type their code would get every right of the
        // owner; the owner issues the code and enters it in the account to join
        if ($heldByAgentOwner && !$issuer->isAgentOwner()) {
            return t('link.owner_issues');
        }
        // one account per messenger: the owner's cards, their chats and /unlink know one there
        $mine = $this->members->messengerAccounts($issuer->id);
        if (isset($mine[$messenger])) {
            return sprintf(t('link.same_messenger'), self::messengerTitle($messenger), $messenger);
        }
        if ($issuer->isAgentOwner() || $heldByAgentOwner) {
            $request = $this->links->pend($issuer->id, $messenger, $externalId, $name);
            $this->messenger->send(new OutgoingMessage(AgentOwnerDirectory::chat($this->agentOwners), sprintf(t('link.owner_card'), self::nameOf($issuer), self::messengerTitle($messenger), $externalId), buttons: [[
                new Button(t('link.owner_yes'), sprintf('%s:%d:y', self::PREFIX, $request)),
                new Button(t('link.owner_no'), sprintf('%s:%d:n', self::PREFIX, $request)),
            ]]));
            return t('link.wait_owner');
        }
        return $this->link($issuer, $messenger, $externalId);
    }

    /** An owner decides a link that touches an owner. */
    public function handleCallback(IncomingCallback $callback): void {
        if (preg_match('/^' . self::PREFIX . ':(\d+):([yn])$/', $callback->data, $m) !== 1 || ($request = $this->links->pending((int) $m[1])) === null) {
            $this->messenger->answerCallback($callback->callbackId, t('link.gone'));
            return;
        }
        $this->links->dropPending((int) $m[1]);
        $issuer = $this->members->find($request['member']);
        $chat = HomeMessenger::chatOf($request['messenger'], $request['external']);
        if ($m[2] === 'n' || $issuer === null) {
            $this->messenger->answerCallback($callback->callbackId, t('link.owner_declined'));
            if ($chat !== null) {
                $this->tell($chat, t('link.owner_declined'));
            }
            $this->settled($callback, t('link.owner_declined'));
            return;
        }
        $answer = $this->link($issuer, $request['messenger'], $request['external']);
        $this->messenger->answerCallback($callback->callbackId);
        if ($chat !== null) {
            $this->tell($chat, $answer);
        }
        // the card (its copies are with every owner) says what was decided; the person gets the result as a message,
        // so a chat that holds both does not read it twice
        $this->settled($callback, $answer === t('link.failed') ? $answer : t('link.card_approved'));
    }

    /** The answer to /unlink <messenger>. */
    public function unlink(Member $sender, string $messenger): string {
        $messenger = strtolower(trim($messenger));
        $mine = $this->members->messengerAccounts($sender->id);
        if ($messenger === '') {
            return sprintf(t('link.unlink_usage'), implode(', ', array_keys($mine)));
        }
        if (!isset($mine[$messenger])) {
            return sprintf(t('link.unlink_none'), self::messengerTitle($messenger));
        }
        // the account from .env would make a new, empty owner at its next message
        if ($this->configured?->owns($messenger, $mine[$messenger]) === true) {
            return sprintf(t('link.unlink_config'), self::messengerTitle($messenger));
        }
        if (!$this->members->unbindMessengerAccount($sender->id, $messenger)) {
            return t('link.unlink_last');
        }
        $this->links->log($sender->id, 'unlink', $messenger, $mine[$messenger]);
        $this->logger->notice('An account was unlinked', ['member' => $sender->id, 'channel' => $messenger]);
        return sprintf(t('link.unlinked'), self::messengerTitle($messenger));
    }

    /**
     * spec: brief/participants.md#связь-аккаунтов — the person sees their accounts, the owner everyone's
     */
    public function messengerAccounts(Member $sender): string {
        if (!$sender->isAgentOwner()) {
            return sprintf(t('self.channels.identities'), self::list($this->members->messengerAccounts($sender->id)));
        }
        $all = [];
        foreach ($this->members->all() as $member) {
            if ($member->type === MemberType::Human && ($ids = $this->members->messengerAccounts($member->id)) !== []) {
                $all[] = self::nameOf($member) . ' — ' . self::list($ids);
            }
        }
        return sprintf(t('self.channels.identities_all'), implode('; ', $all));
    }

    /** The account passes to the issuer; its former member merges in — into an owner, never out of one. */
    private function link(Member $issuer, string $messenger, string $externalId): string {
        $holder = $this->members->findByMessengerAccount($messenger, $externalId);
        if ($holder === null) {
            $this->members->moveMessengerAccount($messenger, $externalId, $issuer->id);
            $this->links->log($issuer->id, 'link', $messenger, $externalId);
            $this->logger->notice('An account was linked', ['member' => $issuer->id, 'channel' => $messenger]);
            $this->tellOthers($issuer->id, $messenger, sprintf(t('link.linked'), self::messengerTitle($messenger)));
            return sprintf(t('link.linked'), self::messengerTitle($messenger));
        }
        if ($holder->id === $issuer->id) {
            return t('link.already');
        }
        // the member of the accounts from .env stays: the start, the A2A key and the jobs of the owner hold its number
        // of two such members, the one of the first account from .env (the first owner) stays
        [$stays, $leaves] = $this->anchor($holder) < $this->anchor($issuer) ? [$holder, $issuer] : [$issuer, $holder];
        $read = $this->readPersonal;
        $memory = $read === null ? '' : self::quietly(static fn(): string => $read($leaves->id), '');
        try {
            $report = $this->merge->merge($leaves->id, $stays->id, self::higher($stays->role, $leaves->role), $stays->status === MemberStatus::Active || $leaves->status === MemberStatus::Active ? MemberStatus::Active : $stays->status);
        } catch (Throwable $e) {
            $this->logger->warning('Members were not merged', ['from' => $leaves->id, 'into' => $stays->id, 'error' => $e->getMessage()]);
            return t('link.failed');
        }
        $append = $this->appendPersonal;
        if (trim($memory) !== '' && $append !== null) {
            self::quietly(static fn() => $append($stays->id, "\n\n" . $memory), null);
        }
        if ($this->agentOwners instanceof AgentOwnerDirectory) {
            // a former owner may have been merged: whose personal secrets are hidden is read anew
            $this->agentOwners->forget();
        }
        $this->links->log($stays->id, 'merge', $messenger, $externalId, $leaves->id, $report);
        $this->logger->notice('Members were merged', ['from' => $leaves->id, 'into' => $stays->id, 'renamed' => count($report['renamed'])]);
        $text = sprintf(t('link.merged'), self::messengerTitle($messenger), self::nameOf($leaves));
        $this->tellOthers($stays->id, $messenger, $text);
        return $text;
    }

    /** spec: brief/participants.md#связь-аккаунтов — the person learns of the link in every messenger they have */
    private function tellOthers(int $memberId, string $except, string $text): void {
        foreach ($this->members->messengerAccounts($memberId) as $messenger => $id) {
            if ($messenger !== $except && ($chat = HomeMessenger::chatOf($messenger, $id)) !== null) {
                $this->tell($chat, $text);
            }
        }
    }

    private function tell(string $chat, string $text): void {
        try {
            $this->messenger->send(new OutgoingMessage($chat, $text));
        } catch (Throwable $e) {
            $this->logger->notice('A note about a link was not sent', ['error' => $e->getMessage()]);
        }
    }

    private function settled(IncomingCallback $callback, string $outcome): void {
        $message = $callback->messageId;
        if ($message !== null) {
            self::quietly(fn() => $this->messenger->edit($callback->chatId, $message, $outcome), null);
        }
    }

    /** The place of the member's first account in the order of .env; PHP_INT_MAX — none of theirs is there. */
    private function anchor(Member $member): int {
        if ($this->configured === null) {
            return PHP_INT_MAX;
        }
        $mine = $this->members->messengerAccounts($member->id);
        $place = 0;
        foreach ($this->configured->all() as $messenger => $id) {
            if (($mine[$messenger] ?? null) === $id) {
                return $place;
            }
            $place++;
        }
        return PHP_INT_MAX;
    }

    /** The higher of two roles: one with the permission owner, else the one first in the owners' order. */
    public static function higher(Role $a, Role $b): Role {
        if ($a->isAgentOwner() !== $b->isAgentOwner()) {
            return $a->isAgentOwner() ? $a : $b;
        }
        return $b->position() < $a->position() ? $b : $a;
    }

    /** How a messenger is named to a person. */
    public static function messengerTitle(string $messenger): string {
        return $messenger === 'ws' ? 'WebSocket API' : ucfirst($messenger);
    }

    /** A code as the person may type it: any case, spaces and dashes do not count. */
    private static function hash(string $code): string {
        return hash('sha256', strtoupper((string) preg_replace('~[\s-]+~', '', $code)));
    }

    private static function nameOf(Member $member): string {
        return $member->displayName ?? ('#' . $member->id);
    }

    /** @param array<string, string> $identities */
    private static function list(array $identities): string {
        $parts = [];
        foreach ($identities as $messenger => $id) {
            $parts[] = self::messengerTitle($messenger) . ' ' . $id;
        }
        return $parts === [] ? '—' : implode(', ', $parts);
    }

    /**
     * @template T
     * @param Closure(): T $work
     * @param T $fallback
     * @return T
     */
    private static function quietly(Closure $work, mixed $fallback): mixed {
        try {
            return $work();
        } catch (Throwable) {
            return $fallback;
        }
    }
}
