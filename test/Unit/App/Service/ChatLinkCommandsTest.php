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

    public function testAStrangerWithACodeIsNotAVisitor(): void {
        $anna = $this->stack->principals->createVisitor('telegram', '10', 'Анна');
        $this->stack->principals->decideVisitor($anna->id, Role::user(), MemberStatus::Active);
        $code = $this->code('10');

        $this->stack->say('/link ' . $code, '77');

        self::assertSame($anna->id, $this->stack->principals->findByIdentity('telegram', '77')?->id, 'the account is Anna’s, no visitor was made');
        $sent = $this->stack->channel->texts('send');
        self::assertSame(sprintf(t('link.linked'), 'Telegram'), end($sent));
        self::assertCount(2, $this->stack->principals->all(), 'the owner and Anna only');
    }

    public function testLinkInAGroupIsRefused(): void {
        $this->stack->sayInGroup('/link ABCDEFGH');

        $sent = $this->stack->channel->texts('send');
        self::assertSame(t('link.private_only'), end($sent));
    }

    public function testUnlinkTheLastAccount(): void {
        $this->stack->say('/unlink telegram');

        $sent = $this->stack->channel->texts('send');
        self::assertSame(t('link.unlink_last'), end($sent));
    }
}
