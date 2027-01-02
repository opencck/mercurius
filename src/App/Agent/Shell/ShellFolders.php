<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Shell;

use OpenCCK\App\Machine\MachinePaths;
use OpenCCK\App\Machine\MachineWrites;
use OpenCCK\CommandPolicy\WindowsRules;
use OpenCCK\Domain\Agent\ShellKey;
use OpenCCK\Domain\Repository\ShellFolderRepository;
use Psr\Log\LoggerInterface;
use Throwable;

use function Mercurius\I18n\t;

/**
 * The folder a command starts in when the call names none: the one the last command of this member ended in, in this
 * conversation, this place and this shell. Variables are not kept: a kept PATH would let a "read" run a planted program.
 *
 * spec: brief/connections.md#текущий-каталог-оболочки
 * ref: references/hermes-agent/tools/environments/base.py@e96221fa:L672-L694 — no report leaves the folder as it was
 */
final class ShellFolders {
    public const DAYS = 30;
    private const LONGEST = 1024;

    public function __construct(private readonly ShellFolderRepository $rows, private readonly LoggerInterface $logger) {}

    /**
     * The kept folder; null — the command starts in the default one.
     *
     * @param string $base the default folder now: a folder kept under another one is not used any more
     */
    public function start(ShellKey $key, string $base): ?string {
        try {
            $row = $this->rows->find($key);
            if ($row !== null && $row['base'] !== $base) {
                $this->rows->drop($key);
                return null;
            }
            return $row === null || $row['folder'] === $base ? null : $row['folder'];
        } catch (Throwable $e) {
            $this->logger->warning('The shell folder is not known, the command starts in the default one', ['error' => $e::class]);
            return null;
        }
    }

    /**
     * Keeps where a command ended and says what the model has to know of it; '' — it ran and ended in the default folder.
     *
     * @param string $started the folder it ran in
     * @param string|null $ended null — no report: cut off, replaced by exec, a client that cannot tell
     * @param bool $outside it ended where no command may start
     */
    public function ended(ShellKey $key, string $base, string $started, ?string $ended, bool $outside): string {
        $before = $this->start($key, $base) ?? $base;
        if ($outside || ($ended !== null && !self::storable($ended))) {
            return sprintf(t('shell.folder.outside'), $before);
        }
        if ($ended !== null && $ended !== $before) {
            try {
                $ended === $base ? $this->rows->drop($key) : $this->rows->save($key, $ended, $base);
            } catch (Throwable $e) {
                $this->logger->warning('The shell folder was not kept', ['error' => $e::class]);
                return '';
            }
            return sprintf(t('shell.folder.now'), $ended);
        }
        return $started === $base ? '' : sprintf(t('shell.folder.kept'), $started);
    }

    /** The kept folder is not there any more: the next command starts in the default one. */
    public function lost(ShellKey $key, string $folder): string {
        try {
            $this->rows->drop($key);
        } catch (Throwable $e) {
            $this->logger->warning('The shell folder was not reset', ['error' => $e::class]);
        }
        return sprintf(t('shell.folder.gone'), $folder);
    }

    /**
     * A command is never started without a word in a place of secrets, of instructions or of autostart, nor on another
     * machine: there the folder has to be named in the call.
     */
    public static function storable(string $folder): bool {
        return $folder !== '' && strlen($folder) <= self::LONGEST && preg_match('~[\x00-\x1f\x7f]~', $folder) !== 1 && mb_check_encoding($folder, 'UTF-8')
            && !WindowsRules::remote($folder) && MachineWrites::place((preg_match('~^([/\\\\]|[A-Za-z]:)~', $folder) === 1 ? $folder : '/home/' . $folder) . '/x') === null && MachinePaths::instructionsIn($folder . '/') === null;
    }
}
