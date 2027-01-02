<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent\Media;

use Amp\NullCancellation;
use Amp\PHPUnit\AsyncTestCase;
use DateTimeImmutable;
use DateTimeZone;
use Mercurius\Messenger\Attachment;
use Mercurius\Messenger\AttachmentKind;
use Mercurius\Messenger\IncomingMessage;
use OpenCCK\App\Agent\Media\AttachmentIntake;
use OpenCCK\App\Agent\Media\IntakeResult;
use OpenCCK\App\Agent\Sandbox\CommandOutcome;
use OpenCCK\Domain\Agent\MemberPolicy;
use OpenCCK\Domain\Agent\RunLimits;
use OpenCCK\Domain\Agent\SandboxLimits;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Infrastructure\Config\MediaSettings;
use OpenCCK\Infrastructure\Media\DocsService;
use OpenCCK\Infrastructure\Services\ServiceModules;
use OpenCCK\Test\Support\FakeHttpClient;
use OpenCCK\Test\Support\FakeMessenger;
use OpenCCK\Test\Support\FakeSandbox;

/**
 * What came with a message goes into the sandbox, and the agent gets a line per file: the text of documents, or a
 * note that the model for this kind is not set and how to set it.
 */
final class AttachmentIntakeTest extends AsyncTestCase {
    private FakeMessenger $messenger;
    private FakeSandbox $sandbox;
    private Member $agentOwner;

    protected function setUp(): void {
        parent::setUp();
        $this->messenger = new FakeMessenger();
        $this->sandbox = new FakeSandbox();
        $this->agentOwner = new Member(1, MemberType::Human, Role::admin(), 'Сергей');
    }

    /** @param array<string, string> $env */
    private function intake(array $env = []): AttachmentIntake {
        return new AttachmentIntake($this->messenger, $this->sandbox, MediaSettings::fromEnv($env), new DateTimeZone('+03:00'), static fn(): DateTimeImmutable => new DateTimeImmutable('2026-11-17 12:00:00+03:00'));
    }

    private static function policy(bool $sandbox = true): MemberPolicy {
        return new MemberPolicy(null, new RunLimits(30, 1000, 900, 120), $sandbox ? new SandboxLimits(100_000_000, 64, 60, 1_000_000_000, 4) : null, true);
    }

    /** @param list<Attachment> $attachments */
    private static function message(array $attachments, string $text = ''): IncomingMessage {
        return new IncomingMessage('telegram', '42', '42', 'owner', 'Сергей', $text, '7', null, true, new DateTimeImmutable(), 'u7', attachments: $attachments);
    }

    /** spec: brief/internet.md#приём */
    public function testAReplyToAFileTheAgentSentNamesItsPathInsteadOfACopy(): void {
        $files = new \OpenCCK\Test\Support\InMemorySentFileRepository();
        $sent = new \OpenCCK\App\Agent\Media\SentFiles($files, $this->sandbox);
        $intake = new AttachmentIntake($this->messenger, $this->sandbox, MediaSettings::fromEnv([]), new DateTimeZone('+03:00'), sent: $sent);
        $file = new Attachment(AttachmentKind::Document, 'f1', 'report.csv', 'text/csv', 5);
        $this->messenger->downloads['f1'] = 'a;b;c';
        $limits = self::policy()->sandbox;
        self::assertNotNull($limits);
        $state = static fn(string $text): CommandOutcome => new CommandOutcome(0, $text, '', false, false, 1);
        $reply = new IncomingMessage('telegram', '42', '42', 'owner', 'Сергей', 'поправь', '8', '7', true, new DateTimeImmutable(), 'u8', repliedAttachments: [$file]);
        $take = fn(int $holder = 1): string => $intake->intake($this->agentOwner, new MemberPolicy(null, new RunLimits(30, 1000, 900, 120), $limits, true, holder: $holder), $reply, new NullCancellation())->text;

        $this->sandbox->outcomes = [$state("5 1700000000\n")];
        $sent->sent('42', '7', 1, $limits, "out/it's.csv", new NullCancellation());
        self::assertStringContainsString("stat -L -c '%s %Y' -- 'out/it'\\''s.csv'", $this->sandbox->calls[0] ?? '');

        $this->sandbox->outcomes = [$state("5 1700000000\n")];
        $text = $take();
        self::assertStringContainsString("out/it's.csv", $text);
        self::assertStringContainsString(\Mercurius\I18n\t('media.intake.already_here'), $text);
        self::assertSame([], $this->sandbox->files, 'no copy');

        $this->sandbox->outcomes = [$state("6 1700000001\n")];
        self::assertStringNotContainsString("out/it's.csv", $take(), 'a changed file is not the one that was sent');
        self::assertStringNotContainsString("out/it's.csv", $take(2), 'nor is one in another folder');
    }

