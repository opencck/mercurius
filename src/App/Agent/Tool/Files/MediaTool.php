<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool\Files;

use Mercurius\Llm\ToolDefinition;
use OpenCCK\App\Agent\Media\AttachmentIntake;
use OpenCCK\App\Agent\Media\MediaPrefs;
use OpenCCK\App\Agent\Sandbox\Sandbox;
use OpenCCK\App\Agent\Tool\Args;
use OpenCCK\App\Agent\Tool\Guard\SecretMasker;
use OpenCCK\App\Agent\Tool\ReadsOutside;
use OpenCCK\App\Agent\Tool\Sandbox\SandboxTool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Agent\Tool\ToolResult;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Agent\SandboxLimits;
use OpenCCK\Infrastructure\Media\DocsService;
use OpenCCK\Infrastructure\Media\MediaAnswer;
use OpenCCK\Infrastructure\Media\MediaCall;
use OpenCCK\Infrastructure\Media\MediaModels;
use OpenCCK\Infrastructure\Media\VideoService;
use OpenCCK\Infrastructure\Media\VoiceprintService;

use function Mercurius\I18n\t;

/**
 * Details of a file in the member's sandbox, on request: a question to a picture, the text of speech, a question to
 * a video — by a video model, or by its frames (vision) and its sound (speech) when no video model is set —, the text of
 * a document from an offset, the models and the principles. The model is chosen by the principles of the owner and the
 * member; only the owner's models are called. What comes back is data from outside.
 *
 * spec: brief/internet.md#инструмент-media — the media tool
 * ref: references/hermes-agent/tools/vision_tools.py@e96221fa:L1-L7 — hermes has vision_analyze and video_analyze; here
 *      one tool for every kind, over the owner's list of models
 * spec: brief/internet.md#сервис-voiceprint-без-настройки — speech with its speakers: on request, while the voiceprint
 *      service answers
 */
final class MediaTool extends SandboxTool implements ReadsOutside {
    public const NAME = 'media';

    public function __construct(
        Sandbox $sandbox,
        private readonly MediaModels $models,
        private readonly MediaPrefs $prefs,
        private readonly ?VideoService $video = null,
        private readonly ?DocsService $docs = null,
        private readonly ?VoiceprintService $voices = null,
        /** @var ?\Closure(int): array{list<array{id: string, vector: list<float>}>, array<string, string>} the known voices a member may hear named: their prints and id => name */
        private readonly ?\Closure $known = null,
    ) {
        parent::__construct($sandbox);
    }

    public function definition(): ToolDefinition {
        return new ToolDefinition(self::NAME, t('tool.media.about'), [
            'type' => 'object',
            'properties' => [
                'action' => ['type' => 'string', 'enum' => ['look', 'transcribe', 'video', 'extract', 'models']],
                'path' => ['type' => 'string', 'maxLength' => 1024, 'description' => t('tool.media.path')],
                'question' => ['type' => 'string', 'maxLength' => 2000, 'description' => t('tool.media.question')],
                'model' => ['type' => 'string', 'maxLength' => 200, 'description' => t('tool.media.model')],
                'offset' => ['type' => 'integer', 'minimum' => 0, 'description' => t('tool.media.offset')],
                'speakers' => ['type' => 'boolean', 'description' => t('tool.media.speakers')],
            ],
            'required' => ['action'],
            'additionalProperties' => false,
        ]);
    }

    public function danger(array $args): DangerClass {
        return DangerClass::Read;
    }

    public function untrusted(): bool {
        return true;
    }

    public function readsOutside(array $args): bool {
        return Args::string($args, 'action') !== 'models';
    }

    public function timeout(): int {
        return 300;
    }

