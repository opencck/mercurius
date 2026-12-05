<?php

declare(strict_types=1);

namespace OpenCCK\App\Service;

use Closure;
use Mercurius\Messenger\Button;
use Mercurius\Messenger\CallbackHandler;
use Mercurius\Messenger\Channel;
use Mercurius\Messenger\IncomingCallback;
use Mercurius\Messenger\OutgoingMessage;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberKind;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Domain\Repository\AccountLinkRepository;
use OpenCCK\Domain\Repository\MemberRepository;
use OpenCCK\Domain\Repository\PrincipalMerge;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

use function Mercurius\I18n\t;

/**
 * One person in several messengers is one participant: /link gives a one-time code, /link <code> in another messenger
 * gives that account to whoever issued the code; a participant who already held the account is merged in. A link that
 * touches an owner waits for an owner's card: the code may have leaked, and the account would get every right of the
 * owner. Nothing here knows a messenger: an account is a channel and an id.
 *
 * spec: brief/participants.md#связь-учётных-записей
 */
final class AccountLinks implements CallbackHandler {
    public const PREFIX = 'lk';
    /** ref: references/hermes-agent/gateway/pairing.py@e96221f:L29-L30 (ALPHABET, CODE_LENGTH) — no letters that look alike */
    public const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    public const LENGTH = 8;
    /** a code lives ten minutes (hermes: an hour — there a stranger waits for the owner, here the person types it) */
    public const TTL = 600;
    /** attempts to enter a code from one account in an hour, right or wrong */
    public const ATTEMPTS = 5;

    /**
     * @param OwnerDirectory|string $owners where an owner's card goes
     * @param (Closure(int): string)|null $readPersonal the personal memory file of a participant ('' — none)
     * @param (Closure(int, string): void)|null $appendPersonal adds a text to the personal memory file of a participant
     */
    public function __construct(
        private readonly MemberRepository $principals,
        private readonly AccountLinkRepository $links,
        private readonly PrincipalMerge $merge,
        private readonly Channel $channel,
        private readonly OwnerDirectory|string $owners,
        private readonly ?Closure $readPersonal = null,
        private readonly ?Closure $appendPersonal = null,
        private readonly LoggerInterface $logger = new NullLogger(),
        /** the owner's accounts from .env: never unlinked, and their participant is never merged away */
        private readonly ?OwnerAccounts $configured = null,
    ) {}

    /**
     * A code shown where others read it is spent at once: anyone there could enter it and take the issuer's account.
     */
    public function burn(string $code): void {
        $this->links->take(self::hash($code));
    }

    /** The answer to /link without a code: a new code; the former one stops working. */
    public function issue(Member $who): string {
        if ($who->kind !== MemberKind::Human) {
            return t('link.agent');
        }
        $code = '';
        for ($i = 0; $i < self::LENGTH; $i++) {
            $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }
        // only the hash is kept: a leaked database gives no living code
        $this->links->issue($who->id, self::hash($code), self::TTL);
        return sprintf(t('link.code'), $code, intdiv(self::TTL, 60));
    }

    /** The answer to /link <code> from an account. */
    public function redeem(string $channel, string $externalId, ?string $name, string $code): string {
        if ($this->links->attempts($channel, $externalId, time() - 3600) >= self::ATTEMPTS) {
            return t('link.too_many');
        }
        $this->links->attempt($channel, $externalId);
        $issuer = ($id = $this->links->take(self::hash($code))) === null ? null : $this->principals->find($id);
        if ($issuer === null) {
            return t('link.bad_code');
        }
        $holder = $this->principals->findByIdentity($channel, $externalId);
        if ($holder?->id === $issuer->id) {
            return t('link.already');
        }
        if ($issuer->kind !== MemberKind::Human || ($holder !== null && $holder->kind !== MemberKind::Human)) {
            return t('link.agent');
        }
        // an account the owner refused stays refused: a member's code does not let it in
        $heldByOwner = $holder !== null && $holder->isOwner();
        if ($holder !== null && $holder->status === MemberStatus::Rejected) {
            return t('link.rejected');
        }
        // the owner's account joins nobody: whoever got the owner to type their code would get every right of the
        // owner; the owner issues the code and enters it in the account to join
        if ($heldByOwner && !$issuer->isOwner()) {
            return t('link.owner_issues');
        }
        // one account per messenger: the owner's cards, their chats and /unlink know one there
        $mine = $this->principals->identities($issuer->id);
        if (isset($mine[$channel])) {
            return sprintf(t('link.same_messenger'), self::messenger($channel), $channel);
        }
        if ($issuer->isOwner() || $heldByOwner) {
            $request = $this->links->pend($issuer->id, $channel, $externalId, $name);
            $this->channel->send(new OutgoingMessage(OwnerDirectory::chat($this->owners), sprintf(t('link.owner_card'), self::nameOf($issuer), self::messenger($channel), $externalId), buttons: [[
                new Button(t('link.owner_yes'), sprintf('%s:%d:y', self::PREFIX, $request)),
                new Button(t('link.owner_no'), sprintf('%s:%d:n', self::PREFIX, $request)),
            ]]));
            return t('link.wait_owner');
        }
        return $this->link($issuer, $channel, $externalId);
    }

