<?php

declare(strict_types=1);

namespace OpenCCK\App\Service;

use Closure;
use Mercurius\Messenger\Messenger;
use Mercurius\Messenger\OutgoingMessage;
use OpenCCK\Infrastructure\Llm\Kilo\KiloSubscription;
use Psr\Log\LoggerInterface;
use Throwable;

use function Amp\async;
use function Mercurius\I18n\t;

/**
 * /kilo — the owner's Kilo Code account without a key: /kilo login gives the page of Kilo and a code to confirm there (the
 * agent waits while the code lives and says how it went), /kilo — whether it is signed in, /kilo logout — the token
 * leaves the vault. The models then go by kilocode:<model>; a key in KILOCODE_API_KEY wins over the sign-in.
 *
 * spec: brief/models.md#вход-в-kilo-code
 */
final class KiloCommands {
    private bool $waiting = false;

    /**
     * @param Closure(): bool $byKey whether the setting KILOCODE_API_KEY is given: then the sign-in is not used
     * @param (Closure(): void)|null $signedIn called once the sign-in succeeds: the models load at once
     */
    public function __construct(
        private readonly KiloSubscription $account,
        private readonly Messenger $messenger,
        private readonly LoggerInterface $logger,
        private readonly Closure $byKey,
        private readonly ?Closure $signedIn = null,
    ) {}

    public function handle(string $chatId, string $argument): string {
        if (($this->byKey)()) {
            return t('kilo.by_key');
        }
        return match (strtolower(trim($argument))) {
            'login' => $this->login($chatId),
            'logout' => $this->account->signOut() ? t('kilo.signed_out') : t('kilo.not_signed_in'),
            default => $this->account->signedIn() ? t('kilo.signed_in') : t('kilo.not_signed_in'),
        };
    }

    private function login(string $chatId): string {
        if ($this->waiting) {
            return t('kilo.waiting');
        }
        try {
            $device = $this->account->start();
        } catch (Throwable $e) {
            $this->logger->warning('Kilo Code sign-in not started', ['error' => $e::class, 'message' => mb_substr($e->getMessage(), 0, 200)]);
            return t('kilo.failed');
        }
        $this->waiting = true;
        async(function () use ($chatId, $device): void {
            try {
                $this->account->finish($device);
                if ($this->signedIn !== null) {
                    ($this->signedIn)();
                }
                $this->messenger->send(new OutgoingMessage($chatId, t('kilo.done')));
            } catch (Throwable $e) {
                $this->logger->warning('Kilo Code sign-in not finished', ['error' => $e::class, 'message' => mb_substr($e->getMessage(), 0, 200)]);
                $this->messenger->send(new OutgoingMessage($chatId, t('kilo.failed')));
            } finally {
                $this->waiting = false;
            }
        })->ignore();
        return sprintf(t('kilo.login'), $device['url'], $device['code'], max(1, intdiv($device['until'] - time(), 60)));
    }
}
