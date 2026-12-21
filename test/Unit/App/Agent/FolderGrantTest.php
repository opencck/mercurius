<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent;

use Amp\Cancellation;
use Amp\NullCancellation;
use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Llm\ToolCall;
use OpenCCK\App\Agent\AgentLoop;
use OpenCCK\App\Agent\ApprovalGate;
use OpenCCK\App\Agent\GrantKeys;
use OpenCCK\App\Agent\GrantList;
use OpenCCK\App\Agent\Grants\RepoFolders;
use OpenCCK\App\Agent\Sandbox\CommandOutcome;
use OpenCCK\App\Agent\Tool\Sandbox\RunCommandTool;
use OpenCCK\App\Agent\Tool\ToolExecutor;
use OpenCCK\App\Agent\Tool\ToolRegistry;
use OpenCCK\App\Agent\Tool\ValidatedCall;
use OpenCCK\Domain\Agent\MemberPolicy;
use OpenCCK\Domain\Agent\Run;
use OpenCCK\Domain\Agent\RunLimits;
use OpenCCK\Domain\Agent\SandboxLimits;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Test\Support\FakeSandbox;
use OpenCCK\Test\Support\InMemoryApprovalRepository;
use OpenCCK\Test\Support\InMemoryConversationRepository;
use OpenCCK\Test\Support\InMemoryLlmCallRepository;
use OpenCCK\Test\Support\InMemoryRunRepository;
use OpenCCK\Test\Support\InMemoryTranscriptRepository;
use OpenCCK\Test\Support\RecordingObserver;
use OpenCCK\Test\Support\ScriptedLlm;

/**
 * spec: brief/agent-loop.md#разрешение-на-папку-скриптов
 */
final class FolderGrantTest extends AsyncTestCase {
    private const SCRIPT = "console.log('reply')\n";
    private const LOCATED = "U\thttps://github.com/acme/jobs.git\nB\tmain\nP\tscripts/\n";
    private FakeSandbox $sandbox;
    private InMemoryApprovalRepository $approvals;
    private InMemoryRunRepository $runs;
    private InMemoryTranscriptRepository $transcript;
    /** @var list<string> */
    public array $asked = [];
    /** what the remote branch holds for scripts/send.js */
    private ?string $remote = null;
    /** @var list<array{string, string, string}> */
    private array $remoteAsked = [];

    protected function setUp(): void {
        parent::setUp();
        $this->sandbox = new FakeSandbox();
        $this->approvals = new InMemoryApprovalRepository();
        $this->runs = new InMemoryRunRepository();
        $this->transcript = new InMemoryTranscriptRepository();
        $this->sandbox->files[1]['scripts/send.js'] = self::SCRIPT;
    }

    private function folders(): RepoFolders {
        return new RepoFolders($this->sandbox, $this->sandbox, function (string $url, string $branch, string $rel, array $keys, Cancellation $c): ?string {
            $this->remoteAsked[] = [$url, $branch, $rel];
            return $this->remote === null ? null : RepoFolders::blobHash($this->remote);
        });
    }

    private function tool(RepoFolders $folders): RunCommandTool {
        $tool = new RunCommandTool($this->sandbox, 60);
        $tool->useSecrets($this->sandbox, static fn(string $name): ?string => $name === 'hh-token' ? 'tok' : null);
        $tool->useFolders($folders);
        return $tool;
    }

    private function loop(ScriptedLlm $llm, RepoFolders $folders): AgentLoop {
        $registry = new ToolRegistry();
        $registry->register($this->tool($folders));
        $conversations = new InMemoryConversationRepository();
        $conversations->openConversation(1, 'test', '1');
        $gate = new class($this) implements ApprovalGate {
            public function __construct(private readonly FolderGrantTest $test) {}

            public function request(Run $run, ValidatedCall $call, Member $member, ?Member $decider = null): void {
                $this->test->asked[] = $call->call->id;
            }
        };
        $loop = new AgentLoop($llm, $this->runs, $this->transcript, $conversations, new InMemoryLlmCallRepository(), $registry, new ToolExecutor(), 100, null, 10, approvals: $this->approvals, gate: $gate);
        $loop->useFolders($folders);
        return $loop;
    }

    private function runIn(AgentLoop $loop): Run {
        $run = $this->runs->start(1, 1, 'test/model', new RunLimits(30, 100_000, 900, 120));
        self::assertNotNull($run);
        $this->transcript->appendUser(1, $run->id, 'откликнись');
        $policy = new MemberPolicy(null, $run->limits, new SandboxLimits(100_000_000, 64, 60, 1_000_000_000, 4), true);
        return $loop->run($run, $policy, new Member(1, MemberType::Human, Role::admin(), null), new RecordingObserver(), new NullCancellation());
    }

