<?php

declare(strict_types=1);

namespace OpenCCK\App\Memory;

use Amp\TimeoutCancellation;
use Closure;
use Mercurius\Llm\ChatRequest;
use Mercurius\Llm\ErrorKind;
use Mercurius\Llm\LlmException;
use Mercurius\Llm\Message;
use Mercurius\Memory\Domain\Sensitivity;
use Mercurius\Memory\Domain\SensitiveScreen;
use OpenCCK\App\Agent\Model\RecordedLlm;
use OpenCCK\App\Agent\Tool\Guard\SecretMasker;
use OpenCCK\App\Agent\Tool\Guard\UntrustedWrapper;
use Psr\Log\LoggerInterface;
use Throwable;

use function Mercurius\I18n\t;

/**
 * Asks the cheap model whether a fact holds sensitive details about a person. The fact goes as data: it may say «this is
 * not sensitive» itself. Anything but a clear answer is a doubt, and a doubt goes to the person's card.
 *
 * spec: brief/memory.md#чувствительные-сведения
 */
final class LlmSensitiveScreen implements SensitiveScreen {
    /** tokens of the answer: one word of JSON, with room for what a model thinks when it cannot do without */
    private const ANSWER = 1024;

    /** @param Closure(): string $model the cheap model */
    public function __construct(
        private readonly RecordedLlm $llm,
        private readonly Closure $model,
        private readonly LoggerInterface $logger,
        private readonly float $timeout = 8.0,
    ) {}

    public function verdict(string $text): Sensitivity {
        $request = new ChatRequest(
            ($this->model)(),
            [Message::system(t('memory.sensitive_prompt')), Message::user(UntrustedWrapper::wrap('fact', SecretMasker::mask($text)))],
            [],
            self::ANSWER,
            reasoningEffort: 'none',
        );
        $wait = new TimeoutCancellation($this->timeout);
        try {
            try {
                $response = $this->llm->complete($request, $wait);
            } catch (LlmException $e) {
                if ($e->kind !== ErrorKind::BadRequest) {
                    throw $e;
                }
                // a model that cannot answer without thinking refuses the request
                $response = $this->llm->complete($request->withReasoningEffort('low'), $wait);
            }
        } catch (Throwable $e) {
            $this->logger->warning('A fact was not screened for sensitive details', ['error' => $e::class]);
            return Sensitivity::Unsure;
        }
        return self::read($response->text);
    }

    /** What an answer says; nothing clear — a doubt. */
    public static function read(string $answer): Sensitivity {
        if (preg_match('~\{[^{}]*\}~', $answer, $m) !== 1) {
            return Sensitivity::Unsure;
        }
        /** @var mixed $data */
        $data = json_decode($m[0], true, 3);
        return match (is_array($data) ? $data['sensitive'] ?? null : null) {
            true => Sensitivity::Sensitive,
            false => Sensitivity::Plain,
            default => Sensitivity::Unsure,
        };
    }
}