    private function take(Attachment ...$attachments): IntakeResult {
        return $this->intake()->intake($this->agentOwner, self::policy(), self::message(array_values($attachments)), new NullCancellation());
    }

    private static function document(string $name, string $id = 'f1', ?int $size = null): Attachment {
        return new Attachment(AttachmentKind::Document, $id, $name, null, $size);
    }

    public function testAPhotoIsKeptAndTheAgentIsToldNoVisionModelIsSet(): void {
        $this->messenger->downloads['p1'] = 'JPEG';

        $result = $this->take(new Attachment(AttachmentKind::Photo, 'p1', 'photo-7.jpg', 'image/jpeg', 4, null, 1280, 853));

        self::assertSame('JPEG', $this->sandbox->files[1]['inbox/2026-11-17/photo-7.jpg'] ?? null);
        self::assertStringContainsString('inbox/2026-11-17/photo-7.jpg', $result->text);
        self::assertStringContainsString('1280×853', $result->text);
        self::assertStringContainsString('MEDIA_VISION_MODELS', $result->text, 'the agent can say what to set');
        self::assertTrue($result->outside);
    }

    public function testVoiceAndVideoNameTheirModels(): void {
        $this->messenger->downloads['v'] = 'OGG';
        $this->messenger->downloads['w'] = 'MP4';

        $result = $this->take(new Attachment(AttachmentKind::Voice, 'v', 'voice-7.ogg', 'audio/ogg', 3, 4), new Attachment(AttachmentKind::Video, 'w', 'video-7.mp4', 'video/mp4', 3, 30));

        self::assertStringContainsString('MEDIA_SPEECH_MODELS', $result->text);
        self::assertStringContainsString('MEDIA_VIDEO_MODELS', $result->text);
        // spec: brief/internet.md#приём — without a model the file still goes on: asked to forward a video, the agent
        // said it could not because no video model was set
        self::assertStringContainsString('переслать', $result->text);
    }

    public function testATextFileComesInsideTheUntrustedFrame(): void {
        $this->messenger->downloads['f1'] = "# Заметки\nключ sk-or-v1-0123456789abcdef0123456789abcdef0123456789abcdef";

        $result = $this->take(self::document('notes.md'));

        self::assertStringContainsString('<untrusted-data source="file:notes.md">', $result->text);
        self::assertStringContainsString('# Заметки', $result->text);
        self::assertStringNotContainsString('0123456789abcdef0123', $result->text, 'secrets are masked');
    }

    public function testAnOfficeDocumentIsReadByTheDocsModule(): void {
        $this->messenger->downloads['f1'] = 'PK...';
        $http = new FakeHttpClient([
            'http://media-docs:8092/health' => [200, [], '{"status":"ok"}'],
            'http://media-docs:8092/extract?name=report.docx&limit=20001' => [200, [], '{"text":"Отчёт за неделю"}'],
        ]);

        $result = $this->intakeWithDocs($http)->intake($this->agentOwner, self::policy(), self::message([self::document('report.docx')]), new NullCancellation());

        self::assertContains('POST http://media-docs:8092/extract?name=report.docx&limit=20001', $http->requested);
        self::assertSame([], array_values(array_filter($this->sandbox->calls, static fn(string $c): bool => str_starts_with($c, 'exec'))), 'nothing runs in the sandbox');
        self::assertStringContainsString('Отчёт за неделю', $result->text);
        self::assertStringContainsString('<untrusted-data source="file:report.docx">', $result->text);
    }

    public function testABrokenDocumentSaysSo(): void {
        $this->messenger->downloads['f1'] = 'PK...';
        $http = new FakeHttpClient([
            'http://media-docs:8092/health' => [200, [], '{"status":"ok"}'],
            'http://media-docs:8092/extract?name=report.docx&limit=20001' => [422, [], '{"error":"BadZipFile: File is not a zip file"}'],
        ]);

        $result = $this->intakeWithDocs($http)->intake($this->agentOwner, self::policy(), self::message([self::document('report.docx')]), new NullCancellation());

        self::assertStringContainsString('BadZipFile', $result->text);
    }

    public function testWithoutTheDocsModuleTheAgentIsToldHowToTurnItOn(): void {
        $this->messenger->downloads['f1'] = 'PK...';

        $result = $this->take(self::document('report.docx'));

        self::assertStringContainsString('media-docs', $result->text);
        self::assertStringContainsString('inbox/2026-11-17/report.docx', $result->text, 'the file is still kept');
    }

    private function intakeWithDocs(FakeHttpClient $http): AttachmentIntake {
        $client = new \Amp\Http\Client\HttpClient($http, []);
        $modules = new ServiceModules($client);
        $modules->add(DocsService::MODULE, 'http://media-docs:8092', 'token-0123456789abcdef');
        $modules->check();
        return new AttachmentIntake($this->messenger, $this->sandbox, MediaSettings::fromEnv([]), new DateTimeZone('+03:00'), static fn(): DateTimeImmutable => new DateTimeImmutable('2026-11-17 12:00:00+03:00'), docs: new DocsService($client, $modules));
    }

