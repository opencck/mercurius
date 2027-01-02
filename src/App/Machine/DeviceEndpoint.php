<?php

declare(strict_types=1);

namespace OpenCCK\App\Machine;

use Amp\CancelledException;
use Amp\TimeoutCancellation;
use Closure;
use Mercurius\Device\Transport;
use Mercurius\Device\DeviceKey;
use Mercurius\Device\Handshake;
use Mercurius\Device\MethodNotFound;
use Mercurius\Device\LinkParams;
use Mercurius\Device\ProtocolError;
use Mercurius\Device\RpcError;
use Mercurius\Device\Session;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Domain\Repository\MachineRepository;
use Psr\Log\LoggerInterface;

/**
 * Who of those who knock at /connect/ws gets in. The handshake proves both keys; then a known key comes back as it
 * was, an unknown one needs a live connect code — the owner's code lets the machine in at once, a member's
 * leaves it waiting for the owner's card. Nothing but the handshake is read before "ready".
 *
 * spec: brief/connections.md#регистрация-машины
 * ref: references/hermes-agent/gateway/pairing.py@e96221f:L29-L37 — short-lived pairing codes with attempt limits;
 *      here the code is long and random, the limit is on handshakes per address
 */
final class DeviceEndpoint {
    /** machines of one member waiting for the owner */
    public const MAX_PENDING = 5;

    /**
     * @param Closure(int): bool $isAgentOwner whether a member is an owner of the agent
     * @param Closure(Machine): void $onPending a new machine of a member: the owner's card
     * @param Closure(Machine): void $onEnrolled a new machine got in: news to the chat it was connected from
     * @param (Closure(Machine): (Closure(string, mixed, Session): mixed))|null $machineHandler
     */
    public function __construct(
        private readonly MachineRepository $machines,
        private readonly EnrollCode $codes,
        private readonly MachineHub $hub,
        private readonly DeviceKey $instanceKey,
        private readonly string $audience,
        private readonly LinkParams $policy,
        private readonly Closure $isAgentOwner,
        private readonly Closure $onPending,
        private readonly Closure $onEnrolled,
        private readonly LoggerInterface $logger,
        /** seconds for each step of the handshake */
        private readonly float $stepTimeout = 10.0,
        /** the published client release: ready names it to the machine, which offers `update` */
        private readonly ?ConnectRelease $release = null,
        /** serves desktop clients (role "chat"); null — they are refused */
        private readonly ?DeviceChat $chat = null,
        /** seconds the connection that holds the place of a device has to answer when the device comes again */
        private readonly float $probeTimeout = 2.0,
        /** serves what a machine (role "machine") sends; null — nothing, every method is unknown */
        private readonly ?Closure $machineHandler = null,
    ) {}

