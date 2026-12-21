<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Daemon;

use Amp\PHPUnit\AsyncTestCase;
use DateTimeImmutable;
use Mercurius\Messenger\IncomingMessage;
use OpenCCK\App\Daemon\DaemonEndpoint;
use OpenCCK\Domain\Agent\MemberPolicy;
use OpenCCK\Domain\Agent\RunLimits;
use OpenCCK\Domain\Agent\SandboxLimits;
use OpenCCK\Domain\Daemon\Daemon;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Test\Support\FakeKeyedTool;
use OpenCCK\Test\Support\FakeMessenger;
use OpenCCK\Test\Support\FakeSandbox;
use OpenCCK\Test\Support\InMemoryApprovalRepository;
use OpenCCK\Test\Support\InMemoryDaemonQuestionRepository;
use OpenCCK\Test\Support\InMemoryDaemonRepository;
use Psr\Log\NullLogger;

/**
 * spec: brief/agent-loop.md#точка-входа-служб
 */
final class DaemonEndpointTest extends AsyncTestCase {
    private InMemoryDaemonRepository $daemons;
    private InMemoryDaemonQuestionRepository $questions;
    private FakeMessenger $messenger;
    private InMemoryApprovalRepository $approvals;
    private FakeKeyedTool $browser;
    private Daemon $daemon;
    private Member $contextOwner;
    private bool $checked = true;
    /** @var list<string> */
    private array $lacked = [];

    protected function setUp(): void {
        parent::setUp();
        $this->daemons = new InMemoryDaemonRepository();
        $this->questions = new InMemoryDaemonQuestionRepository();
        $this->messenger = new FakeMessenger();
        $this->approvals = new InMemoryApprovalRepository();
        $this->browser = new FakeKeyedTool('browser', 'browser-script:hh.ru:abc');
        $this->contextOwner = new Member(7, MemberType::Human, Role::user(), 'Аня');
        $made = $this->daemons->create('member:7', 'replies', 'node replies.js', '.', [], true, 'always', 7);
        self::assertNotNull($made);
        $this->daemon = $made;
    }

    private function endpoint(int $perMinute = 60): DaemonEndpoint {
        return new DaemonEndpoint(
            new FakeSandbox(),
            $this->daemons,
            $this->questions,
            $this->messenger,
            $this->approvals,
            fn(int $holder, string $name): ?Daemon => $holder === 7 && $name === 'replies' ? $this->daemon : null,
            fn(string $context): Member => $this->contextOwner,
            static fn(string $context): array => ['chatId' => '7', 'threadId' => null],
            static fn(string $context, Member $m): MemberPolicy => new MemberPolicy(null, new RunLimits(30, 100, 9, 1), new SandboxLimits(100_000_000, 64, 60, 1_000_000_000, 4), true),
            fn(Daemon $d): bool => $this->checked,
            function (string $scope, string $title): void {
                $this->lacked[] = $scope;
            },
            static fn(string $prompt, int $max): array => ['text' => 'ответ на ' . $prompt, 'tokens' => 120],
            static fn(): array => ['callsPerMinute' => $perMinute, 'tokensPerDay' => 200],
            static fn(string $context, Member $m): bool => $m->id === 7,
            new NullLogger(),
            $this->browser,
            static fn(Daemon $d): int => 1,
        );
    }

    public function testADaemonWritesToThePlaceOfItsContextAndOnlyItself(): void {
        $endpoint = $this->endpoint();
        $said = $endpoint->handle(7, 'replies', 'message', ['text' => 'Откликнулся на 2 вакансии.']);
        self::assertTrue($said['ok'] ?? false);
        self::assertStringContainsString('replies', implode("\n", $this->messenger->texts('send')));
        self::assertFalse($endpoint->handle(8, 'replies', 'message', ['text' => 'x'])['ok'] ?? true, 'a holder that has no such daemon');
        self::assertFalse($endpoint->handle(7, 'replies', 'shell', [])['ok'] ?? true, 'no such method');
    }

    public function testAQuestionIsAnsweredByAReplyAndTheDaemonReadsIt(): void {
        $endpoint = $this->endpoint();
        $asked = $endpoint->handle(7, 'replies', 'ask', ['text' => 'Что на картинке капчи?', 'minutes' => 30]);
        self::assertTrue($asked['ok'] ?? false);
        $id = $asked['question'] ?? 0;
        self::assertIsInt($id);
        self::assertSame('open', $endpoint->handle(7, 'replies', 'answer', ['question' => $id])['status'] ?? null);

        $message = $this->questions->questions[$id]['message'];
        $outsider = new Member(9, MemberType::Human, Role::user(), 'Чужой');
        self::assertFalse($endpoint->answered(self::reply('кот', $message), $outsider), 'only who may answer');
        self::assertTrue($endpoint->answered(self::reply('кот', $message), $this->contextOwner));
        $read = $endpoint->handle(7, 'replies', 'answer', ['question' => $id]);
        self::assertSame(['ok' => true, 'status' => 'answered', 'answer' => 'кот'], $read);
        self::assertFalse($endpoint->answered(self::reply('ещё', $message), $this->contextOwner), 'answered once');
    }

    public function testAnIrreversibleActionNeedsAGrantOfTheDaemonAndItsFilesChecked(): void {
        $endpoint = $this->endpoint();
        $refused = $endpoint->handle(7, 'replies', 'browser', ['args' => ['action' => 'script']]);
        self::assertFalse($refused['ok'] ?? true);
        self::assertSame(['daemon:' . $this->daemon->id], $this->lacked, 'one card of what it lacked');
        self::assertSame(0, $this->runsOfBrowser());

        $this->approvals->addGrant(7, 'daemon:' . $this->daemon->id . '|browser-script:hh.ru:abc');
        self::assertTrue($endpoint->handle(7, 'replies', 'browser', ['args' => ['action' => 'script']])['ok'] ?? false);
        self::assertSame(1, $this->runsOfBrowser());

        $this->checked = false;
        $outside = $endpoint->handle(7, 'replies', 'browser', ['args' => ['action' => 'script']]);
        self::assertArrayHasKey('error', $outside, 'files not checked: counts as outside data');
    }

    public function testCallsAndTokensAreBounded(): void {
        $endpoint = $this->endpoint(2);
        self::assertTrue($endpoint->handle(7, 'replies', 'model', ['prompt' => 'капча?'])['ok'] ?? false);
        self::assertTrue($endpoint->handle(7, 'replies', 'model', ['prompt' => 'ещё'])['ok'] ?? false);
        self::assertFalse($endpoint->handle(7, 'replies', 'model', ['prompt' => 'третий'])['ok'] ?? true, 'two a minute');
        $fresh = $this->endpoint();
        self::assertTrue($fresh->handle(7, 'replies', 'model', ['prompt' => 'a'])['ok'] ?? false);
        self::assertTrue($fresh->handle(7, 'replies', 'model', ['prompt' => 'b'])['ok'] ?? false);
        self::assertFalse($fresh->handle(7, 'replies', 'model', ['prompt' => 'c'])['ok'] ?? true, '200 tokens a day');
    }

    private function runsOfBrowser(): int {
        return $this->browser->runs;
    }

    private static function reply(string $text, string $to): IncomingMessage {
        return new IncomingMessage('telegram', '7', '7', 'anya', 'Аня', $text, (string) random_int(1000, 9999), $to, true, new DateTimeImmutable(), (string) random_int(1, 999_999));
    }
}