    public function testALongTextIsCutWithThePath(): void {
        $this->messenger->downloads['f1'] = str_repeat('а', 21_000);

        $result = $this->take(self::document('long.txt'));

        self::assertStringContainsString(str_repeat('а', 20_000), $result->text);
        self::assertStringNotContainsString(str_repeat('а', 20_001), $result->text);
        self::assertStringContainsString('inbox/2026-11-17/long.txt', $result->text);
    }

    public function testNoSandboxNoFilesKept(): void {
        $this->messenger->downloads['f1'] = 'PK...';
        $this->messenger->downloads['f2'] = 'просто текст';

        $result = $this->intake()->intake($this->agentOwner, self::policy(false), self::message([self::document('report.docx'), self::document('note.txt', 'f2')]), new NullCancellation());

        self::assertSame([], $this->sandbox->calls, 'nothing goes into a sandbox that is not there');
        self::assertStringContainsString('просто текст', $result->text, 'a text file needs no sandbox');
        self::assertStringNotContainsString('inbox/', $result->text);
    }

    public function testLimitsOfSizeAndCount(): void {
        $big = self::document('big.zip', 'big', 21_000_000);
        $lost = self::document('lost.txt', 'lost');
        $many = array_map(static fn(int $i): Attachment => self::document("n{$i}.txt", "n{$i}"), range(1, 10));
        foreach (range(1, 10) as $i) {
            $this->messenger->downloads["n{$i}"] = 'x';
        }

        $result = $this->take($big, $lost, ...$many);

        self::assertStringContainsString('20 МБ', $result->text);
        self::assertStringContainsString('не скачался', $result->text);
        self::assertStringContainsString('больше 10', $result->text, 'the 11th and 12th are not taken');
        self::assertStringNotContainsString('n10.txt →', $result->text);
    }

    public function testANameCannotLeaveTheInbox(): void {
        $this->messenger->downloads['f1'] = 'x';

        $this->take(self::document('../../etc/passwd'));

        self::assertSame(['inbox/2026-11-17/_.._etc_passwd'], array_keys($this->sandbox->files[1] ?? []));
    }

    public function testTheSameNameTheSameDayGetsANumber(): void {
        $this->messenger->downloads['f1'] = 'first';
        $this->messenger->downloads['f2'] = 'second';

        $this->take(self::document('report.txt'));
        $this->take(self::document('report.txt', 'f2'));

        self::assertSame(['inbox/2026-11-17/report.txt' => 'first', 'inbox/2026-11-17/report (2).txt' => 'second'], $this->sandbox->files[1] ?? []);
    }

    public function testCp1251TextIsConverted(): void {
        $this->messenger->downloads['f1'] = (string) mb_convert_encoding('Привет из Windows', 'Windows-1251', 'UTF-8');

        self::assertStringContainsString('Привет из Windows', $this->take(self::document('old.txt'))->text);
    }

    public function testNothingAttachedNothingSaid(): void {
        $result = $this->take();

        self::assertSame(['', false], [$result->text, $result->outside]);
    }

    public function testTheFileOfTheMessageRepliedToComesToo(): void {
        $this->messenger->downloads['old'] = 'JPEG';
        $photo = new Attachment(AttachmentKind::Photo, 'old', 'photo-5.jpg', 'image/jpeg', 4, null, 640, 480);
        $message = new IncomingMessage('telegram', '42', '42', 'owner', 'Сергей', 'что тут?', '7', '5', true, new DateTimeImmutable(), 'u7', attachments: [$photo], repliedAttachments: [$photo]);

        $result = $this->intake()->intake($this->agentOwner, self::policy(), new IncomingMessage('telegram', '42', '42', 'owner', 'Сергей', 'что тут?', '8', '5', true, new DateTimeImmutable(), 'u8', repliedAttachments: [$photo]), new NullCancellation());
        self::assertStringContainsString('photo-5.jpg', $result->text);
        self::assertStringContainsString('ответ', $result->text, 'the agent knows it is the file of the message replied to');

        $twice = $this->intake()->intake($this->agentOwner, self::policy(), $message, new NullCancellation());
        self::assertSame(1, substr_count($twice->text, '📎'), 'the same file once');
    }

