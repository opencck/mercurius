<?php

declare(strict_types=1);

namespace OpenCCK\App\Service;

use Mercurius\Messenger\IncomingMessage;
use Mercurius\Messenger\Messenger;
use Mercurius\Messenger\OutgoingMessage;
use Mercurius\Messenger\ParseMode;
use OpenCCK\App\Agent\Step\RunDigest;
use OpenCCK\App\Api\AppSteps;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Repository\RunStepRepository;

use function Mercurius\I18n\t;

/**
 * `/diff` — what the last run of this chat that changed files did to them; `/diff <number or name>` — the difference of
 * one file, in a chat only the member reads. In a chat others read there is the line of the run and the way to the app:
 * the content of a file goes into a shared chat for nobody.
 *
 * spec: brief/channels.md#команда-diff
 */
final class DiffCommands {
    private const LISTED = 20;
    private const SIGNS = ['add' => '+', 'remove' => '-', 'context' => ' '];

    public function __construct(
        private readonly RunStepRepository $kept,
        private readonly AppSteps $steps,
        private readonly Messenger $messenger,
        private readonly RunLinks $links,
    ) {}

    public function handle(Member $member, IncomingMessage $message, string $argument): void {
        $run = $this->kept->lastChanged(RunLinks::chatOfSteps($message->chatId, $message->threadId));
        $shared = !$message->isPrivateChat || PlaceKind::shared($message->chatId);
        // in a shared chat the line says no more than the one under the answer did
        if ($run === null || (!$shared && $this->steps->ofRun($member, $run) === null)) {
            $this->say($message, t('diff.none'));
            return;
        }
        $digest = RunDigest::recalled($this->kept, $run);
        $of = $this->links->of($message->chatId);
        $link = $of === null ? null : static fn(?int $step): string => $of($run, $step);
        if ($shared) {
            $this->say($message, $digest->line(true, $link));
            return;
        }
        $files = $digest->files();
        $argument = trim($argument);
        if ($argument === '') {
            $lines = [];
            foreach (array_slice($files, 0, self::LISTED) as $i => $f) {
                $step = $f['steps'] === [] ? null : $f['steps'][count($f['steps']) - 1];
                $name = $link !== null && $step !== null ? sprintf('[%s](%s)', $f['name'], $link($step)) : '`' . $f['name'] . '`';
                $lines[] = sprintf('%d. %s', $i + 1, $name) . ($f['added'] === null ? '' : sprintf(' +%d −%d', $f['added'], $f['removed'] ?? 0));
            }
            if (count($files) > self::LISTED) {
                $lines[] = t('run.digest.more', ['count' => count($files) - self::LISTED]);
            }
            $this->say($message, t('diff.files') . "\n" . implode("\n", $lines) . "\n\n" . t('diff.hint'));
            return;
        }
        $file = null;
        foreach ($files as $i => $f) {
            if ((string) ($i + 1) === $argument || $f['path'] === $argument || mb_strtolower($f['name']) === mb_strtolower($argument)) {
                $file = $f;
                break;
            }
        }
        if ($file === null) {
            $this->say($message, t('diff.no_file'));
            return;
        }
        $this->difference($member, $message, $run, $file['path'], $file['name'], $file['steps']);
    }

    /** @param list<int> $steps */
    private function difference(Member $member, IncomingMessage $message, int $run, string $path, string $name, array $steps): void {
        $text = '';
        foreach ($steps as $step) {
            foreach (RunDigest::filesOf($this->steps->detailOfRun($member, $run, $step)) as $file) {
                if ($file['path'] === $path) {
                    $text .= self::lines($file['lines']);
                }
            }
        }
        if ($text === '') {
            $this->say($message, t('diff.hidden'));
            return;
        }
        $block = "```diff\n" . rtrim($text, "\n") . "\n```";
        // a fence inside the file would close the block: such a difference, and a long one, goes as a file
        if (!str_contains($text, '```') && intdiv(strlen((string) mb_convert_encoding($block, 'UTF-16LE', 'UTF-8')), 2) + strlen($name) + 8 <= MessengerLimits::of($this->messenger, $message->chatId)->maxMessageLength) {
            $this->say($message, '`' . $name . "`\n" . $block);
            return;
        }
        $this->messenger->sendFile($message->chatId, $name . '.diff', $text, null, $message->threadId);
    }

    /** @param list<array{k: string, t: string, o: ?int, n: ?int}> $lines */
    private static function lines(array $lines): string {
        $out = '';
        $begun = false;
        $old = $new = 1;
        foreach ($lines as $line) {
            if ($line['k'] === 'gap') {
                $begun = false;
                continue;
            }
            // a piece of the file begins: the place of it, as a difference is usually told
            if (!$begun) {
                $begun = true;
                $old = $line['o'] ?? $old;
                $new = $line['n'] ?? $new;
                $out .= sprintf("@@ -%d +%d @@\n", $old, $new);
            }
            if (isset(self::SIGNS[$line['k']])) {
                $out .= self::SIGNS[$line['k']] . $line['t'] . "\n";
            }
        }
        return $out;
    }

    private function say(IncomingMessage $message, string $text): void {
        $this->messenger->send(new OutgoingMessage($message->chatId, $text, $message->messageId, ParseMode::Markdown, $message->threadId));
    }
}
