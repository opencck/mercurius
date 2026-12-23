<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent\Tool;

use Amp\NullCancellation;
use Amp\PHPUnit\AsyncTestCase;
use DateTimeImmutable;
use OpenCCK\App\Agent\Tool\Messaging\PublicChannelPostTool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Domain\Group\PublicChannel;
use OpenCCK\Test\Support\FakeMessenger;
use OpenCCK\Test\Support\InMemoryPublicChannelRepository;

/**
 * Posts in a channel: what is published is seen; publishing, editing and deleting wait for the owner's card.
 */
final class PublicChannelPostToolTest extends AsyncTestCase {
    private FakeMessenger $chat;
    private InMemoryPublicChannelRepository $publicChannels;
    private PublicChannelPostTool $tool;
    private ToolContext $context;

    protected function setUp(): void {
        parent::setUp();
        $this->chat = new FakeMessenger();
        $this->publicChannels = new InMemoryPublicChannelRepository();
        $this->publicChannels->save(new PublicChannel('telegram', '-1002', 'Блог', true, true, false, true));
        $this->publicChannels->save(new PublicChannel('telegram', '-1003', 'Старый', false, false, false, false));
        $this->tool = new PublicChannelPostTool($this->chat, $this->publicChannels);
        $this->context = new ToolContext(1, 1, new Member(1, MemberType::Human, Role::admin(), null), new NullCancellation());
    }

    private function sandboxed(): ToolContext {
        $policy = new \OpenCCK\Domain\Agent\MemberPolicy(null, new \OpenCCK\Domain\Agent\RunLimits(30, 1000, 900, 120), new \OpenCCK\Domain\Agent\SandboxLimits(100, 10, 5, 1000, 1), true);
        return new ToolContext(1, 1, new Member(1, MemberType::Human, Role::admin(), null), new NullCancellation(), $policy);
    }

    /** spec: brief/channels.md#подпись-к-файлу */
    public function testAPostWithAPictureIsOneMessage(): void {
        $sandbox = new \OpenCCK\Test\Support\FakeSandbox();
        $sandbox->files[1]['images/cover.png'] = 'PNG';
        $tool = new PublicChannelPostTool($this->chat, $this->publicChannels, $sandbox);
        $args = ['action' => 'publish', 'channel' => 'Блог', 'text' => '**Новость**', 'image' => 'images/cover.png'];

        $result = $tool->execute($args, $this->sandboxed());
        self::assertFalse($result->isError, $result->content);
        self::assertSame([['-1002', 'photo', ['name' => 'cover.png', 'bytes' => 'PNG', 'caption' => '**Новость**'], null]], $this->chat->content);
        self::assertSame([\Mercurius\Messenger\ParseMode::Markdown], $this->chat->captionModes);
        self::assertSame([], $this->chat->log, 'no second message');
        self::assertStringContainsString('**Новость**', $tool->execute(['action' => 'history', 'channel' => 'Блог'], $this->sandboxed())->content);
    }

    /** spec: brief/channels.md#подпись-к-файлу */
    public function testTheCardAndTheGrantTellAPictureFromAText(): void {
        $args = ['action' => 'publish', 'channel' => 'Блог', 'text' => 'Новость', 'image' => "a.png\nКанал: Другой"];

        self::assertSame('channel:publish_image:-1002', $this->tool->grantKey($args), 'a grant of texts does not cover a picture');
        self::assertStringContainsString('a.png Канал: Другой', $this->tool->describe($args), 'the name of the file stays one line');
        self::assertStringContainsString('«Блог»', $this->tool->describe($args));
    }

    /** spec: brief/channels.md#подпись-к-файлу */
    public function testAPictureThatCannotGoIsRefusedBeforeTheChannel(): void {
        $sandbox = new \OpenCCK\Test\Support\FakeSandbox();
        $sandbox->files[1]['notes.txt'] = 'text';
        $sandbox->files[1]['a.png'] = 'PNG';
        $tool = new PublicChannelPostTool($this->chat, $this->publicChannels, $sandbox);
        $args = ['action' => 'publish', 'channel' => 'Блог', 'text' => 'Новость', 'image' => 'a.png'];

        self::assertTrue($tool->execute(['image' => 'notes.txt'] + $args, $this->sandboxed())->isError, 'not a picture');
        self::assertTrue($tool->execute(['image' => 'none.png'] + $args, $this->sandboxed())->isError, 'no such file');
        self::assertTrue($tool->execute(['action' => 'edit', 'message_id' => 5] + $args, $this->sandboxed())->isError, 'a published picture stays');
        self::assertTrue($tool->execute($args, $this->context)->isError, 'a member without a sandbox');
        self::assertTrue($this->tool->execute($args, $this->sandboxed())->isError, 'no sandbox');
        self::assertSame([], $this->chat->content);
    }