    /** An owner decides a link that touches an owner. */
    public function handleCallback(IncomingCallback $callback): void {
        if (preg_match('/^' . self::PREFIX . ':(\d+):([yn])$/', $callback->data, $m) !== 1 || ($request = $this->links->pending((int) $m[1])) === null) {
            $this->channel->answerCallback($callback->callbackId, t('link.gone'));
            return;
        }
        $this->links->dropPending((int) $m[1]);
        $issuer = $this->principals->find($request['principal']);
        $chat = HomeChannel::chatOf($request['channel'], $request['external']);
        if ($m[2] === 'n' || $issuer === null) {
            $this->channel->answerCallback($callback->callbackId, t('link.owner_declined'));
            if ($chat !== null) {
                $this->tell($chat, t('link.owner_declined'));
            }
            $this->settled($callback, t('link.owner_declined'));
            return;
        }
        $answer = $this->link($issuer, $request['channel'], $request['external']);
        $this->channel->answerCallback($callback->callbackId);
        if ($chat !== null) {
            $this->tell($chat, $answer);
        }
        // the card (its copies are with every owner) says what was decided; the person gets the result as a message,
        // so a chat that holds both does not read it twice
        $this->settled($callback, $answer === t('link.failed') ? $answer : t('link.card_approved'));
    }

    /** The answer to /unlink <messenger>. */
    public function unlink(Member $who, string $channel): string {
        $channel = strtolower(trim($channel));
        $mine = $this->principals->identities($who->id);
        if ($channel === '') {
            return sprintf(t('link.unlink_usage'), implode(', ', array_keys($mine)));
        }
        if (!isset($mine[$channel])) {
            return sprintf(t('link.unlink_none'), self::messenger($channel));
        }
        // the account from .env would make a new, empty owner at its next message
        if ($this->configured?->owns($channel, $mine[$channel]) === true) {
            return sprintf(t('link.unlink_config'), self::messenger($channel));
        }
        if (!$this->principals->unbindIdentity($who->id, $channel)) {
            return t('link.unlink_last');
        }
        $this->links->log($who->id, 'unlink', $channel, $mine[$channel]);
        $this->logger->notice('An account was unlinked', ['principal' => $who->id, 'channel' => $channel]);
        return sprintf(t('link.unlinked'), self::messenger($channel));
    }

    /**
     * spec: brief/participants.md#связь-учётных-записей — the person sees their accounts, the owner everyone's
     */
    public function identities(Member $who): string {
        if (!$who->isOwner()) {
            return sprintf(t('self.channels.identities'), self::list($this->principals->identities($who->id)));
        }
        $all = [];
        foreach ($this->principals->all() as $member) {
            if ($member->kind === MemberKind::Human && ($ids = $this->principals->identities($member->id)) !== []) {
                $all[] = self::nameOf($member) . ' — ' . self::list($ids);
            }
        }
        return sprintf(t('self.channels.identities_all'), implode('; ', $all));
    }