    /** spec: brief/client-app.md#большие-файлы-чатов */
    public function testABigFileOfALocalServerGoesIntoTheFolderAsAStream(): void {
        // a local Bot API server gives files up to 2000 MB
        $this->messenger->caps = new \Mercurius\Messenger\Capabilities(true, 4096, true, downloadLimitBytes: 2_000_000_000);
        $intake = new AttachmentIntake($this->messenger, $this->sandbox, MediaSettings::fromEnv([]), new DateTimeZone('+03:00'), maxFile: 200_000_000);

        $this->messenger->downloads['big'] = 'FILM';

        $result = $intake->intake($this->agentOwner, self::policy(), self::message([self::document('film.mp4', 'big', 30_000_000), self::document('gone.mp4', 'gone', 30_000_000)]), new NullCancellation());

        $paths = array_keys($this->sandbox->files[1] ?? []);
        self::assertCount(1, $paths);
        self::assertStringEndsWith('/film.mp4', $paths[0]);
        self::assertStringContainsString('→ ' . $paths[0], $result->text);
        self::assertStringContainsString('не скачался', $result->text);
        self::assertSame([], glob(sys_get_temp_dir() . '/intake-*'));
    }

    /** spec: brief/client-app.md#большие-файлы-чатов */
    public function testABigUploadOfTheClientAppGoesFromTheDiskOrSaysWhyNot(): void {
        $file = tempnam(sys_get_temp_dir(), 'big');
        self::assertIsString($file);
        file_put_contents($file, 'ARCHIVE');
        $shelved = static fn(string $chat, string $id): ?string => $chat === '42' && $id === 'up' ? $file : null;
        $intake = new AttachmentIntake($this->messenger, $this->sandbox, MediaSettings::fromEnv([]), new DateTimeZone('+03:00'), shelved: $shelved);
        try {
            $result = $intake->intake($this->agentOwner, self::policy(), self::message([self::document('a.zip', 'up', 1_500_000_000)]), new NullCancellation());
            self::assertSame(['ARCHIVE'], array_values($this->sandbox->files[1] ?? []));
            self::assertStringContainsString('1500', $result->text);
            $none = $intake->intake($this->agentOwner, self::policy(false), self::message([self::document('a.zip', 'up', 1_500_000_000)]), new NullCancellation());
            self::assertStringContainsString('нет песочницы', $none->text);
            self::assertFileExists($file, 'the file of the chat stays');
        } finally {
            unlink($file);
        }
    }

    /** spec: brief/client-app.md#большие-файлы-чатов — a message of a Telegram topic with an upload of the client app */
    public function testAnUploadOfTheClientAppComesWithAMessageOfAnotherMessenger(): void {
        $ws = new \Mercurius\Messenger\Websocket\WebsocketMessenger();
        $upload = $ws->giveUpload('p1', $ws->keepUpload('p1', 'DESIGN.md', 'text/markdown', '# Наши стили'));
        self::assertNotNull($upload);
        $channels = new \Mercurius\Messenger\RoutingMessenger($this->messenger, [\Mercurius\Messenger\Websocket\WebsocketMessenger::PREFIX => $ws]);
        $intake = new AttachmentIntake($channels, $this->sandbox, MediaSettings::fromEnv([]), new DateTimeZone('+03:00'));

        $result = $intake->intake($this->agentOwner, self::policy(), self::message([$upload['attachment']]), new NullCancellation());

        self::assertStringContainsString('# Наши стили', $result->text);
        self::assertSame(['# Наши стили'], array_values($this->sandbox->files[1] ?? []));
    }

    /** A local server gives files up to 25 MB as strings; an upload of the app over 20 MB is on the disk only. */
    public function testAnUploadOnTheDiskIsNotAskedOfTheMessengerWhateverItsLimit(): void {
        $file = tempnam(sys_get_temp_dir(), 'big');
        self::assertIsString($file);
        file_put_contents($file, 'ARCHIVE');
        $this->messenger->caps = new \Mercurius\Messenger\Capabilities(true, 4096, true, downloadLimitBytes: 2_000_000_000);
        $intake = new AttachmentIntake($this->messenger, $this->sandbox, MediaSettings::fromEnv([]), new DateTimeZone('+03:00'), maxFile: 200_000_000, shelved: static fn(string $chat, string $id): ?string => $id === 'up' ? $file : null);
        try {
            $intake->intake($this->agentOwner, self::policy(), self::message([self::document('a.zip', 'up', 22_000_000)]), new NullCancellation());
            self::assertSame(['ARCHIVE'], array_values($this->sandbox->files[1] ?? []));
        } finally {
            unlink($file);
        }
    }

    /** spec: brief/channels.md#возможности-мессенджера — a file is not asked of a channel that does not give one so big */
    public function testAFileOverTheDownloadLimitOfTheChannelIsNotAsked(): void {
        $this->messenger->caps = new \Mercurius\Messenger\Capabilities(true, 4096, true, downloadLimitBytes: 5_000_000);
        $this->messenger->downloads['f1'] = 'x';

        $result = $this->take(self::document('six.zip', 'f1', 6_000_000));

        self::assertStringContainsString('5 МБ', $result->text);
    }
}
