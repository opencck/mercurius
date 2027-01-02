<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool\Files;

use Mercurius\Llm\MediaPart;
use Mercurius\Llm\ToolDefinition;
use OpenCCK\App\Agent\Sandbox\Sandbox;
use OpenCCK\App\Agent\Tool\Args;
use OpenCCK\App\Agent\Tool\Sandbox\SandboxTool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Agent\Tool\ToolResult;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Agent\SandboxLimits;
use OpenCCK\Infrastructure\Config\MediaSettings;
use OpenCCK\Infrastructure\Media\MediaCall;
use OpenCCK\Infrastructure\Media\MediaModels;

use function Mercurius\I18n\t;

/**
 * Speech from a text (`voice_generate`, the category voice) or a video from a description (`video_generate`, the
 * category film), saved as a file of the member's sandbox. The models of these categories: of providers MCP
 * servers offer, of OpenRouter, for a video of Alibaba too; the first of the list makes it, the next one when it fails.
 * Offered only while the list has a model.
 *
 * spec: brief/models.md#генерация-речи
 * spec: brief/models.md#генерация-видео
 * spec: brief/skills-mcp.md#провайдеры-моделей-от-mcp
 */
final class MediaMakeTool extends SandboxTool implements \OpenCCK\App\Agent\Tool\Available, \OpenCCK\App\Agent\Tool\LongRunning, \OpenCCK\App\Agent\Tool\GrantKeyed, \OpenCCK\App\Agent\Tool\ChecksBeforeApproval, \OpenCCK\App\Agent\Tool\OffersListing {
    public const VOICE = 'voice_generate';
    public const FILM = 'video_generate';
    /**
     * The extension of a saved file: by its type, else a plain short extension of the name the server gave, else bin —
     * the name is the server's word and chooses no more than that.
     */
    public static function extensionOf(string $type, string $name): string {
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        return self::EXT[$type] ?? (preg_match('~^[a-z0-9]{1,5}\z~', $ext) === 1 ? $ext : 'bin');
    }

    /** the picture to start a video from: a file of the sandbox by its extension, up to 20 MB as the providers take */
    private const IMAGES = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp'];
    private const IMAGE_MAX = 20 * 1024 * 1024;

    private const EXT = ['audio/wav' => 'wav', 'audio/x-wav' => 'wav', 'audio/mpeg' => 'mp3', 'audio/ogg' => 'ogg', 'video/mp4' => 'mp4', 'video/webm' => 'webm', 'video/quicktime' => 'mov'];

    public function __construct(
        Sandbox $sandbox,
        private readonly MediaModels $models,
        private readonly MediaSettings $settings,
        /** voice or film */
        private readonly string $kind,
        /** puts a model on the list of the category, by the press of the owner of the agent; null — the lists are fixed */
        private readonly ?\Closure $list = null,
    ) {
        parent::__construct($sandbox);
    }

    /**
     * The model a call names when the owner's list does not have it; null — an ordinary call.
     *
     * @param array<string, mixed> $args
     */
    private function offList(array $args): ?string {
        $asked = trim(Args::string($args, 'model') ?? '');
        return $asked === '' || in_array($asked, $this->settings->models($this->kind), true) ? null : $asked;
    }

    /** spec: brief/models.md#модель-вне-списка — asked about each time: no grant covers it but a model on the list */
    public function grantKey(array $args): ?string {
        $model = $this->offList($args);
        return $model === null ? null : \OpenCCK\App\Agent\GrantKeys::OFF_LIST . $this->kind . ':' . $model;
    }

    public function describe(array $args): string {
        $model = $this->offList($args);
        return $model === null ? ($this->kind === 'voice' ? self::VOICE : self::FILM) : sprintf(t('tool.media_make.off_list'), $model, $this->kind);
    }

    public function listing(array $args): ?string {
        return $this->list === null || $this->offList($args) === null ? null : $this->kind;
    }