    /** The account passes to the issuer; its former participant merges in — into an owner, never out of one. */
    private function link(Member $issuer, string $channel, string $externalId): string {
        $holder = $this->principals->findByIdentity($channel, $externalId);
        if ($holder === null) {
            $this->principals->moveIdentity($channel, $externalId, $issuer->id);
            $this->links->log($issuer->id, 'link', $channel, $externalId);
            $this->logger->notice('An account was linked', ['principal' => $issuer->id, 'channel' => $channel]);
            $this->tellOthers($issuer->id, $channel, sprintf(t('link.linked'), self::messenger($channel)));
            return sprintf(t('link.linked'), self::messenger($channel));
        }
        if ($holder->id === $issuer->id) {
            return t('link.already');
        }
        // the participant of the accounts from .env stays: the start, the A2A key and the jobs of the owner hold its number
        // of two such participants, the one of the first account from .env (the first owner) stays
        [$stays, $leaves] = $this->anchor($holder) < $this->anchor($issuer) ? [$holder, $issuer] : [$issuer, $holder];
        $read = $this->readPersonal;
        $memory = $read === null ? '' : self::quietly(static fn(): string => $read($leaves->id), '');
        try {
            $report = $this->merge->merge($leaves->id, $stays->id, self::higher($stays->role, $leaves->role), $stays->status === MemberStatus::Active || $leaves->status === MemberStatus::Active ? MemberStatus::Active : $stays->status);
        } catch (Throwable $e) {
            $this->logger->warning('Participants were not merged', ['from' => $leaves->id, 'into' => $stays->id, 'error' => $e->getMessage()]);
            return t('link.failed');
        }
        $append = $this->appendPersonal;
        if (trim($memory) !== '' && $append !== null) {
            self::quietly(static fn() => $append($stays->id, "\n\n" . $memory), null);
        }
        if ($this->owners instanceof OwnerDirectory) {
            // a former owner may have been merged: whose personal secrets are hidden is read anew
            $this->owners->forget();
        }
        $this->links->log($stays->id, 'merge', $channel, $externalId, $leaves->id, $report);
        $this->logger->notice('Participants were merged', ['from' => $leaves->id, 'into' => $stays->id, 'renamed' => count($report['renamed'])]);
        $text = sprintf(t('link.merged'), self::messenger($channel), self::nameOf($leaves));
        $this->tellOthers($stays->id, $channel, $text);
        return $text;
    }

    /** spec: brief/participants.md#связь-учётных-записей — the person learns of the link in every messenger they have */
    private function tellOthers(int $principalId, string $except, string $text): void {
        foreach ($this->principals->identities($principalId) as $channel => $id) {
            if ($channel !== $except && ($chat = HomeChannel::chatOf($channel, $id)) !== null) {
                $this->tell($chat, $text);
            }
        }
    }

    private function tell(string $chat, string $text): void {
        try {
            $this->channel->send(new OutgoingMessage($chat, $text));
        } catch (Throwable $e) {
            $this->logger->notice('A note about a link was not sent', ['error' => $e->getMessage()]);
        }
    }

    private function settled(IncomingCallback $callback, string $outcome): void {
        $message = $callback->messageId;
        if ($message !== null) {
            self::quietly(fn() => $this->channel->edit($callback->chatId, $message, $outcome), null);
        }
    }

    /** The place of the participant's first account in the order of .env; PHP_INT_MAX — none of theirs is there. */
    private function anchor(Member $member): int {
        if ($this->configured === null) {
            return PHP_INT_MAX;
        }
        $mine = $this->principals->identities($member->id);
        $place = 0;
        foreach ($this->configured->all() as $channel => $id) {
            if (($mine[$channel] ?? null) === $id) {
                return $place;
            }
            $place++;
        }
        return PHP_INT_MAX;
    }

    /** The higher of two roles: one with the permission owner, else the one first in the owners' order. */
    public static function higher(Role $a, Role $b): Role {
        if ($a->isOwner() !== $b->isOwner()) {
            return $a->isOwner() ? $a : $b;
        }
        return $b->position() < $a->position() ? $b : $a;
    }

    /** How a messenger is named to a person. */
    public static function messenger(string $channel): string {
        return $channel === 'ws' ? 'WebSocket API' : ucfirst($channel);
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
        foreach ($identities as $channel => $id) {
            $parts[] = self::messenger($channel) . ' ' . $id;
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
