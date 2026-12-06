<?php

declare(strict_types=1);

namespace OpenCCK\App\Machine;

use Amp\CancelledException;
use Amp\TimeoutCancellation;
use Closure;
use Mercurius\Device\Channel;
use Mercurius\Device\DeviceKey;
use Mercurius\Device\Handshake;
use Mercurius\Device\MethodNotFound;
use Mercurius\Device\Policy;
use Mercurius\Device\ProtocolError;
use Mercurius\Device\Session;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Domain\Repository\MachineRepository;
use Psr\Log\LoggerInterface;

/**
 * Who of those who knock at /connect/ws gets in. The handshake proves both keys; then a known key comes back as it
 * was, an unknown one needs a live connect code — the owner's code lets the machine in at once, a participant's
 * leaves it waiting for the owner's card. Nothing but the handshake is read before "ready".
 *
 * spec: brief/connections.md#регистрация-машины
 * ref: references/hermes-agent/gateway/pairing.py@e96221f:L29-L37 — short-lived pairing codes with attempt limits;
 *      here the code is long and random, the limit is on handshakes per address
 */
final class DeviceEntrance {
    /** machines of one participant waiting for the owner */
    public const MAX_PENDING = 5;

    /**
     * @param Closure(int): bool $isOwner whether a participant is an owner of the agent
     * @param Closure(Machine): void $onPending a new machine of a participant: the owner's card
     * @param Closure(Machine): void $onEnrolled a new machine got in: news to the chat it was connected from
     */
    public function __construct(
        private readonly MachineRepository $machines,
        private readonly EnrollCodes $codes,
        private readonly MachineHub $hub,
        private readonly DeviceKey $serverKey,
        private readonly string $audience,
        private readonly Policy $policy,
        private readonly Closure $isOwner,
        private readonly Closure $onPending,
        private readonly Closure $onEnrolled,
        private readonly LoggerInterface $logger,
        /** seconds for each step of the handshake */
        private readonly float $stepTimeout = 10.0,
        /** the published client release: ready names it to the machine, which offers `update` */
        private readonly ?ConnectRelease $release = null,
        /** serves desktop clients (role "chat"); null — they are refused */
        private readonly ?DeviceChat $chat = null,
    ) {}

