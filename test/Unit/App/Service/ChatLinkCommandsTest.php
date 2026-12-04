<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Service;

use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\App\Service\AccountLinks;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Test\Support\AgentStack;
use OpenCCK\Test\Support\InMemoryAccountLinkRepository;
use OpenCCK\Test\Support\InMemoryPrincipalMerge;
use OpenCCK\Test\Support\ScriptedLlm;

use function Mercurius\I18n\t;

/**
 * spec: brief/participants.md#связь-учётных-записей — /link and /unlink in a private chat
 */
final class ChatLinkCommandsTest extends AsyncTestCase {
    private AgentStack $stack;

    protected function setUp(): void {
        parent::setUp();
        $this->stack = new AgentStack(new ScriptedLlm());
        $this->stack->chat->useLinks(new AccountLinks($this->stack->principals, new InMemoryAccountLinkRepository(), new InMemoryPrincipalMerge($this->stack->principals), $this->stack->channel, 'owners'));
        $this->stack->principals->ensureOwner('telegram', '42', 'Owner');
    }

    private function code(string $userId): string {
        $this->stack->say('/link', $userId);
        $sent = $this->stack->channel->texts('send');
        self::assertSame(1, preg_match('/[' . AccountLinks::ALPHABET . ']{8}/', (string) end($sent), $m), (string) end($sent));
        return $m[0] ?? '';
    }

    private function sayInWs(string $text): void {
        $this->stack->chat->handle(new \Mercurius\Messenger\IncomingMessage('ws', 'ws:w1', 'w1', null, 'Ws', $text, (string) mt_rand(), null, true, new \DateTimeImmutable(), (string) mt_rand()));
    }

    public function testAStrangerWithACodeIsNotAVisitor(): void {
        $anna = $this->stack->principals->createVisitor('telegram', '10', 'Анна');
        $this->stack->principals->decideVisitor($anna->id, Role::user(), MemberStatus::Active);
        $code = $this->code('10');

        $this->sayInWs('/link ' . $code);

        self::assertSame($anna->id, $this->stack->principals->findByIdentity('ws', 'w1')?->id, 'the account is Anna’s, no visitor was made');
        $sent = $this->stack->channel->texts('send');
        self::assertSame(sprintf(t('link.linked'), 'WebSocket API'), end($sent));
        self::assertCount(2, $this->stack->principals->all(), 'the owner and Anna only');
    }

    public function testLinkInAGroupIsRefused(): void {
        $this->stack->sayInGroup('/link');

        $sent = $this->stack->channel->texts('send');
        self::assertSame(t('link.private_only'), end($sent));
    }

    public function testACodeShownInAGroupIsBurned(): void {
        $anna = $this->stack->principals->createVisitor('telegram', '10', 'Анна');
        $this->stack->principals->decideVisitor($anna->id, Role::user(), MemberStatus::Active);
        $code = $this->code('10');

        $this->stack->sayInGroup('/link ' . $code, '10');
        $sent = $this->stack->channel->texts('send');
        self::assertSame(t('link.code_burned'), end($sent));

        $this->sayInWs('/link ' . $code);
        $sent = $this->stack->channel->texts('send');
        self::assertSame(t('link.bad_code'), end($sent));
    }

    public function testOnlyTheFirstWordIsTheCode(): void {
        $anna = $this->stack->principals->createVisitor('telegram', '10', 'Анна');
        $this->stack->principals->decideVisitor($anna->id, Role::user(), MemberStatus::Active);
        $code = $this->code('10');

        $this->sayInWs('/link ' . $code . "\nспасибо");

        self::assertSame($anna->id, $this->stack->principals->findByIdentity('ws', 'w1')?->id);
    }

    public function testUnlinkTheLastAccount(): void {
        $this->stack->say('/unlink telegram');

        $sent = $this->stack->channel->texts('send');
        self::assertSame(t('link.unlink_last'), end($sent));
    }
}
