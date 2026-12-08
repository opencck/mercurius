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

    /** spec: brief/channels.md#мессенджеры-общая-модель — a refusal names the messenger of the channel */
    public function testARefusalNamesTheMessengerOfTheChannel(): void {
        $this->chat->sendResults[] = \Mercurius\Messenger\SendResult::failed(\Mercurius\Messenger\SendErrorKind::Forbidden, 'no');

        $refused = $this->tool->execute(['action' => 'publish', 'channel' => 'Блог', 'text' => 'Привет'], $this->context);

        self::assertTrue($refused->isError);
        self::assertSame(sprintf(\Mercurius\I18n\t('tool.public_channel_post.channel_refused_post'), 'Telegram'), $refused->content);
    }
}
