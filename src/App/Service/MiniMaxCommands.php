<?php

declare(strict_types=1);

namespace OpenCCK\App\Service;

use Closure;
use Mercurius\Messenger\Messenger;
use Mercurius\Messenger\OutgoingMessage;
use OpenCCK\Infrastructure\Llm\MiniMax\MiniMaxSubscription;
use Psr\Log\LoggerInterface;
use Throwable;

use function Amp\async;
use function Mercurius\I18n\t;

/**
 * /minimax — the owner's MiniMax Coding Plan as a model provider: /minimax login gives a page and a code to confirm there
 * (the agent waits while the code lives and says how it went), /minimax — whether it is signed in, /minimax logout — the
 * tokens leave the vault. The models then go by minimax-coding-plan:<model>.
 *
 * spec: brief/models.md#minimax-coding-plan
 */
final class MiniMaxCommands {
    private bool $waiting = false;

    /** @param (Closure(): void)|null $signedIn called once the sign-in succeeds: the subscription's models load at once */
    public function __construct(
        private readonly MiniMaxSubscription $account,
        private readonly Messenger $messenger,
        private readonly LoggerInterface $logger,
        private readonly ?Closure $signedIn = null,
    ) {}

    public function handle(string $chatId, string $argument): string {
        return match (strtolower(trim($argument))) {
            'login' => $this->login($chatId),
            'logout' => $this->account->signOut() ? t('minimax.signed_out') : t('minimax.not_signed_in'),
            default => $this->account->signedIn() ? t('minimax.signed_in') : t('minimax.not_signed_in'),
        };
    }

    private function login(string $chatId): string {
        if ($this->waiting) {
            return t('minimax.waiting');
        }
        try {
            $device = $this->account->start();
        } catch (Throwable $e) {
            $this->logger->warning('MiniMax sign-in not started', ['error' => $e::class, 'message' => mb_substr($e->getMessage(), 0, 200)]);
            return t('minimax.failed');
        }
        $this->waiting = true;
        async(function () use ($chatId, $device): void {
            try {
                $this->account->finish($device);
                if ($this->signedIn !== null) {
                    ($this->signedIn)();
                }
                $this->messenger->send(new OutgoingMessage($chatId, t('minimax.done')));
            } catch (Throwable $e) {
                $this->logger->warning('MiniMax sign-in not finished', ['error' => $e::class, 'message' => mb_substr($e->getMessage(), 0, 200)]);
                $this->messenger->send(new OutgoingMessage($chatId, t('minimax.failed')));
            } finally {
                $this->waiting = false;
            }
        })->ignore();
        return sprintf(t('minimax.login'), $device['url'], $device['code'], max(1, intdiv($device['until'] - time(), 60)));
    }
}
