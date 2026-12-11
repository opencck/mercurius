<?php

declare(strict_types=1);

namespace OpenCCK\App\Api;

use OpenCCK\App\Machine\EnrollCode;
use OpenCCK\App\Machine\MachineHub;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Domain\Repository\MachineRepository;
use Psr\Log\LoggerInterface;

/**
 * The devices of the client app of a member, as the member sees them from one of them: the list, a name, revoking one
 * (the device itself too — signing out), and a code for the next device of the same member (the move to a new device).
 * Only the member's own devices of the client app; machines stay with `/machine`. A device of a member who is not the
 * agent owner still waits for the agent owner's approval after it enters, as every device does.
 *
 * spec: brief/client-app.md#вход-в-клиентское-приложение
 */
final class AppDevices {
    /** a name as `/machine name` takes it */
    private const NAME = '/^[A-Za-z0-9._-]{1,40}$/D';

    public function __construct(
        private readonly MachineRepository $machines,
        private readonly MachineHub $hub,
        private readonly EnrollCode $codes,
        private readonly string $server,
        private readonly string $serverKey,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * @return list<array{id: int, name: string, status: string, os: string, client: string, lastSeenAt: ?int, online: bool, current: bool}>
     */
    public function list(Member $m, int $current): array {
        $out = [];
        foreach ($this->machines->live() as $d) {
            if ($d->memberId !== $m->id || $d->type !== Machine::TYPE_CHAT || $d->status === Machine::REVOKED) {
                continue;
            }
            $out[] = ['id' => $d->id, 'name' => $d->name, 'status' => $d->status, 'os' => $d->info['os'], 'client' => $d->client,
                'lastSeenAt' => $d->lastSeenAt, 'online' => $this->hub->online($d->id), 'current' => $d->id === $current];
        }
        return $out;
    }

    /** @throws AppChatError */
    public function rename(Member $m, int $id, string $name): void {
        $device = $this->own($m, $id, 'rename');
        if (preg_match(self::NAME, $name) !== 1) {
            throw new AppChatError(AppChatError::TITLE);
        }
        $this->machines->rename($device->id, $name);
    }

    /** Revokes a device of the member and ends its connection; the device that asks may revoke itself (sign out). */
    public function revoke(Member $m, int $id): void {
        $device = $this->own($m, $id, 'revoke');
        $this->machines->setStatus($device->id, Machine::REVOKED, $m->id);
        $this->hub->close($device->id);
        $this->logger->info('App device revoked by its member', ['member' => $m->id, 'device' => $device->id]);
    }

    /**
     * A code for the next device of the same member, as a line `mdc1.` the device shows as a QR or text. The code is not
     * bound to a key: the new device makes its key after it reads the line. It lives 10 minutes, once.
     *
     * @return array{line: string, code: string, server: string, serverKey: string}
     * @throws AppChatError limit — the member holds as many live codes as allowed
     */
    public function invite(Member $m): array {
        try {
            $code = $this->codes->issue($m->id, null, 'ws:p' . $m->id, null, Machine::TYPE_CHAT, null, 'device');
        } catch (\OverflowException) {
            throw new AppChatError(AppChatError::LIMIT);
        }
        $this->logger->info('App device code issued', ['member' => $m->id]);
        $json = json_encode(['server' => $this->server, 'key' => $this->serverKey, 'code' => $code], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        return ['line' => 'mdc1.' . rtrim(strtr(base64_encode($json), '+/', '-_'), '='), 'code' => $code, 'server' => $this->server, 'serverKey' => $this->serverKey];
    }

    /**
     * A code that connects a machine of the signed-in member: the same code the tool machine_connect gives, for the
     * connect client the desktop client carries. The member's own context; news of the machine go to the member's chat of
     * the client app. The owner of the agent — the machine is active at once; a member — it waits for the owner's card
     * (DeviceEndpoint decides at the handshake). The code goes only to the device that asked: never to a chat or a log.
     *
     * spec: brief/client-app.md#доступ-агента-к-устройству-из-клиента
     * spec: brief/connections.md#регистрация-машины
     *
     * @return array{code: string, server: string, serverKey: string, expires: int}
     * @throws AppChatError limit — the member holds as many live machine codes as allowed
     */
    public function machineCode(Member $m): array {
        try {
            $code = $this->codes->issue($m->id, null, 'ws:p' . $m->id, null, Machine::TYPE_MACHINE, null, 'device');
        } catch (\OverflowException) {
            throw new AppChatError(AppChatError::LIMIT);
        }
        $this->logger->info('Machine code issued to the client app', ['member' => $m->id]);
        return ['code' => $code, 'server' => $this->server, 'serverKey' => $this->serverKey, 'expires' => time() + EnrollCode::TTL];
    }

    /** @throws AppChatError not_found — no such device of the client app of this member */
    private function own(Member $m, int $id, string $action): Machine {
        $device = $this->machines->byId($id);
        if ($device === null || $device->memberId !== $m->id || $device->type !== Machine::TYPE_CHAT || $device->status === Machine::REVOKED) {
            $this->logger->notice('App device refused', ['member' => $m->id, 'device' => $id, 'action' => $action]);
            throw new AppChatError(AppChatError::NOT_FOUND);
        }
        return $device;
    }
}
