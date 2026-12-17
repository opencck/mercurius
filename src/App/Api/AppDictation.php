<?php

declare(strict_types=1);

namespace OpenCCK\App\Api;

use Closure;
use Mercurius\Messenger\Websocket\WebsocketMessenger;
use OpenCCK\App\Agent\Tool\Guard\SecretMasker;
use OpenCCK\Domain\Entity\Member;
use Psr\Log\LoggerInterface;

/**
 * A dictation of the client app: a sound the member recorded holding the space bar, recognised into text for the input
 * — the member reads and sends it, the agent never hears the sound. The upload is marked as a dictation when announced:
 * it is never a file of a message, and a message's upload is never a dictation. The text is masked as the agent sees
 * speech; the sound is gone once its text is given. The member's way for voice decides, as for a voice message: off —
 * no dictation.
 *
 * spec: brief/client-app.md#диктовка-удержанием-пробела
 * ref: references/hermes-agent/apps/desktop/src/app/chat/composer/hooks/use-composer-voice.ts@e96221fa:L115-L120 (useVoiceRecorder onTranscript: insertText) — распознанный текст идёт в черновик, отправляет человек; отступление: звук распознаёт сервер теми же моделями, что голосовые
 */
final class AppDictation {
    /** the largest sound of a dictation: five minutes of opus is about 1.2 MB */
    public const BYTES_MAX = 2_000_000;
    /** the longest text given back, in characters */
    public const TEXT_MAX = 4000;
    /**
     * Dictations a device asks a minute: each spends the models of speech of the owner. The app cuts a dictation into
     * pieces of at least three seconds at the pauses of speech, so a minute of speech is at most twenty.
     */
    public const PER_MINUTE = 20;

    /**
     * @param Closure(Member, string, string, ?string): ?string $recognize the text of a sound (its bytes, name and the
     *     model the device chose, null — the server's order); null — no model of speech answered
     * @param Closure(Member): bool $allowed whether the member's way for voice lets speech be recognised
     */
    public function __construct(
        private readonly AppFiles $files,
        private readonly WebsocketMessenger $messenger,
        private readonly Closure $recognize,
        private readonly Closure $allowed,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * The text of the member's dictation upload; the sound is taken away whatever comes of it.
     *
     * @return string|null the text (masked, bounded); null — no model of speech answered
     * @throws AppChatError not_found (no such dictation of the member), forbidden (the member turned speech off)
     */
    public function text(Member $m, string $upload, ?string $model = null): ?string {
        $file = $this->files->dictation($upload, $m->id) ?? throw new AppChatError(AppChatError::NOT_FOUND);
        if (!($this->allowed)($m)) {
            $this->files->dropped($upload);
            $this->messenger->takeUpload('p' . $m->id, $file);
            $this->logger->notice('App dictation refused', ['member' => $m->id, 'reason' => 'speech off']);
            throw new AppChatError(AppChatError::FORBIDDEN);
        }
        $taken = $this->messenger->takeUpload('p' . $m->id, $file);
        $this->files->dropped($upload);
        if ($taken === null || strlen($taken['bytes']) > self::BYTES_MAX) {
            throw new AppChatError(AppChatError::NOT_FOUND);
        }
        $text = ($this->recognize)($m, $taken['bytes'], $taken['name'], $model);
        // the length only: what the member said stays out of the journal
        $this->logger->info('App dictation', ['member' => $m->id, 'bytes' => strlen($taken['bytes']), 'chars' => $text === null ? null : mb_strlen($text)]);
        return $text === null ? null : SecretMasker::mask(mb_substr(trim($text), 0, self::TEXT_MAX));
    }
}