    protected function run(array $args, ToolContext $context, SandboxLimits $limits): ToolResult {
        $action = Args::string($args, 'action') ?? '';
        if ($action === 'models') {
            return ToolResult::ok($this->prefs->describe($context->member->id));
        }
        $path = Args::string($args, 'path') ?? '';
        if ($path === '') {
            return ToolResult::error(t('tool.media.no_path'));
        }
        if ($action === 'extract') {
            return $this->extract($context, $limits, $path, max(0, Args::int($args, 'offset') ?? 0));
        }
        $model = ['look' => 'vision', 'transcribe' => 'speech', 'video' => 'video'][$action] ?? null;
        if ($model === null) {
            return ToolResult::error(t('tool.media.bad_action'));
        }
        $asked = Args::string($args, 'model');
        $settings = $this->prefs->settings;
        $kindOf = ['vision' => 'image', 'speech' => 'voice', 'video' => 'video'][$model];
        if ($asked !== null && $asked !== '' && !in_array($asked, [...$settings->models($model), ...($model === 'video' ? $settings->models('vision') : [])], true)) {
            return ToolResult::error(sprintf(t('media.prefs.bad_model'), implode(', ', $settings->models($model)) ?: t('media.prefs.none')));
        }
        $refs = MediaPrefs::candidates($settings, $model, $this->prefs->of($context->member->id, $kindOf)->model, $asked, $context->conversationId);
        $question = trim(Args::string($args, 'question') ?? '') ?: t($model === 'video' ? 'media.prompt.video' : 'media.prompt.describe');
        $call = new MediaCall($context->conversationId, $context->runId, $context->cancellation);
        $bytes = $this->sandbox->fetch(\OpenCCK\App\Agent\Tool\Sandbox\SandboxTool::holderOf($context), $limits, $path, AttachmentIntake::SANDBOX_MAX, $context->cancellation);
        $name = basename(str_replace('\\', '/', $path));
        $models = $this->models;
        return match ($model) {
            'vision' => $refs === [] ? self::notSet('vision') : self::answer($models->first($refs, static fn(string $ref): MediaAnswer => $models->look($ref, [['bytes' => $bytes, 'mime' => self::mime($name)]], $question, $call))),
            'speech' => $refs === [] ? self::notSet('speech') : (($args['speakers'] ?? null) === true
                ? $this->withSpeakers($context, $refs, $bytes, $name, $call)
                : self::answer($models->first($refs, static fn(string $ref): MediaAnswer => $models->transcribe($ref, $bytes, $name, $call)))),
            // a vision model asked for a video: by its frames and speech, the way the refusal of the video models names
            default => $refs !== [] && ($asked === null || $asked === '' || in_array($asked, $settings->models('video'), true))
                ? self::ofVideo($models->first($refs, static fn(string $ref): MediaAnswer => $models->video($ref, $bytes, self::mime($name), $question, $call)))
                : $this->byFrames($context, $bytes, $question, $asked, $call),
        };
    }

    /**
     * Speech with its speakers: the words with their time from the speech model, the voices from the voiceprint
     * service, glued into turns; known voices the member may hear are named. Without the service or the time of words
     * — the text alone, with the reason.
     *
     * @param non-empty-list<string> $refs
     */
    private function withSpeakers(ToolContext $context, array $refs, string $bytes, string $name, MediaCall $call): ToolResult {
        $models = $this->models;
        if ($this->voices === null || !$this->voices->up()) {
            $plain = self::answer($models->first($refs, static fn(string $ref): MediaAnswer => $models->transcribe($ref, $bytes, $name, $call)));
            $why = $this->voices !== null && $this->voices->off() ? 'tool.media.voices_off' : 'tool.media.no_voiceprint';
            return $plain->isError ? $plain : ToolResult::ok($plain->content . "\n\n" . t($why));
        }
        $heard = $models->first($refs, static fn(string $ref): MediaAnswer => $models->transcribeWords($ref, $bytes, $name, $call));
        if ($heard->text === null) {
            return self::answer($heard);
        }
        // known voices only in the member's private chat: the names of the people they know stay out of groups
        [$known, $names] = $this->known === null || !VoicesTool::privateChat($context->policy) ? [[], []] : ($this->known)($context->member->id);
        try {
            $segments = $this->voices->diarize($bytes, $name, $known, $context->cancellation);
        } catch (\RuntimeException $e) {
            return ToolResult::ok(sprintf(t('media.intake.by_model'), $heard->model) . "\n" . SecretMasker::mask($heard->text) . "\n\n" . sprintf(t('tool.media.voices_failed'), $e->getMessage()));
        }
        $count = count(array_unique(array_column($segments, 'voice')));
        if ($heard->words === []) {
            return ToolResult::ok(sprintf(t('media.intake.by_model'), $heard->model) . "\n" . SecretMasker::mask($heard->text) . "\n\n" . sprintf(t('tool.media.no_word_times'), $count));
        }
        $label = static fn(?int $voice, ?string $id): string => $id !== null && isset($names[$id])
            ? $names[$id]
            : ($voice === null ? t('tool.media.voice_unknown') : sprintf(t('tool.media.voice'), $voice + 1));
        $turns = \OpenCCK\App\Agent\Media\SpeakerTurns::turns($heard->words, $segments);
        return ToolResult::ok(sprintf(t('tool.media.by_voices'), $heard->model, $count) . "\n" . SecretMasker::mask(\OpenCCK\App\Agent\Media\SpeakerTurns::render($turns, $label)));
    }

