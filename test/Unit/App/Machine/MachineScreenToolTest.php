<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Machine;

use Amp\NullCancellation;
use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Device\LinkParams;
use Mercurius\Device\RpcError;
use Mercurius\Device\Session;
use OpenCCK\App\Agent\GrantKeys;
use OpenCCK\App\Agent\Tool\Machines\MachineScreenTool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Agent\Tool\ToolResult;
use OpenCCK\App\Machine\MachineHub;
use OpenCCK\App\Machine\MachineScreen;
use OpenCCK\App\Machine\MachineTarget;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Agent\MemberPolicy;
use OpenCCK\Domain\Agent\RunLimits;
use OpenCCK\Domain\Agent\SandboxLimits;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Test\Support\FakeSandbox;
use OpenCCK\Test\Support\InMemoryCommandAuditRepository;
use OpenCCK\Test\Support\InMemoryMachineRepository;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use OpenCCK\Test\Support\MemoryDeviceTransport;
use Psr\Log\NullLogger;

use function Amp\async;

/**
 * spec: brief/connections.md#экран-и-ввод — a shot goes to the vision model and marks the run; every action waits for
 *       the holder's card with the agent's reason; another holder's screen is theirs to show
 */
final class MachineScreenToolTest extends AsyncTestCase {
    private InMemoryMachineRepository $machines;
    private InMemoryMemberRepository $members;
    private InMemoryCommandAuditRepository $audit;
    private MachineHub $hub;
    private FakeSandbox $sandbox;
    private MachineScreenTool $tool;
    private Member $agentOwner;
    private Member $roman;
    /** @var list<array{string, mixed}> what the machine was asked */
    private array $asked = [];
    /** a size the fake machine claims instead of the real one */
    private ?int $claim = null;
    /** @var list<string> what the vision model was asked */
    private array $looked = [];

    protected function setUp(): void {
        parent::setUp();
        $this->machines = new InMemoryMachineRepository();
        $this->members = new InMemoryMemberRepository();
        $this->audit = new InMemoryCommandAuditRepository();
        $this->hub = new MachineHub();
        $this->sandbox = new FakeSandbox();
        $this->agentOwner = $this->members->ensureAgentOwner('telegram', '42', 'Owner');
        $roman = $this->members->createVisitor('telegram', '77', 'Roman');
        $this->roman = $this->members->decideVisitor($roman->id, Role::user(), MemberStatus::Active) ?? $roman;
        $look = function (string $png, string $question, ToolContext $context): array {
            $this->looked[] = $question;
            return ['text' => 'A window "Notes" with a button Save at 640,410.', 'model' => 'vision-x', 'error' => null];
        };
        $this->tool = new MachineScreenTool(new MachineScreen($this->hub), new MachineTarget($this->machines, $this->hub), $this->machines, $this->hub, $this->members, $this->audit, $this->sandbox, $look, new NullLogger());
    }

    private function machine(Member $holder): Machine {
        $m = $this->machines->add($holder->id, null, 'desk', Machine::TYPE_MACHINE, 'SHA256:' . bin2hex(random_bytes(32)), 'k', ['os' => 'windows', 'arch' => 'amd64', 'host' => 'desk', 'user' => 'u'], Machine::ACTIVE, '42', null);
        [$server, $device] = MemoryDeviceTransport::pair();
        $session = new Session($server, new LinkParams(), static fn() => null);
        $fake = new Session($device, new LinkParams(), function (string $method, mixed $params, Session $s): mixed {
            $this->asked[] = [$method, $params];
            self::assertIsArray($params);
            if ($method === 'screen.act') {
                if (($params['keys'] ?? '') === 'ctrl+alt+delete') {
                    throw new RpcError('this key combination is never pressed', -32010);
                }
                return [];
            }
            self::assertIsInt($params['stream']);
            $stream = $s->openStream($params['stream']);
            $png = self::png(1280, 720);
            async(static function () use ($stream, $png): void {
                $stream->write($png);
                $stream->closeWrite();
            })->ignore();
            return ['width' => 1280, 'height' => 720, 'size' => $this->claim ?? strlen($png), 'sha256' => hash('sha256', $png), 'space' => ['w' => 1280, 'h' => 720, 'region' => null]];
        });
        async($session->run(...))->ignore();
        async($fake->run(...))->ignore();
        $this->hub->attach($m->id, $session);
        return $m;
    }

    /** A PNG header of the given size: enough for the checks of the server. */
    private static function png(int $w, int $h): string {
        return "\x89PNG\r\n\x1a\n" . pack('N', 13) . 'IHDR' . pack('NN', $w, $h) . "\x08\x06\x00\x00\x00" . str_repeat("\0", 100);
    }

