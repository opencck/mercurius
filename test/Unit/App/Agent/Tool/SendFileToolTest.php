<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent\Tool;

use Amp\NullCancellation;
use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\App\Agent\Tool\Messaging\SendFileTool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Agent\MemberPolicy;
use OpenCCK\Domain\Agent\RunLimits;
use OpenCCK\Domain\Agent\SandboxLimits;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Test\Support\FakeMessenger;
use OpenCCK\Test\Support\FakeSandbox;
use OpenCCK\Test\Support\InMemoryConversationRepository;

/**
 * A file the agent made in the sandbox goes to the chat it was asked in, into the same forum topic.
 */
final class SendFileToolTest extends AsyncTestCase {
    private FakeSandbox $sandbox;
    private FakeMessenger $messenger;
    private InMemoryConversationRepository $conversations;
    private SendFileTool $tool;

    protected function setUp(): void {
        parent::setUp();
        $this->sandbox = new FakeSandbox();
        $this->messenger = new FakeMessenger();
        $this->conversations = new InMemoryConversationRepository();
        $this->tool = new SendFileTool($this->sandbox, $this->messenger, $this->conversations);
    }

    private function context(int $conversation, bool $withSandbox = true): ToolContext {
        return new ToolContext(3, $conversation, new Member(7, MemberType::Human, Role::admin(), null), new NullCancellation(), new MemberPolicy(null, new RunLimits(30, 1000, 900, 120), $withSandbox ? new SandboxLimits(100, 10, 5, 1000, 1) : null, true), 'c1');
    }

    public function testTheFileGoesToTheTopicItWasAskedIn(): void {
        $this->sandbox->files[7]['out/demo.pptx'] = "PK\x03\x04binary";
        $topic = $this->conversations->openConversation(7, 'telegram', '-100500', '119');

        $result = $this->tool->execute(['path' => 'out/demo.pptx', 'caption' => 'Презентация'], $this->context($topic));

        self::assertFalse($result->isError, $result->content);
        self::assertSame([['-100500', 'demo.pptx', "PK\x03\x04binary"]], $this->messenger->files);
        self::assertSame('119', $this->messenger->fileThreads[0] ?? null);
        self::assertStringContainsString('demo.pptx', $result->content);
        self::assertSame(DangerClass::Write, $this->tool->danger(['path' => 'x']), 'like an answer in the same chat: no card');
    }

    /** spec: brief/channels.md#подпись-к-файлу */
    public function testACaptionIsMarkdownAndGoesWhole(): void {
        $this->sandbox->files[7]['a.png'] = 'PNG';
        $topic = $this->conversations->openConversation(7, 'telegram', '-100500', '119');
        $caption = '**Обложка** ' . str_repeat('я', 1500);

        $sent = $this->tool->execute(['path' => 'a.png', 'caption' => $caption], $this->context($topic));
        self::assertFalse($sent->isError, $sent->content);
        self::assertSame($caption, $this->messenger->content[0][2]['caption'] ?? null, 'the limit is the messenger\'s: nothing is cut on the way');
        self::assertSame([\Mercurius\Messenger\ParseMode::Markdown], $this->messenger->captionModes);

        $this->messenger->mediaError = \Mercurius\Messenger\SendResult::failed(\Mercurius\Messenger\SendErrorKind::TooLong, 'the caption has 1510 characters, the limit is 1024');
        $refused = $this->tool->execute(['path' => 'a.png', 'caption' => $caption], $this->context($topic));
        self::assertTrue($refused->isError);
        self::assertStringContainsString('1024', $refused->content);
    }

    /**
     * spec: brief/channels.md#личные-сообщения-участникам — a file goes from the sandbox to the channel as a stream, up to
     *       the limit of the channel's server (50 MB of the cloud Bot API, 2000 MB of a local one), never whole in memory
     *       (otherwise a video of 7.8 MB is refused, and the agent compresses it believing in a limit of 5 MB)
     */
    public function testAFileGoesAsAStreamUpToTheLimitOfTheChannel(): void {
        $this->sandbox->files[7]['video/clip.mp4'] = str_repeat('v', 120);
        $topic = $this->conversations->openConversation(7, 'telegram', '-100500', '119');
        $this->messenger->uploadLimit = 200;

        $sent = $this->tool->execute(['path' => 'video/clip.mp4'], $this->context($topic));
        self::assertFalse($sent->isError, $sent->content);
        self::assertSame(['clip.mp4'], $this->messenger->streamed, 'from the disk, not from a string');
        self::assertSame(str_repeat('v', 120), $this->messenger->content[0][2]['bytes'] ?? null);

        $this->messenger->uploadLimit = 100;
        $refused = $this->tool->execute(['path' => 'video/clip.mp4'], $this->context($topic));
        self::assertTrue($refused->isError);
        self::assertStringContainsString('100', $refused->content, 'the limit of the channel is named');
    }

    public function testInATaskOfAnotherAgentTheFileGoesWithTheAnswer(): void {
        $this->sandbox->files[7]['out/report.pdf'] = 'PDF';
        $task = $this->conversations->openConversation(7, 'a2a', 'a2a-7-ctx-1');
        $answered = [];
        $tool = new SendFileTool($this->sandbox, $this->messenger, $this->conversations, answerTask: static function (int $runId, string $name, string $bytes) use (&$answered): bool {
            $answered[] = [$runId, $name, $bytes];
            return true;
        });

        $result = $tool->execute(['path' => 'out/report.pdf'], $this->context($task));

        self::assertFalse($result->isError, $result->content);
        self::assertSame([[3, 'report.pdf', 'PDF']], $answered);
        self::assertSame([], $this->messenger->files, 'not to a chat');
    }

    public function testAMissingFileOrNoSandboxIsAnError(): void {
        $chat = $this->conversations->openConversation(7, 'telegram', '42');

        self::assertTrue($this->tool->execute(['path' => 'none.pptx'], $this->context($chat))->isError);
        self::assertTrue($this->tool->execute(['path' => 'none.pptx'], $this->context($chat, false))->isError);
        self::assertSame([], $this->messenger->files);
    }

    public function testAFileTheMessengerDidNotTakeIsReported(): void {
        $this->sandbox->files[7]['a.txt'] = 'x';
        $chat = $this->conversations->openConversation(7, 'telegram', '42');
        $this->messenger->sendFileFails = true;

        $result = $this->tool->execute(['path' => 'a.txt'], $this->context($chat));

        self::assertTrue($result->isError);
    }

    /** spec: brief/channels.md#возможности-мессенджера — the file limit is that of the chat's channel too */
    public function testTheLimitIsTheChannelsUploadLimit(): void {
        $this->sandbox->files[7]['video/clip.mp4'] = str_repeat('v', 160);
        $topic = $this->conversations->openConversation(7, 'telegram', '-100500', '119');
        $this->messenger->uploadLimit = 1000;
        $this->messenger->caps = new \Mercurius\Messenger\Capabilities(true, 4096, true, uploadLimitBytes: 150);

        $refused = $this->tool->execute(['path' => 'video/clip.mp4'], $this->context($topic));

        self::assertTrue($refused->isError);
        self::assertStringContainsString('150', $refused->content);
    }
}