    /** No video model: its frames go to a vision model, its sound to a speech model, both answers together. */
    private function byFrames(ToolContext $context, string $bytes, string $question, ?string $asked, MediaCall $call): ToolResult {
        $settings = $this->prefs->settings;
        $vision = MediaPrefs::candidates($settings, 'vision', $this->prefs->of($context->member->id, 'image')->model, $asked, $context->conversationId);
        $speech = MediaPrefs::candidates($settings, 'speech', $this->prefs->of($context->member->id, 'voice')->model, null, $context->conversationId);
        if ($vision === [] && $speech === []) {
            return self::notSet('video');
        }
        // spec: brief/skills-mcp.md#как-сделано-вынесенные-модули — frames and sound come from the media-video module, not the sandbox
        if ($this->video === null || !$this->video->up()) {
            return ToolResult::error(t('tool.media.no_video_module'));
        }
        try {
            $video = $this->video->frames($bytes, 8, $context->cancellation);
        } catch (\RuntimeException $e) {
            return ToolResult::error(sprintf(t('tool.media.no_frames'), $e->getMessage()));
        }
        $frames = array_map(static fn(string $frame): array => ['bytes' => $frame, 'mime' => 'image/jpeg'], $video['frames']);
        $parts = [];
        $seen = null;
        $heard = null;
        $models = $this->models;
        if ($frames !== [] && $vision !== []) {
            $seen = $models->first($vision, static fn(string $ref): MediaAnswer => $models->look($ref, $frames, $question . ' ' . t('tool.media.frames_note'), $call));
            $parts[] = self::part($seen, 'tool.media.frames', 'tool.media.part_frames');
        }
        $sound = $video['audio'];
        if ($sound !== null && $speech !== []) {
            $heard = $models->first($speech, static fn(string $ref): MediaAnswer => $models->transcribe($ref, $sound, 'audio.m4a', $call));
            $parts[] = self::part($heard, 'tool.media.speech', 'tool.media.part_speech');
        }
        if ($parts === []) {
            return ToolResult::error(t('tool.media.nothing'));
        }
        // an error of a model passed for what is on the video: a read without a word of either model is a failure
        if (($seen->text ?? null) === null && ($heard->text ?? null) === null) {
            return ToolResult::error(sprintf(t('tool.media.frames_failed'), $seen->error ?? '—', $heard->error ?? '—'));
        }
        return ToolResult::ok(implode("\n\n", $parts))->withNotice($seen?->notice());
    }

    private static function part(MediaAnswer $answer, string $template, string $name): string {
        return $answer->text === null
            ? sprintf(t('tool.media.part_failed'), t($name), $answer->error ?? '')
            : sprintf(t($template), $answer->model, SecretMasker::mask($answer->text));
    }

    /** The text of a document from the offset on, up to the limit: office and PDF read by media-docs, the rest as text. */
    private function extract(ToolContext $context, SandboxLimits $limits, string $path, int $offset): ToolResult {
        $limit = $this->prefs->settings->textLimit;
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (in_array($extension, DocsService::KINDS, true)) {
            // spec: brief/skills-mcp.md#как-сделано-вынесенные-модули — office documents and PDF are read by the media-docs module
            if ($this->docs === null || !$this->docs->up()) {
                return ToolResult::error(t('media.intake.no_docs_module'));
            }
            $bytes = $this->sandbox->fetch(\OpenCCK\App\Agent\Tool\Sandbox\SandboxTool::holderOf($context), $limits, $path, AttachmentIntake::SANDBOX_MAX, $context->cancellation);
            try {
                [$status, $text] = $this->docs->extract($bytes, basename(str_replace('\\', '/', $path)), $offset + $limit, $context->cancellation);
            } catch (\RuntimeException $e) {
                return ToolResult::error(sprintf(t('media.intake.not_extracted'), $e->getMessage()));
            }
            if ($status !== 200) {
                return ToolResult::error($status === 415 ? t('media.intake.unsupported') : sprintf(t('media.intake.not_extracted'), $text));
            }
        } else {
            $bytes = $this->sandbox->fetch(\OpenCCK\App\Agent\Tool\Sandbox\SandboxTool::holderOf($context), $limits, $path, AttachmentIntake::SANDBOX_MAX, $context->cancellation);
            $converted = mb_check_encoding($bytes, 'UTF-8') ? $bytes : iconv('Windows-1251', 'UTF-8', $bytes);
            $text = $converted === false ? '' : $converted;
        }
        $piece = mb_substr($text, $offset, $limit);
        $rest = mb_strlen($text) - $offset - mb_strlen($piece);
        return ToolResult::ok(SecretMasker::mask($piece) . ($rest > 0 || mb_strlen($piece) === $limit ? sprintf(t('tool.media.more'), $offset + mb_strlen($piece)) : ''));
    }

    /** spec: brief/internet.md#модели-вложений — the way on when every video model refused */
    private static function ofVideo(MediaAnswer $answer): ToolResult {
        return $answer->text === null ? ToolResult::error(sprintf(t('tool.media.video_failed'), $answer->error ?? '')) : self::answer($answer);
    }

    private static function answer(MediaAnswer $answer): ToolResult {
        return $answer->text === null
            ? ToolResult::error(sprintf(t('media.intake.failed_models'), $answer->error ?? ''))
            : ToolResult::ok(sprintf(t('media.intake.by_model'), $answer->model) . "\n" . SecretMasker::mask($answer->text))->withNotice($answer->notice());
    }

    private static function notSet(string $model): ToolResult {
        return ToolResult::error(sprintf(t('media.intake.not_set'), t('media.model.' . $model), 'MEDIA_' . strtoupper($model) . '_MODELS', t('media.input.' . $model)));
    }

    private static function mime(string $name): string {
        return match (strtolower(pathinfo($name, PATHINFO_EXTENSION))) {
            'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif', 'jpg', 'jpeg' => 'image/jpeg',
            'mp4' => 'video/mp4', 'webm' => 'video/webm', 'mov' => 'video/quicktime', 'mkv' => 'video/x-matroska',
            default => 'application/octet-stream',
        };
    }
}