    private function policy(Member $sender, string $context = ''): MemberPolicy {
        return (new MemberPolicy(null, new RunLimits(10, 1000, 60, 30), new SandboxLimits(1 << 30, 64, 60, 1 << 28, 2), true))->withMcpContext($context === '' ? 'member:' . $sender->id : $context);
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function prepare(array $args, ?Member $sender = null): array {
        $sender ??= $this->agentOwner;
        $prepared = $this->tool->prepare($args, $sender, $this->policy($sender), new NullCancellation());
        self::assertIsArray($prepared, is_string($prepared) ? $prepared : '');
        return $prepared;
    }

    /** @param array<string, mixed> $args */
    private function call(array $args, ?Member $sender = null, string $context = ''): ToolResult {
        $sender ??= $this->agentOwner;
        return $this->tool->execute($args, new ToolContext(1, 1, $sender, new NullCancellation(), $this->policy($sender, $context), approved: true));
    }

    /** the private chat of an agent owner may run in the shared context of the owners: the copy goes to its folder */
    public function testTheCopyOfAShotInThePrivateChatOfAnOwnerIsInTheFolderOfTheContext(): void {
        $this->machine($this->agentOwner);
        $args = $this->prepare(['action' => 'screenshot', 'machine' => 'desk']);
        $result = $this->call($args, context: 'global');
        self::assertFalse($result->isError, $result->content);
        self::assertCount(1, $this->sandbox->files[0] ?? [], 'where send_file reads in that context');
        self::assertStringContainsString('machines/screen-', $result->content);
    }

    public function testAShotIsDescribedAndMarksTheRun(): void {
        $this->machine($this->agentOwner);
        $args = $this->prepare(['action' => 'screenshot', 'machine' => 'desk']);
        self::assertSame(DangerClass::Read, $this->tool->danger($args));
        self::assertTrue($this->tool->readsOutside($args), 'a screenshot is outside data');

        $result = $this->call($args);

        self::assertFalse($result->isError, $result->content);
        self::assertStringContainsString('Save at 640,410', $result->content);
        self::assertStringContainsString('1280', $result->content);
        self::assertStringContainsString('1280x720', $this->looked[0], 'the vision model is told the size of the shot');
        self::assertCount(1, $this->sandbox->files[$this->agentOwner->id] ?? [], 'a copy in the holder\'s own folder');
        self::assertSame(['start', 'done'], array_column($this->audit->records, 'event'));
    }

    public function testAnActionWaitsForTheCardWithTheReason(): void {
        $m = $this->machine($this->agentOwner);
        $args = $this->prepare(['action' => 'click', 'machine' => 'desk', 'x' => 640, 'y' => 410, 'space' => ['w' => 1280, 'h' => 720], 'reason' => 'press Save in Notes']);
        self::assertSame(DangerClass::Irreversible, $this->tool->danger($args));
        self::assertSame('machine-screen:' . $m->id . ':click', $this->tool->grantKey($args));
        self::assertStringContainsString('press Save in Notes', $this->tool->describe($args));

        $result = $this->call($args);

        self::assertFalse($result->isError, $result->content);
        self::assertSame('screen.act', $this->asked[0][0]);
        self::assertIsArray($this->asked[0][1]);
        self::assertSame(['click', 640, 410], [$this->asked[0][1]['action'], $this->asked[0][1]['x'], $this->asked[0][1]['y']]);
    }

    public function testAnActionWithoutAReasonIsRefused(): void {
        $this->machine($this->agentOwner);
        self::assertIsString($this->tool->prepare(['action' => 'click', 'machine' => 'desk', 'x' => 1, 'y' => 1, 'space' => ['w' => 10, 'h' => 10]], $this->agentOwner, $this->policy($this->agentOwner), new NullCancellation()));
    }

    public function testABlockedComboIsRefusedBeforeTheCard(): void {
        $this->machine($this->agentOwner);
        self::assertIsString($this->tool->prepare(['action' => 'key', 'machine' => 'desk', 'keys' => 'Ctrl-Alt-Del', 'reason' => 'x'], $this->agentOwner, $this->policy($this->agentOwner), new NullCancellation()));
    }

    public function testCmdIsTheWindowsKeyForTheBlockedCombos(): void {
        self::assertTrue(MachineScreenTool::blockedKeys('cmd+l'));
        self::assertTrue(MachineScreenTool::blockedKeys('Command-L'));
        self::assertFalse(MachineScreenTool::blockedKeys('ctrl+l'));
    }

    public function testTheCardShowsWhereADragEnds(): void {
        $this->machine($this->agentOwner);
        $args = $this->prepare(['action' => 'drag', 'machine' => 'desk', 'x' => 10, 'y' => 20, 'x2' => 300, 'y2' => 400, 'space' => ['w' => 1280, 'h' => 720, 'region' => [100, 100, 740, 460]], 'reason' => 'move the file']);
        $card = $this->tool->describe($args);
        self::assertStringContainsString('300,400', $card);
        self::assertStringContainsString('100,100', $card);
    }

    public function testAShotBiggerThanItsPixelsIsNotTaken(): void {
        $this->machine($this->agentOwner);
        $this->claim = 1280 * 720 * 4 + (2 << 20);
        $result = $this->call($this->prepare(['action' => 'screenshot', 'machine' => 'desk']));
        self::assertTrue($result->isError);
    }

    public function testAnotherHoldersScreenIsTheirsToShow(): void {
        $this->machine($this->roman);
        $args = $this->prepare(['action' => 'screenshot', 'machine' => 'desk'], $this->roman);
        $args['caller'] = $this->agentOwner->id;
        self::assertSame(DangerClass::Irreversible, $this->tool->danger($args));
        self::assertStringStartsWith(GrantKeys::HELD_MACHINE, (string) $this->tool->grantKey($args));
        self::assertSame($this->roman->id, $this->tool->decider($args)?->id);

        $this->call($args, $this->agentOwner);

        self::assertSame([], $this->sandbox->files[$this->agentOwner->id] ?? [], 'no copy outside the holder\'s own folder');
    }
}