    /**
     * Runs the handshake on a fresh connection. In — the machine and its session, attached to the hub; refused or
     * gone — null, and the connection is closed.
     *
     * @return array{Machine, Session}|null
     */
    public function admit(Transport $transport, string $address): ?array {
        try {
            $hello = $this->text($transport);
            if ($hello === null) {
                return null;
            }
            try {
                $pending = Handshake::challenge($hello, $this->instanceKey, $this->audience, $this->policy);
            } catch (ProtocolError $e) {
                if ($e->reason === 'version') {
                    return $this->deny($transport, 'version', 'protocol version not supported', Session::CLOSE_VERSION, $address);
                }
                $transport->close(Session::CLOSE_PROTOCOL, $e->reason);
                $this->logger->notice('Machine handshake refused', ['reason' => $e->reason, 'address' => $address]);
                return null;
            }
            $transport->sendText($pending->json);
            $auth = $this->text($transport);
            if ($auth === null) {
                return null;
            }
            if (!Handshake::verifyAuth($auth, $pending, $this->instanceKey->fingerprint(), $this->audience)) {
                return $this->deny($transport, 'auth', 'the signature of the device does not verify', Session::CLOSE_DENIED, $address);
            }
            $hello = $pending->hello;
            $machine = $this->machines->byFingerprint($hello->fingerprint);
            $new = false;
            if ($machine === null) {
                // spec: brief/connections.md#вход-клиента-без-мессенджеров — a desktop client comes with a desktop
                //       code only, and only when the server serves chat devices; a code of one kind never lets the other in
                if ($hello->role === Machine::TYPE_CHAT && $this->chat === null) {
                    return $this->deny($transport, 'role', 'this role cannot connect here', Session::CLOSE_DENIED, $address, $hello->fingerprint);
                }
                // the limit of waiting machines is checked before the code is spent: a refusal leaves the code usable
                $holder = $hello->enroll === null ? null : $this->codes->holder($hello->enroll, $hello->role, $hello->fingerprint);
                if ($holder !== null && !($this->isAgentOwner)($holder) && $this->machines->pendingOf($holder) >= self::MAX_PENDING) {
                    return $this->deny($transport, 'pending_limit', 'too many machines wait for the owner', Session::CLOSE_DENIED, $address, $hello->fingerprint);
                }
                $grant = $hello->enroll === null ? null : $this->codes->spend($hello->enroll, $hello->role, $hello->fingerprint);
                if ($grant === null) {
                    return $this->deny($transport, 'enroll', 'unknown device: ask the agent for a new connect command', Session::CLOSE_DENIED, $address, $hello->fingerprint);
                }
                $isAgentOwner = ($this->isAgentOwner)($grant['memberId']);
                $machine = $this->machines->add($grant['memberId'], $grant['projectId'], self::name($hello->info['host']), $hello->role, $hello->fingerprint, $hello->key, $hello->info, $isAgentOwner ? Machine::ACTIVE : Machine::PENDING, $grant['chatId'], $grant['threadId']);
                $new = true;
            } elseif ($machine->status === Machine::REVOKED) {
                return $this->deny($transport, 'revoked', 'this machine was disconnected: ask the agent for a new connect command', Session::CLOSE_DENIED, $address, $hello->fingerprint);
            } elseif ($machine->type !== $hello->role) {
                return $this->deny($transport, 'role', 'this key is registered with another role', Session::CLOSE_DENIED, $address, $hello->fingerprint);
            }
            $chat = $this->chat;
            $session = new Session($transport, $this->policy, match (true) {
                $machine->type === Machine::TYPE_CHAT && $chat !== null => $chat->handler($machine),
                // spec: brief/skills-mcp.md#раскрытие-по-проводу — a machine says when its skills changed
                $machine->type === Machine::TYPE_MACHINE && $this->machineHandler !== null => ($this->machineHandler)($machine),
                default => static function (string $method, mixed $params, Session $s): mixed {
                    throw new MethodNotFound();
                },
            });
            if (!$this->seat($machine, $session)) {
                return $this->deny($transport, 'linked', 'this machine is already connected', Session::CLOSE_LINKED, $address, $hello->fingerprint);
            }
            // revoked between the lookup and now: the place is not kept
            $fresh = $this->machines->byId($machine->id);
            if ($fresh === null || $fresh->status === Machine::REVOKED) {
                $this->hub->detach($machine->id, $session);
                return $this->deny($transport, 'revoked', 'this machine was disconnected', Session::CLOSE_DENIED, $address, $hello->fingerprint);
            }
            try {
                $transport->sendText(Handshake::ready((string) $fresh->id, $fresh->name, $fresh->status, $this->release?->forTarget($hello->info['os'], $hello->info['arch'])));
                $this->machines->seen($fresh->id, $hello->client, $hello->info, $hello->capabilities, $hello->dir, $hello->projects);
                // the news names what the machine said of itself just now
                $fresh = $this->machines->byId($fresh->id) ?? $fresh;
                $this->hub->ready($fresh->id);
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
                $transport->close(Session::CLOSE_PROTOCOL, 'failed');
                throw $e;
            }
            return [$fresh, $session];
        } catch (CancelledException) {
            $transport->close(Session::CLOSE_PROTOCOL, 'timeout');
            return null;
        }
    }

    /** Gives the device its one place; false — a connection that is alive holds it. */
    private function seat(Machine $machine, Session $session): bool {
        $held = $this->hub->session($machine->id);
        // another tab of a chat client comes in next to the live one (spec: brief/connections.md#связь-и-разрывы)
        if ($held !== null && $machine->type === Machine::TYPE_CHAT) {
            return $this->hub->attach($machine->id, $session, true);
        }
        if ($held !== null && $this->answers($held)) {
            return false;
        }
        // two that came at once: the place goes to the first
        return $this->hub->attach($machine->id, $session, $machine->type === Machine::TYPE_CHAT, false);
    }

    /**
     * Whether someone is still at the other end of the connection that holds the place. A page opened anew or a machine
     * back from sleep comes before the ping has noticed that its old connection is dead; such a one is closed here and
     * gives way. One that answers — a second tab — keeps the place. A client answers any request at once, an unknown
     * method with an error.
     *
     * spec: brief/connections.md#связь-и-разрывы
     */
    private function answers(Session $held): bool {
        try {
            $held->request('ping', null, $this->probeTimeout);
            return true;
        } catch (RpcError) {
            return true;
        } catch (\Throwable) {
            $held->close('displaced');
            return false;
        }
    }

    /** A message of the handshake: text, small, in time; anything else closes the connection. */
    private function text(Transport $transport): ?string {
        $message = $transport->receive(new TimeoutCancellation($this->stepTimeout));
        if ($message === null) {
            return null;
        }
        [$binary, $text] = $message;
        if ($binary || strlen($text) > Handshake::MAX_MESSAGE) {
            $transport->close(Session::CLOSE_PROTOCOL, $binary ? 'binary_in_handshake' : 'too_big');
            return null;
        }
        return $text;
    }

    /** The device is turned away: the answer says why, the connection closes. */
    private function deny(Transport $transport, string $code, string $message, int $close, string $address, string $fingerprint = ''): null {
        try {
            $transport->sendText(Handshake::denied($code, $message));
        } catch (\Throwable) {
            // gone already
        }
        $transport->close($close, $code);
        $this->logger->notice('Machine refused', ['code' => $code, 'address' => $address, 'fingerprint' => $fingerprint]);
        return null;
    }

    /** The host name as the machine's name: a few safe characters, the rest dropped; "machine" when nothing is left. */
    public static function name(string $host): string {
        $name = substr(preg_replace('/[^A-Za-z0-9._-]+/', '', $host) ?? '', 0, 40);
        return $name === '' ? 'machine' : $name;
    }
}