    /**
     * Runs the handshake on a fresh connection. In — the machine and its session, attached to the hub; refused or
     * gone — null, and the connection is closed.
     *
     * @return array{Machine, Session}|null
     */
    public function admit(Channel $channel, string $address): ?array {
        try {
            $hello = $this->text($channel);
            if ($hello === null) {
                return null;
            }
            try {
                $pending = Handshake::challenge($hello, $this->serverKey, $this->audience, $this->policy);
            } catch (ProtocolError $e) {
                if ($e->reason === 'version') {
                    return $this->deny($channel, 'version', 'protocol version not supported', Session::CLOSE_VERSION, $address);
                }
                $channel->close(Session::CLOSE_PROTOCOL, $e->reason);
                $this->logger->notice('Machine handshake refused', ['reason' => $e->reason, 'address' => $address]);
                return null;
            }
            $channel->sendText($pending->json);
            $auth = $this->text($channel);
            if ($auth === null) {
                return null;
            }
            if (!Handshake::verifyAuth($auth, $pending, $this->serverKey->fingerprint(), $this->audience)) {
                return $this->deny($channel, 'auth', 'the signature of the device does not verify', Session::CLOSE_DENIED, $address);
            }
            $hello = $pending->hello;
            $machine = $this->machines->byFingerprint($hello->fingerprint);
            $new = false;
            if ($machine === null) {
                // spec: brief/connections.md#вход-клиента-без-мессенджеров — a desktop client comes with a desktop
                //       code only, and only when the server serves chat devices; a code of one kind never lets the other in
                if ($hello->role === Machine::ROLE_CHAT && $this->chat === null) {
                    return $this->deny($channel, 'role', 'this role cannot connect here', Session::CLOSE_DENIED, $address, $hello->fingerprint);
                }
                $grant = $hello->enroll === null ? null : $this->codes->spend($hello->enroll, $hello->role);
                if ($grant === null) {
                    return $this->deny($channel, 'enroll', 'unknown device: ask the agent for a new connect command', Session::CLOSE_DENIED, $address, $hello->fingerprint);
                }
                $owner = ($this->isOwner)($grant['principalId']);
                if ($hello->role === Machine::ROLE_CHAT && !$owner) {
                    // desktop codes are issued by the owner (a command on the server); a participant's own request
                    // with the owner's card is not open yet
                    return $this->deny($channel, 'enroll', 'unknown device: ask the owner for a new code', Session::CLOSE_DENIED, $address, $hello->fingerprint);
                }
                if (!$owner && $this->machines->pendingOf($grant['principalId']) >= self::MAX_PENDING) {
                    return $this->deny($channel, 'pending_limit', 'too many machines wait for the owner', Session::CLOSE_DENIED, $address, $hello->fingerprint);
                }
                $machine = $this->machines->add($grant['principalId'], $grant['projectId'], self::name($hello->info['host']), $hello->role, $hello->fingerprint, $hello->key, $hello->info, $owner ? Machine::ACTIVE : Machine::PENDING, $grant['chatId'], $grant['threadId']);
                $new = true;
            } elseif ($machine->status === Machine::REVOKED) {
                return $this->deny($channel, 'revoked', 'this machine was disconnected: ask the agent for a new connect command', Session::CLOSE_DENIED, $address, $hello->fingerprint);
            } elseif ($machine->role !== $hello->role) {
                return $this->deny($channel, 'role', 'this key is registered with another role', Session::CLOSE_DENIED, $address, $hello->fingerprint);
            }
            $chat = $this->chat;
            $session = new Session($channel, $this->policy, $machine->role === Machine::ROLE_CHAT && $chat !== null ? $chat->handler($machine) : static function (string $method, mixed $params, Session $s): mixed {
                throw new MethodNotFound();
            });
            if (!$this->hub->attach($machine->id, $session, $machine->role === Machine::ROLE_CHAT)) {
                return $this->deny($channel, 'linked', 'this machine is already connected', Session::CLOSE_LINKED, $address, $hello->fingerprint);
            }
            // revoked between the lookup and now: the place is not kept
            $fresh = $this->machines->byId($machine->id);
            if ($fresh === null || $fresh->status === Machine::REVOKED) {
                $this->hub->detach($machine->id, $session);
                return $this->deny($channel, 'revoked', 'this machine was disconnected', Session::CLOSE_DENIED, $address, $hello->fingerprint);
            }
            try {
                $channel->sendText(Handshake::ready((string) $fresh->id, $fresh->name, $fresh->status, $this->release?->forTarget($hello->info['os'], $hello->info['arch'])));
                $this->machines->seen($fresh->id, $hello->client, $hello->info, $hello->capabilities);
                $this->logger->info('Machine connected', ['machine' => $fresh->id, 'status' => $fresh->status, 'fingerprint' => $hello->fingerprint, 'new' => $new]);
                if ($new) {
                    ($this->onEnrolled)($fresh);
                    if ($fresh->status === Machine::PENDING) {
                        ($this->onPending)($fresh);
                    }
                }
            } catch (\Throwable $e) {
                // the caller never gets the session, so its finally would not free the place: free it here, or the
                // machine stays "already connected" until a restart
                $this->hub->detach($fresh->id, $session);
                $session->close();
                $channel->close(Session::CLOSE_PROTOCOL, 'failed');
                throw $e;
            }
            return [$fresh, $session];
        } catch (CancelledException) {
            $channel->close(Session::CLOSE_PROTOCOL, 'timeout');
            return null;
        }
    }

    /** A message of the handshake: text, small, in time; anything else closes the connection. */
    private function text(Channel $channel): ?string {
        $message = $channel->receive(new TimeoutCancellation($this->stepTimeout));
        if ($message === null) {
            return null;
        }
        [$binary, $text] = $message;
        if ($binary || strlen($text) > Handshake::MAX_MESSAGE) {
            $channel->close(Session::CLOSE_PROTOCOL, $binary ? 'binary_in_handshake' : 'too_big');
            return null;
        }
        return $text;
    }

    /** The device is turned away: the answer says why, the connection closes. */
    private function deny(Channel $channel, string $code, string $message, int $close, string $address, string $fingerprint = ''): null {
        try {
            $channel->sendText(Handshake::denied($code, $message));
        } catch (\Throwable) {
            // gone already
        }
        $channel->close($close, $code);
        $this->logger->notice('Machine refused', ['code' => $code, 'address' => $address, 'fingerprint' => $fingerprint]);
        return null;
    }

    /** The host name as the machine's name: a few safe characters, the rest dropped; "machine" when nothing is left. */
    public static function name(string $host): string {
        $name = substr(preg_replace('/[^A-Za-z0-9._-]+/', '', $host) ?? '', 0, 40);
        return $name === '' ? 'machine' : $name;
    }
}
