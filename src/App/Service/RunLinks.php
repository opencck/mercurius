<?php

declare(strict_types=1);

namespace OpenCCK\App\Service;

use Closure;
use Mercurius\Messenger\Telegram\TelegramMessenger;
use Mercurius\Messenger\Websocket\WebsocketMessenger;
use OpenCCK\Domain\Messenger\Place;

/**
 * The way from a message of another messenger to a run in the client app: from Telegram into the Mini App over the
 * chat, from the others into the web app. An address carries the numbers of the run and of the step and nothing else:
 * who may see them is asked when it is opened.
 *
 * spec: brief/channels.md#сводка-хода
 */
final class RunLinks {
    /**
     * @param string|null $bot the name of the bot whose main Mini App is on; null — Telegram goes to the web app too
     * @param string|null $web the address of the web app; null — there is none
     */
    public function __construct(private readonly ?string $bot, private readonly ?string $web) {}

    /** @return (Closure(int, ?int): string)|null the address of a run, or of a step of it, for a chat; null — there is none */
    public function of(string $chatId): ?Closure {
        $messenger = HomeMessenger::messengerOfChat($chatId);
        // a chat of the app shows its steps itself
        if ($messenger === WebsocketMessenger::NAME) {
            return null;
        }
        if ($messenger === TelegramMessenger::NAME && $this->bot !== null) {
            $start = $this->miniApp();
            return static fn(int $run, ?int $step): string => $start . $run . ($step === null ? '' : '_' . $step);
        }
        if ($this->web === null) {
            return null;
        }
        $web = $this->webApp();
        return static fn(int $run, ?int $step): string => $web . $run . ($step === null ? '' : '&step=' . $step);
    }

    /** @return list<string> how the addresses begin: a messenger draws no preview card for them */
    public function beginnings(): array {
        return [...($this->bot === null ? [] : [$this->miniApp()]), ...($this->web === null ? [] : [$this->webApp()])];
    }

    /** The address the steps of a chat are kept under: a chat of the app as it is, another as the app names its place. */
    public static function chatOfSteps(string $chatId, ?string $threadId): string {
        return str_starts_with($chatId, WebsocketMessenger::PREFIX)
            ? $chatId
            : (string) new Place(HomeMessenger::messengerOfChat($chatId), $chatId, PlaceKind::placeThread($chatId, $threadId ?? ''));
    }

    private function miniApp(): string {
        return 'https://t.me/' . ($this->bot ?? '') . '?startapp=run_';
    }

    private function webApp(): string {
        return rtrim($this->web ?? '', '/') . '/?run=';
    }
}
