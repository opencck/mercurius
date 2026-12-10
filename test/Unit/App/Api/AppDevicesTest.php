<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Api;

use OpenCCK\App\Api\AppChatError;
use OpenCCK\App\Api\AppDevices;
use OpenCCK\App\Machine\EnrollCode;
use OpenCCK\App\Machine\MachineHub;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Test\Support\InMemoryMachineRepository;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/** spec: brief/client-app.md#вход-в-клиентское-приложение — the devices of a member and a code for the next one */
final class AppDevicesTest extends TestCase {
    private InMemoryMachineRepository $machines;
    private AppDevices $devices;
    private Member $vera;
    private Member $roman;

    protected function setUp(): void {
        $members = new InMemoryMemberRepository();
        $members->ensureAgentOwner('telegram', '42', 'Owner');
        $vera = $members->createVisitor('telegram', '78', 'Vera');
        $this->vera = $members->decideVisitor($vera->id, Role::user(), MemberStatus::Active) ?? $vera;
        $roman = $members->createVisitor('telegram', '77', 'Roman');
        $this->roman = $members->decideVisitor($roman->id, Role::user(), MemberStatus::Active) ?? $roman;
        $this->machines = new InMemoryMachineRepository();
        $this->devices = new AppDevices($this->machines, new MachineHub(), new EnrollCode($this->machines), 'https://agent.example', 'SHA256:' . str_repeat('ab', 32), new NullLogger());
    }

    private function device(Member $m, string $name, string $type = Machine::TYPE_CHAT): Machine {
        return $this->machines->add($m->id, null, $name, $type, 'SHA256:' . bin2hex(random_bytes(32)), 'pem', ['os' => 'windows', 'arch' => 'amd64', 'host' => 'pc', 'user' => 'u'], Machine::ACTIVE, 'ws:p' . $m->id, null);
    }

    public function testAMemberSeesOnlyTheirOwnDevicesOfTheApp(): void {
        $laptop = $this->device($this->vera, 'laptop');
        $this->device($this->vera, 'server', Machine::TYPE_MACHINE);
        $this->device($this->roman, 'other');

        $list = $this->devices->list($this->vera, $laptop->id);

        self::assertSame([[$laptop->id, 'laptop', true, 'windows']], array_map(static fn(array $d): array => [$d['id'], $d['name'], $d['current'], $d['os']], $list));
    }

    public function testRenameAndRevokeOnlyOwnDevices(): void {
        $laptop = $this->device($this->vera, 'laptop');
        $other = $this->device($this->roman, 'other');

        $this->devices->rename($this->vera, $laptop->id, 'work-pc');
        self::assertSame('work-pc', $this->machines->byId($laptop->id)?->name);

        foreach ([fn(): null => $this->devices->rename($this->vera, $other->id, 'x'), fn(): null => $this->devices->revoke($this->vera, $other->id)] as $call) {
            try {
                $call();
                self::fail('a device of another member');
            } catch (AppChatError $e) {
                self::assertSame(AppChatError::NOT_FOUND, $e->reason);
            }
        }
        $this->devices->revoke($this->vera, $laptop->id);
        self::assertSame(Machine::REVOKED, $this->machines->byId($laptop->id)?->status);
        self::assertSame([], $this->devices->list($this->vera, 0));
    }

    public function testABadNameIsRefused(): void {
        $laptop = $this->device($this->vera, 'laptop');
        $this->expectException(AppChatError::class);
        $this->devices->rename($this->vera, $laptop->id, "two\nlines");
    }

    public function testAnInviteIsALineForTheSameMemberThatAKeyedDeviceCanSpend(): void {
        $invite = $this->devices->invite($this->vera);

        self::assertStringStartsWith('mdc1.', $invite['line']);
        $decoded = json_decode(base64_decode(strtr(substr($invite['line'], 5), '-_', '+/')), true);
        self::assertIsArray($decoded);
        self::assertSame('https://agent.example', $decoded['server'] ?? null);
        self::assertSame($invite['code'], $decoded['code'] ?? null);
        self::assertSame($this->vera->id, (new EnrollCode($this->machines))->holder($invite['code'], Machine::TYPE_CHAT, 'SHA256:' . str_repeat('cd', 32)));
    }

    public function testInvitesAreBounded(): void {
        for ($i = 0; $i < EnrollCode::MAX_LIVE; $i++) {
            $this->devices->invite($this->vera);
        }
        $this->expectException(AppChatError::class);
        $this->devices->invite($this->vera);
    }
}