    /** spec: brief/channels.md#подпись-к-файлу */
    public function testTheReasonOfALongCaptionIsTold(): void {
        $sandbox = new \OpenCCK\Test\Support\FakeSandbox();
        $sandbox->files[1]['a.png'] = 'PNG';
        $this->chat->mediaError = \Mercurius\Messenger\SendResult::failed(\Mercurius\Messenger\SendErrorKind::TooLong, 'the caption has 1025 characters, the limit is 1024');
        $tool = new PublicChannelPostTool($this->chat, $this->publicChannels, $sandbox);
        $result = $tool->execute(['action' => 'publish', 'channel' => 'Блог', 'text' => 'Новость', 'image' => 'a.png'], $this->sandboxed());

        self::assertTrue($result->isError);
        self::assertStringContainsString('1025', $result->content);
        self::assertSame([], $this->publicChannels->posts('telegram', '-1002', 5));
    }

    public function testChangesAreIrreversibleAndGrantedPerActionAndChannel(): void {
        self::assertSame(DangerClass::Read, $this->tool->danger(['action' => 'history']));
        self::assertSame(DangerClass::Irreversible, $this->tool->danger(['action' => 'publish']));
        self::assertSame(DangerClass::Irreversible, $this->tool->danger(['action' => 'delete']));
        self::assertSame('channel:publish:-1002', $this->tool->grantKey(['action' => 'publish', 'channel' => 'блог', 'text' => 'x']));
        self::assertSame('channel:delete:-1002', $this->tool->grantKey(['action' => 'delete', 'channel' => '-1002', 'message_id' => 5]));
        $card = $this->tool->describe(['action' => 'publish', 'channel' => 'Блог', 'text' => "Первая строка\nВторая строка"]);
        self::assertStringContainsString('«Блог»', $card);
        self::assertStringContainsString("Первая строка\nВторая строка", $card, 'the card shows the whole post');
    }

    public function testAPublishedPostGoesToTheChannelAndItsHistory(): void {
        $result = $this->tool->execute(['action' => 'publish', 'text' => 'Привет, подписчики'], $this->context);

        self::assertFalse($result->isError, $result->content);
        self::assertSame([['send', '-1002', 'Привет, подписчики']], $this->chat->log, 'the only available channel is taken');
        self::assertSame('Привет, подписчики', $this->publicChannels->posts('telegram', '-1002', 5)[0]->text ?? null);
        $edit = $this->tool->execute(['action' => 'edit', 'channel' => 'Блог', 'message_id' => 100, 'text' => 'Привет всем'], $this->context);
        self::assertFalse($edit->isError, $edit->content);
        self::assertSame('Привет всем', $this->publicChannels->post('telegram', '-1002', '100')?->text);
        self::assertStringContainsString('Привет всем', $this->tool->execute(['action' => 'history', 'channel' => 'Блог'], $this->context)->content);
    }

    public function testWithoutTheRightOrTheChannelNothingIsSent(): void {
        self::assertTrue($this->tool->execute(['action' => 'delete', 'channel' => 'Блог', 'message_id' => 5], $this->context)->isError, 'no right to delete');
        self::assertTrue($this->tool->execute(['action' => 'publish', 'channel' => 'Старый', 'text' => 'x'], $this->context)->isError, 'not an admin there any more');
        self::assertTrue($this->tool->execute(['action' => 'publish', 'channel' => 'Нет такого', 'text' => 'x'], $this->context)->isError);
        self::assertTrue($this->tool->execute(['action' => 'publish', 'channel' => 'Блог', 'text' => 'ключ sk-or-v1-' . str_repeat('a', 40)], $this->context)->isError, 'no secrets in a post');
        self::assertSame([], $this->chat->log);
        $list = $this->tool->execute(['action' => 'list'], $this->context)->content;
        self::assertStringContainsString('«Блог» (-1002): публикация, правка', $list);
        self::assertStringContainsString('«Старый» (-1003): недоступен', $list);
    }

    /** spec: brief/channels.md#возможности-мессенджера — a refusal names the messenger of the channel */
    public function testARefusalNamesTheMessengerOfTheChannel(): void {
        $this->chat->sendResults[] = \Mercurius\Messenger\SendResult::failed(\Mercurius\Messenger\SendErrorKind::Forbidden, 'no');

        $refused = $this->tool->execute(['action' => 'publish', 'channel' => 'Блог', 'text' => 'Привет'], $this->context);

        self::assertTrue($refused->isError);
        self::assertSame(sprintf(\Mercurius\I18n\t('tool.public_channel_post.channel_refused_post'), 'Telegram'), $refused->content);
    }
}
