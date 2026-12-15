<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Service;

use DomainException;
use OpenCCK\App\Service\CommandSecrets;
use OpenCCK\App\Service\GeminiCommands;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\Role;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function Mercurius\I18n\t;

/**
 * spec: brief/models.md#команда-gemini — one command takes the key of Google AI Studio: checked, kept as the setting
 *       of the provider and as the secret of the agent, the MCP of media connected
 */
final class GeminiCommandsTest extends TestCase {
    private const KEY = 'AQ.test-key-0123456789abcdefghij';

    private Member $agentOwner;
    /** @var list<string> what was done, in order */
    private array $done = [];
    /** @var array{connected: bool, stored: bool, mcp: ?string} */
    private array $state = ['connected' => false, 'stored' => false, 'mcp' => null];

    protected function setUp(): void {
        $this->agentOwner = new Member(1, MemberType::Human, Role::admin(), 'Owner');
    }

    /** @param (\Closure(string): int)|null $check */
    private function commands(?\Closure $check = null, bool $withMcp = true): GeminiCommands {
        return new GeminiCommands(
            $check ?? static fn(string $key): int => 17,
            function (Member $by, string $key): void {
                $this->done[] = 'setting ' . $by->id . ' ' . $key;
            },
            function (Member $by, string $key): void {
                $this->done[] = 'secret ' . $by->id . ' ' . $key;
            },
            $withMcp ? function (Member $by): string {
                $this->done[] = 'mcp ' . $by->id;
                return 'connected with 10 tools';
            } : null,
            fn(): array => $this->state,
        );
    }

    public function testAKeyGoogleAcceptsBecomesTheSettingAndTheAgentSecretAndConnectsTheMcp(): void {
        $answer = $this->commands()->handle($this->agentOwner, ' ' . self::KEY . ' ');

        self::assertSame(['setting 1 ' . self::KEY, 'secret 1 ' . self::KEY, 'mcp 1'], $this->done);
        self::assertStringContainsString('17', $answer, 'how many models the key opens');
        self::assertStringContainsString('/restart', $answer, 'the provider is built at start');
        self::assertStringContainsString('connected with 10 tools', $answer);
        self::assertStringNotContainsString(self::KEY, $answer);
    }

    public function testAKeyGoogleRefusesKeepsNothingAndTheAnswerDoesNotRepeatIt(): void {
        $commands = $this->commands(static function (string $key): int {
            throw new RuntimeException('API key not valid: ' . $key);
        });

        $answer = $commands->handle($this->agentOwner, self::KEY);

        self::assertSame([], $this->done);
        self::assertStringContainsString('API key not valid', $answer);
        self::assertStringNotContainsString(self::KEY, $answer);
    }

    public function testASettingThatIsNotKeptStopsBeforeTheSecretAndTheMcp(): void {
        $commands = new GeminiCommands(
            static fn(string $key): int => 3,
            static fn(Member $by, string $key) => throw new DomainException('the vault is off'),
            function (Member $by, string $key): void {
                $this->done[] = 'secret';
            },
            null,
            fn(): array => $this->state,
        );

        self::assertSame('the vault is off', $commands->handle($this->agentOwner, self::KEY));
        self::assertSame([], $this->done);
    }

    public function testWhatIsNotAKeyIsNotSentToGoogle(): void {
        $commands = $this->commands(static function (string $key): int {
            throw new RuntimeException('must not be asked');
        });

        self::assertSame(t('gemini.key_shape'), $commands->handle($this->agentOwner, 'connect please'));
        self::assertSame(t('gemini.key_shape'), $commands->handle($this->agentOwner, 'short'));
    }

    public function testWithoutAnArgumentTheStateIsTold(): void {
        self::assertStringContainsString(t('gemini.no_key'), $this->commands()->handle($this->agentOwner, ''));

        $this->state = ['connected' => false, 'stored' => true, 'mcp' => null];
        self::assertStringContainsString('/restart', $this->commands()->handle($this->agentOwner, ''), 'a key kept in the chat waits for a restart');

        $this->state = ['connected' => true, 'stored' => true, 'mcp' => 'connected'];
        $told = $this->commands()->handle($this->agentOwner, '  ');
        self::assertStringContainsString(t('gemini.connected'), $told);
        self::assertStringContainsString(sprintf(t('gemini.mcp'), 'connected'), $told);
        self::assertSame([], $this->done, 'asking changes nothing');
    }

    /** spec: brief/models.md#тариф-ключа-gemini */
    public function testTheBillingOfTheKeyIsShownAndSetByTheOwner(): void {
        $setting = 'auto';
        $billing = new \OpenCCK\App\Agent\Model\GeminiBilling(static function () use (&$setting): string {
            return $setting;
        }, new \OpenCCK\Test\Support\InMemorySettingRepository());
        $commands = $this->commands();
        $commands->useBilling($billing, function (Member $by, string $value) use (&$setting): void {
            $this->done[] = 'billing ' . $by->id . ' ' . $value;
            $setting = $value;
        });

        self::assertStringContainsString(t('gemini.billing.unknown'), $commands->handle($this->agentOwner, ''));
        $billing->refused('gemini-x', 'Quota exceeded for metric: generate_content_free_tier_requests, limit: 5');
        $shown = $commands->handle($this->agentOwner, '');
        self::assertStringContainsString(t('gemini.billing.free'), $shown);
        self::assertStringContainsString(t('gemini.billing.seen'), $shown);

        $answer = $commands->handle($this->agentOwner, 'billing  PAID');
        self::assertSame(['billing 1 paid'], $this->done, 'no key is checked, kept or sent anywhere');
        self::assertStringContainsString(t('gemini.billing.paid'), $answer);
        self::assertStringContainsString(t('gemini.billing.by_owner'), $answer);

        self::assertSame(t('gemini.billing.usage'), $commands->handle($this->agentOwner, 'billing cheap'));
        self::assertStringContainsString(t('gemini.billing.paid'), $commands->handle($this->agentOwner, 'billing'), 'the word alone shows the billing');
        self::assertFalse(GeminiCommands::carriesSecret('billing free'), 'a word of the command is no key: the message stays');
        self::assertTrue(GeminiCommands::carriesSecret('billing ' . self::KEY));
    }

    public function testAnythingAfterTheCommandLeavesTheChatAndItsCopy(): void {
        self::assertTrue(GeminiCommands::carriesSecret(self::KEY));
        self::assertTrue(GeminiCommands::carriesSecret('connect please'), 'a mistyped key is a key too');
        self::assertFalse(GeminiCommands::carriesSecret('  '));
        self::assertSame('/gemini •••', CommandSecrets::mask('/gemini ' . self::KEY));
        self::assertFalse(CommandSecrets::carries('/gemini'));
    }
}
