<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Peer;

use Amp\PHPUnit\AsyncTestCase;
use DateTimeImmutable;
use Mercurius\Messenger\IncomingMessage;
use OpenCCK\App\Peer\StreamCommands;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use OpenCCK\Test\Support\InMemoryPlaceStreamRepository;
use Psr\Log\NullLogger;

use function Mercurius\I18n\t;

/**
 * spec: brief/network.md#сообщения-агента-в-места — a stream is given with writing or for reading only
 */
final class StreamCommandsTest extends AsyncTestCase {
    private InMemoryPlaceStreamRepository $streams;
    private StreamCommands $commands;
    private Member $agentOwner;
    private Member $agent;

    protected function setUp(): void {
        parent::setUp();
        $members = new InMemoryMemberRepository();
        $this->agentOwner = $members->ensureAgentOwner('telegram', '42', 'Owner');
        $this->agent = $members->createAgent('helper', Role::user());
        $this->streams = new InMemoryPlaceStreamRepository();
        $this->commands = new StreamCommands($this->streams, $members, new NullLogger());
    }

    private function say(string $command, string $argument): string {
        $message = new IncomingMessage('telegram', '-100500', '42', null, 'Owner', $command . ' ' . $argument, '1', null, false, new DateTimeImmutable(), 'u1', '7');
        return $this->commands->handle($this->agentOwner, $message, $command, $argument);
    }

    public function testGiveDefaultsToWrite(): void {
        $this->say('/stream', 'give helper');

        self::assertTrue($this->streams->of($this->agent->id)[0]->write);
    }

    public function testGiveReadOnly(): void {
        $answer = $this->say('/stream', 'give helper read');

        self::assertFalse($this->streams->of($this->agent->id)[0]->write);
        self::assertStringContainsString(t('peer.streams.read_only'), $answer);
    }

    public function testWriteToggle(): void {
        $this->say('/stream', 'give helper');
        $id = $this->streams->of($this->agent->id)[0]->id;

        $off = $this->say('/stream', 'write #' . $id . ' off');
        self::assertFalse($this->streams->find($id)?->write);
        self::assertStringContainsString(sprintf(t('peer.streams.write_off'), 'helper'), $off);

        $on = $this->say('/stream', 'write ' . $id . ' on');
        self::assertTrue($this->streams->find($id)?->write);
        self::assertStringContainsString(sprintf(t('peer.streams.write_on'), 'helper'), $on);
        self::assertSame(t('peer.streams.none'), $this->say('/stream', 'write 999 on'));
    }

    public function testListShowsReadOnly(): void {
        $this->say('/stream', 'give helper read');

        self::assertStringContainsString(t('peer.streams.read_only'), $this->say('/streams', ''));
    }
}
