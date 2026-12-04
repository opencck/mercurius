<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Module;

use Amp\CancelledException;
use Amp\DeferredCancellation;
use Amp\Future;
use Mercurius\Messenger\ChatDispatcher;
use Mercurius\Messenger\Deduplicator;
use Mercurius\Messenger\IncomingCallback;
use Mercurius\Messenger\IncomingMessage;
use Mercurius\Messenger\Slack\SlackGateway;
use OpenCCK\Infrastructure\API\AppModuleInterface;
use Psr\Log\LoggerInterface;
use Throwable;

use function Amp\async;
use function Amp\delay;

/**
 * Connects the bot to Slack over Socket Mode: who the bot is (auth.test), then the socket, until the process stops.
 * Slack out of reach or a wrong bot token at start does not stop the process: it is tried again, 5 s doubling to a
 * minute, as Telegram is. Messages and presses go to the same dispatcher as Telegram's, after the same deduplication.
 *
 * spec: brief/channels.md#slack-подключение
 */
final class SlackModule implements AppModuleInterface {
    private const MAX_DELAY = 60.0;

    private ?DeferredCancellation $running = null;
    /** @var Future<void>|null */
    private ?Future $reading = null;

    public function __construct(
        private readonly SlackGateway $slack,
        private readonly ChatDispatcher $dispatcher,
        private readonly Deduplicator $deduplicator,
        private readonly LoggerInterface $logger,
        /** @var (\Closure(string): void)|null told the id of the bot's user once it is known */
        private readonly ?\Closure $onConnected = null,
        /** false — Slack comes over HTTP (/slack/events): the module only learns who the bot is */
        private readonly bool $socket = true,
        private readonly float $retryBase = 5.0,
    ) {}

    public function start(): void {
        $this->running = new DeferredCancellation();
        $cancellation = $this->running->getCancellation();
        $this->reading = async(function () use ($cancellation): void {
            for ($attempt = 1; !$this->slack->identify(); $attempt++) {
                try {
                    delay(min($this->retryBase * (float) (2 ** min($attempt - 1, 16)), self::MAX_DELAY), cancellation: $cancellation);
                } catch (CancelledException) {
                    return;
                }
            }
            $this->logger->info('Slack bot connected');
            if ($this->onConnected !== null) {
                ($this->onConnected)($this->slack->parser->botUserId());
            }
            if (!$this->socket) {
                return;
            }
            try {
                $this->slack->run(
                    function (IncomingMessage $message): void {
                        if (!$this->deduplicator->isDuplicate($message->dedupeKey())) {
                            $this->dispatcher->dispatch($message);
                        }
                    },
                    function (IncomingCallback $press): void {
                        if (!$this->deduplicator->isDuplicate($press->dedupeKey())) {
                            $this->dispatcher->dispatchCallback($press);
                        }
                    },
                    $cancellation,
                );
            } catch (Throwable $e) {
                $this->logger->error('Slack Socket Mode stopped', ['error' => $e::class]);
            }
        });
    }

    public function stop(): void {
        $this->running?->cancel();
        $this->reading?->ignore();
    }
}
