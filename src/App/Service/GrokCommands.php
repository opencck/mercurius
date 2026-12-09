<?php

declare(strict_types=1);

namespace OpenCCK\App\Service;

use Closure;
use Mercurius\Messenger\Messenger;
use Mercurius\Messenger\OutgoingMessage;
use OpenCCK\Infrastructure\Llm\Grok\GrokSubscription;
use Psr\Log\LoggerInterface;
use Throwable;

use function Amp\async;
use function Mercurius\I18n\t;

/**
 * /grok — the owner's SuperGrok subscription as a model provider: /grok login gives a page and a code to confirm there
 * (the agent waits while the code lives and says how it went), /grok — whether it is signed in, /grok logout — the
 * tokens leave the vault. The models then go by grok:<model>.
 *
 * spec: brief/models.md#подписка-supergrok
 */
final class GrokCommands {
    private bool $waiting = false;

    /** @param (Closure(): void)|null $signedIn called once the sign-in succeeds: the subscription's models load at once */
    public function __construct(
        private readonly GrokSubscription $account,
        private readonly Messenger $messenger,
        private readonly LoggerInterface $logger,
        private readonly ?Closure $signedIn = null,
    ) {}

    public function handle(string $chatId, string $argument): string {
        return match (strtolower(trim($argument))) {
            'login' => $this->login($chatId),
            'logout' => $this->account->signOut() ? t('grok.signed_out') : t('grok.not_signed_in'),
            default => $this->account->signedIn() ? t('grok.signed_in') : t('grok.not_signed_in'),
        };
    }

    private function login(string $chatId): string {
        if ($this->waiting) {
            return t('grok.waiting');
        }
        try {
            $device = $this->account->start();
        } catch (Throwable $e) {
            $this->logger->warning('SuperGrok sign-in not started', ['error' => $e::class, 'message' => mb_substr($e->getMessage(), 0, 200)]);
            return t('grok.failed');
        }
        $this->waiting = true;
        async(function () use ($chatId, $device): void {
            try {
                $this->account->finish($device);
                if ($this->signedIn !== null) {
                    ($this->signedIn)();
                }
                $this->messenger->send(new OutgoingMessage($chatId, t('grok.done')));
            } catch (Throwable $e) {
                $this->logger->warning('SuperGrok sign-in not finished', ['error' => $e::class, 'message' => mb_substr($e->getMessage(), 0, 200)]);
                $this->messenger->send(new OutgoingMessage($chatId, t('grok.failed')));
            } finally {
                $this->waiting = false;
            }
        })->ignore();
        return sprintf(t('grok.login'), $device['url'], $device['code'], intdiv($device['expires'], 60));
    }
}