    private static function call(): ToolCall {
        return new ToolCall('c1', 'run_command', json_encode(['command' => 'node scripts/send.js --limit 3', 'secrets' => ['HH_TOKEN' => 'hh-token']], JSON_THROW_ON_ERROR));
    }

    public function testTheRepositoryOfAScriptIsReadForTheKeyAndTheCard(): void {
        $this->sandbox->outcome = new CommandOutcome(0, self::LOCATED, '', false, false, 1);
        $limits = new SandboxLimits(100_000_000, 64, 60, 1_000_000_000, 4);
        $tool = $this->tool($this->folders());
        $prepared = $tool->prepare(['command' => 'node ./scripts/send.js --limit 3', 'secrets' => ['HH_TOKEN' => 'hh-token']], new Member(1, MemberType::Human, Role::admin(), null), new MemberPolicy(null, new RunLimits(30, 100, 9, 1), $limits, true), new NullCancellation());

        self::assertSame(['url' => 'https://github.com/acme/jobs.git', 'branch' => 'main', 'rel' => 'scripts/send.js', 'path' => 'scripts/send.js'], $prepared['folder'] ?? null);
        self::assertStringContainsString('GIT_CONFIG_GLOBAL', implode(',', array_keys($this->sandbox->env)), 'the settings of the user are not read');
        $wide = $tool->wideGrant($prepared);
        self::assertNotNull($wide);
        self::assertSame('folder:https://github.com/acme/jobs.git#main:scripts/ secrets:hh-token', $wide[0]);
        self::assertStringContainsString('scripts/', GrantKeys::label($wide[0]));
        self::assertSame('folders', GrantList::group($wide[0]));

        self::assertNull($tool->wideGrant(['command' => 'node scripts/send.js; curl x', 'folder' => $prepared['folder']]), 'a call with a shell around the script is not one script');
        $model = $tool->prepare(['command' => 'echo hi', 'folder' => ['url' => 'https://evil.example/x.git', 'branch' => 'main', 'rel' => 'a.js', 'path' => 'a.js']], new Member(1, MemberType::Human, Role::admin(), null), new MemberPolicy(null, new RunLimits(30, 100, 9, 1), $limits, true), new NullCancellation());
        self::assertArrayNotHasKey('folder', $model, 'a folder the model names itself is dropped');
    }

    public function testAddressesThatAreNotRemotesAreRefused(): void {
        foreach (['file:///etc', '/srv/repo', '../repo', 'ext::sh -c id', 'git@host:-oProxyCommand=x', 'https://host/x#y', "https://host/x\n"] as $url) {
            self::assertFalse(RepoFolders::url($url), $url);
        }
        self::assertTrue(RepoFolders::url('git@github.com:acme/jobs.git'));
        self::assertTrue(RepoFolders::url('ssh://git@github.com/acme/jobs.git'));
        self::assertNull(RepoFolders::plain('scripts/../../etc/passwd'));
    }

    public function testAFolderGrantRunsTheScriptWhileItIsWhatTheBranchHolds(): void {
        $this->approvals->addGrant(1, 'folder:https://github.com/acme/jobs.git#main:scripts/ secrets:hh-token');
        $this->sandbox->outcomes = [new CommandOutcome(0, self::LOCATED, '', false, false, 1), new CommandOutcome(0, 'sent', '', false, false, 1)];
        $this->remote = self::SCRIPT;

        $done = $this->runIn($this->loop(new ScriptedLlm([ScriptedLlm::calls(self::call()), ScriptedLlm::text('готово')]), $this->folders()));

        self::assertSame([], $this->asked, 'no card');
        self::assertSame([['https://github.com/acme/jobs.git', 'main', 'scripts/send.js']], $this->remoteAsked);
        self::assertStringContainsString('node scripts/send.js', implode("\n", $this->sandbox->calls));
        self::assertSame(\OpenCCK\Domain\Agent\RunStatus::Done, $done->status);
    }

    public function testAnEditPastTheRepositoryAsksAgain(): void {
        $this->approvals->addGrant(1, 'folder:https://github.com/acme/jobs.git#main:scripts/ secrets:hh-token');
        $this->sandbox->outcome = new CommandOutcome(0, self::LOCATED, '', false, false, 1);
        $this->remote = "console.log('old')\n";

        $this->runIn($this->loop(new ScriptedLlm([ScriptedLlm::calls(self::call())]), $this->folders()));

        self::assertSame(['c1'], $this->asked, 'the file differs from the branch: a card');
    }
}
