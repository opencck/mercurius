<?php

declare(strict_types=1);

namespace OpenCCK\App\Service;

use Closure;
use Mercurius\Messenger\Messenger;
use Mercurius\Messenger\OutgoingMessage;
use OpenCCK\Infrastructure\Llm\Copilot\CopilotSubscription;
use Psr\Log\LoggerInterface;
use Throwable;

use function Amp\async;
use function Mercurius\I18n\t;

/**
 * /copilot — the owner's GitHub Copilot as a model provider: /copilot login gives the page of GitHub and a code to type there
 * (the agent waits while the code lives and says how it went), /copilot — whether it is signed in, /copilot logout — the
 * tokens leave the vault. The models then go by copilot:<model>.
 *
 * spec: brief/models.md#github-copilot
 */
final class CopilotCommands {
    private bool $waiting = false;

    /** @param (Closure(): void)|null $signedIn called once the sign-in succeeds: the subscription's models load at once */
    public function __construct(
        private readonly CopilotSubscription $account,
        private readonly Messenger $messenger,
        private readonly LoggerInterface $logger,
        private readonly ?Closure $signedIn = null,
    ) {}

    public function handle(string $chatId, string $argument): string {
        return match (strtolower(trim($argument))) {
            'login' => $this->login($chatId),
            'logout' => $this->account->signOut() ? t('copilot.signed_out') : t('copilot.not_signed_in'),
            default => $this->account->signedIn() ? t('copilot.signed_in') : t('copilot.not_signed_in'),
        };
    }

    private function login(string $chatId): string {
        if ($this->waiting) {
            return t('copilot.waiting');
        }
        try {
            $device = $this->account->start();
        } catch (Throwable $e) {
            $this->logger->warning('GitHub Copilot sign-in not started', ['error' => $e::class, 'message' => mb_substr($e->getMessage(), 0, 200)]);
            return t('copilot.failed');
        }
        $this->waiting = true;
        async(function () use ($chatId, $device): void {
            try {
                $this->account->finish($device);
                if ($this->signedIn !== null) {
                    ($this->signedIn)();
                }
                $this->messenger->send(new OutgoingMessage($chatId, t('copilot.done')));
            } catch (Throwable $e) {
                $this->logger->warning('GitHub Copilot sign-in not finished', ['error' => $e::class, 'message' => mb_substr($e->getMessage(), 0, 200)]);
                $this->messenger->send(new OutgoingMessage($chatId, t('copilot.failed')));
            } finally {
                $this->waiting = false;
            }
        })->ignore();
        return sprintf(t('copilot.login'), $device['url'], $device['code'], max(1, intdiv($device['until'] - time(), 60)));
    }
}