    /** A card that could only end in an error is not shown: a model this category cannot be made by. */
    public function refuseEarly(array $args, ToolContext $context): ?ToolResult {
        $model = $this->offList($args);
        return $model === null || (mb_strlen($model) <= 120 && preg_match('~^[\x21-\x7e]+$~D', $model) === 1 && !str_contains($model, ',') && MediaSettings::serves($this->kind, $model))
            ? null
            : ToolResult::error(sprintf(t('tool.image_generate.not_in_list'), implode(', ', $this->settings->models($this->kind))));
    }

    public function available(): bool {
        return $this->settings->models($this->kind) !== [];
    }

    public function definition(): ToolDefinition {
        $voice = $this->kind === 'voice';
        $properties = $voice
            ? ['text' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 5000, 'description' => t('tool.media_make.text')],
                // ref: references/hermes-agent/tools/tts_tool_openai.py@e96221fa:L179-L186 — a voice and the delivery
                //      instructions; the voice is one of the model's list, the first when not named
                'voice' => ['type' => 'string', 'maxLength' => 60, 'description' => t('tool.media_make.voice')],
                'instructions' => ['type' => 'string', 'maxLength' => 500, 'description' => t('tool.media_make.instructions')]]
            : ['prompt' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 4000, 'description' => t('tool.media_make.prompt')],
                'aspect_ratio' => ['type' => 'string', 'pattern' => '^[0-9]{1,2}:[0-9]{1,2}$', 'description' => t('tool.media_make.aspect')],
                // ref: references/hermes-agent/tools/video_generation_tool.py@e96221fa:L27-L69 (VIDEO_GENERATE_SCHEMA),
                //      L324-L355 — the duration, the resolution and a picture to animate; the model is the owner's list
                'duration' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 30, 'description' => t('tool.media_make.duration')],
                'resolution' => ['type' => 'string', 'enum' => ['480p', '720p', '1080p'], 'description' => t('tool.media_make.resolution')],
                'image' => ['type' => 'string', 'maxLength' => 500, 'description' => t('tool.media_make.image')],
                'audio' => ['type' => 'boolean', 'description' => t('tool.media_make.audio')]];
        $properties['model'] = ['type' => 'string', 'maxLength' => 200, 'description' => t('tool.media_make.model')];
        $properties['name'] = ['type' => 'string', 'maxLength' => 80, 'description' => t('tool.media_make.name')];
        return new ToolDefinition(
            $voice ? self::VOICE : self::FILM,
            sprintf(t($voice ? 'tool.media_make.voice_about' : 'tool.media_make.film_about'), implode(', ', $this->settings->models($this->kind))),
            ['type' => 'object', 'properties' => $properties, 'required' => [$voice ? 'text' : 'prompt'], 'additionalProperties' => false],
        );
    }

    /** A video is an expensive call: it is asked of the owner like other irreversible spending. */
    public function danger(array $args): DangerClass {
        return $this->kind === 'voice' && $this->offList($args) === null ? DangerClass::Write : DangerClass::Irreversible;
    }

    public function timeout(): int {
        return $this->kind === 'voice' ? 300 : 900;
    }

    protected function run(array $args, ToolContext $context, SandboxLimits $limits): ToolResult {
        $voice = $this->kind === 'voice';
        $input = trim(Args::string($args, $voice ? 'text' : 'prompt') ?? '');
        if ($input === '') {
            return ToolResult::error(t('tool.media_make.empty'));
        }
        $list = $this->settings->models($this->kind);
        $asked = Args::string($args, 'model');
        $offList = $this->offList($args);
        $listed = '';
        if ($offList !== null) {
            $refused = $context->approved ? $this->refuseEarly($args, $context) : ToolResult::error(sprintf(t('tool.image_generate.not_in_list'), implode(', ', $list)));
            if ($refused !== null) {
                return $refused;
            }
            if ($context->choice === self::LISTED && $this->list !== null) {
                try {
                    ($this->list)($this->kind, $offList);
                    $listed = ' ' . sprintf(t('tool.media_make.listed'), $offList);
                } catch (\DomainException $e) {
                    // the call itself is allowed: the list is told of, not a reason to refuse
                    $listed = ' ' . $e->getMessage();
                }
            }
        }
        $call = new MediaCall($context->conversationId, $context->runId, $context->cancellation);
        $frame = null;
        $image = $voice ? null : Args::string($args, 'image');
        if ($image !== null && $image !== '') {
            $mime = self::IMAGES[strtolower(pathinfo($image, PATHINFO_EXTENSION))] ?? null;
            if ($mime === null) {
                return ToolResult::error(t('tool.media_make.image_kind'));
            }
            $frame = MediaPart::image($mime, $this->sandbox->fetch(\OpenCCK\App\Agent\Tool\Sandbox\SandboxTool::holderOf($context), $limits, $image, self::IMAGE_MAX, $context->cancellation));
        }
        $aspect = Args::string($args, 'aspect_ratio');
        $duration = Args::int($args, 'duration');
        $resolution = Args::string($args, 'resolution');
        $audio = isset($args['audio']) && is_bool($args['audio']) ? $args['audio'] : null;
        $errors = [];
        // spec: brief/models.md#модель-чата-по-категориям — the model asked for, the one chosen for the chat, the list
        // one off the list was allowed by itself: nothing else is made in its place
        foreach ($offList !== null ? [$offList] : $this->settings->ordered($this->kind, $context->conversationId, null, $asked) as $ref) {
            [$file, $error] = $voice
                ? $this->models->voice($ref, $input, $call, Args::string($args, 'voice'), Args::string($args, 'instructions'))
                : $this->models->film($ref, $input, $aspect !== null && preg_match('~^\d{1,2}:\d{1,2}$~', $aspect) === 1 ? $aspect : null, $call,
                    $duration !== null ? max(1, min(30, $duration)) : null,
                    in_array($resolution, ['480p', '720p', '1080p'], true) ? $resolution : null,
                    $frame,
                    $audio);
            if ($file !== null) {
                $base = preg_replace('~[^a-z0-9-]+~', '-', strtolower(Args::string($args, 'name') ?? '')) ?? '';
                $base = trim($base, '-') === '' ? ($voice ? 'speech' : 'video') . '-' . gmdate('Ymd-His') : trim($base, '-');
                $path = ($voice ? 'audio/' : 'video/') . $base . '.' . self::extensionOf($file['type'], $file['name']);
                $size = $this->save(\OpenCCK\App\Agent\Tool\Sandbox\SandboxTool::holderOf($context), $limits, $path, $file, $context);
                $said = $file['voice'] ?? null;
                $voiced = is_string($said) ? ' ' . sprintf(t('tool.media_make.voice_used'), $said) : '';
                return ToolResult::ok(sprintf(t('tool.media_make.saved'), $path, $ref, $size) . $voiced . $listed);
            }
            $errors[] = $ref . ': ' . ($error ?? '');
        }
        return ToolResult::error(sprintf(t('tool.media_make.failed'), implode('; ', $errors)) . $listed);
    }

    /**
     * The made file into the sandbox: from memory, or from the file on the disk by the stream, which is removed after.
     *
     * spec: packages/llm/BRIEF.md#видео — a video of any size is not held in memory
     *
     * @param array{name: string, type: string, bytes: string, file?: string, voice?: ?string} $file
     * @return int its size
     */
    private function save(int $holder, SandboxLimits $limits, string $path, array $file, ToolContext $context): int {
        $local = $file['file'] ?? null;
        if ($local === null) {
            $this->sandbox->put($holder, $limits, $path, $file['bytes'], $context->cancellation);
            return strlen($file['bytes']);
        }
        try {
            $size = (int) filesize($local);
            if ($this->sandbox instanceof \OpenCCK\App\Agent\Sandbox\StreamsFiles) {
                $this->sandbox->putFrom($holder, $limits, $path, $local, $context->cancellation);
            } else {
                $this->sandbox->put($holder, $limits, $path, (string) file_get_contents($local), $context->cancellation);
            }
            return $size;
        } finally {
            @unlink($local);
        }
    }
}
