<?php

declare(strict_types=1);

namespace OpenCCK\App\Service;

use Closure;
use Mercurius\Messenger\Telegram\TelegramMessenger;
use Mercurius\Messenger\Websocket\WebsocketMessenger;
use OpenCCK\App\Peer\A2aServer;
use OpenCCK\Domain\Messenger\Place;

/**
 * The way from a message of another messenger to a run, or to a tab of the browser, in the client app: from Telegram into the Mini App over the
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

    /**
     * The address of a tab of the browser: `p` — of the private context of who opens it, `c<number>` — of a project;
     * null — the app has no address.
     *
     * spec: brief/internet.md#ссылка-на-вкладку
     */
    public function tab(string $chatId, ?int $project, string $id): ?string {
        $context = $project === null ? 'p' : 'c' . $project;
        if ($this->bot !== null && HomeMessenger::messengerOfChat($chatId) === TelegramMessenger::NAME) {
            return $this->miniApp('tab') . $context . '_' . $id;
        }
        return $this->web === null ? null : $this->webApp('tab') . $id . '&ctx=' . $context;
    }

    /** @return list<string> how the addresses of tabs begin */
    public function tabBeginnings(): array {
        return [...($this->bot === null ? [] : [$this->miniApp('tab')]), ...($this->web === null ? [] : [$this->webApp('tab')])];
    }

    /** @return list<string> how the addresses begin: a messenger draws no preview card for them */
    public function beginnings(): array {
        return [...($this->bot === null ? [] : [$this->miniApp()]), ...($this->web === null ? [] : [$this->webApp()])];
    }

    /** The address the steps of a chat are kept under: a chat of the app as it is, another as the app names its place. */
    public static function chatOfSteps(string $chatId, ?string $threadId): string {
        // spec: brief/network.md#управление-по-a2a — a conversation with a peer is a place of no messenger
        if (str_starts_with($chatId, A2aServer::CHAT_PREFIX)) {
            return A2aServer::MESSENGER . ':' . $chatId;
        }
        return str_starts_with($chatId, WebsocketMessenger::PREFIX)
            ? $chatId
            : (string) new Place(HomeMessenger::messengerOfChat($chatId), $chatId, PlaceKind::placeThread($chatId, $threadId ?? ''));
    }

    private function miniApp(string $what = 'run'): string {
        return 'https://t.me/' . ($this->bot ?? '') . '?startapp=' . $what . '_';
    }

    private function webApp(string $what = 'run'): string {
        return rtrim($this->web ?? '', '/') . '/?' . $what . '=';
    }
}
