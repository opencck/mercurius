<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool\Files;

use Mercurius\Llm\ToolDefinition;
use OpenCCK\App\Agent\Sandbox\Sandbox;
use OpenCCK\App\Agent\Sandbox\SandboxFailure;
use OpenCCK\App\Agent\Sandbox\StreamsFiles;
use OpenCCK\App\Agent\Tool\Args;
use OpenCCK\App\Agent\Tool\Sandbox\SandboxTool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Agent\Tool\ToolResult;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Agent\SandboxLimits;
use OpenCCK\Infrastructure\Media\VideoService;
use RuntimeException;

use function Mercurius\I18n\t;

/**
 * Video editing by the media-video module: clips of the sandbox are cut, sped up, coloured, brought to one frame, rate
 * and codec, joined with transitions, given music, texts and subtitles — by a description of numbers, names from lists
 * and text, never a filter string. The paths of the description become the numbered files of the module here; the files
 * go sandbox → a local file → the module and back as streams. Offered only while the module answers.
 *
 * spec: brief/internet.md#монтаж-видео
 * spec: services/media-video/BRIEF.md#монтаж
 * ref: references/hermes-agent/skills/creative/manim-video/references/rendering.md@e96221f:L39-L67 — склейка и звук
 *      ffmpeg из песочницы; у нас — модуль с проверенным описанием: песочнице ffmpeg не нужен, строка фильтров не
 *      принимается
 */
final class VideoEditTool extends SandboxTool implements \OpenCCK\App\Agent\Tool\Available, \OpenCCK\App\Agent\Tool\LongRunning {
    public const NAME = 'video_edit';
    public const MAX_FILES = 16;
    /** the parts of the description the module takes; the paths in them are replaced by numbers */
    private const PARTS = ['clips', 'transition', 'size', 'fps', 'color', 'clip_volume', 'audio', 'texts', 'subtitles'];

    public function __construct(
        Sandbox $sandbox,
        private readonly VideoService $video,
        /** MEDIA_VIDEO_MAX_MB of the module, bytes: all files of an edit together */
        private readonly int $maxBytes,
        /** MEDIA_VIDEO_TIMEOUT of the module, seconds */
        private readonly int $moduleTimeout = 120,
    ) {
        parent::__construct($sandbox);
    }

    public function available(): bool {
        return $this->video->up();
    }

    public function danger(array $args): DangerClass {
        return ($args['action'] ?? 'edit') === 'probe' ? DangerClass::Read : DangerClass::Write;
    }

    public function timeout(): int {
        return max(1, $this->moduleTimeout + 180);
    }

    public function definition(): ToolDefinition {
        $number = ['type' => 'number'];
        $color = ['type' => 'object', 'description' => t('tool.video_edit.color'), 'properties' => ['brightness' => $number, 'contrast' => $number, 'saturation' => $number, 'gamma' => $number], 'additionalProperties' => false];
        $path = ['type' => 'string', 'maxLength' => 500];
        return new ToolDefinition(self::NAME, sprintf(t('tool.video_edit.about'), intdiv($this->maxBytes, 1_000_000)), [
            'type' => 'object',
            'properties' => [
                'action' => ['type' => 'string', 'enum' => ['edit', 'probe'], 'description' => t('tool.video_edit.action')],
                'path' => $path + ['description' => t('tool.video_edit.path')],
                'clips' => ['type' => 'array', 'maxItems' => 32, 'description' => t('tool.video_edit.clips'), 'items' => ['type' => 'object', 'properties' => [
                    'file' => $path, 'start' => $number, 'end' => $number, 'speed' => $number, 'mute' => ['type' => 'boolean'], 'color' => $color,
                ], 'required' => ['file'], 'additionalProperties' => false]],
                'transition' => ['type' => 'object', 'description' => t('tool.video_edit.transition'), 'properties' => [
                    'type' => ['type' => 'string', 'enum' => ['fade', 'fadeblack', 'fadewhite', 'dissolve', 'wipeleft', 'wiperight', 'wipeup', 'wipedown', 'slideleft', 'slideright', 'slideup', 'slidedown', 'circleopen', 'circleclose', 'radial', 'smoothleft', 'smoothright', 'zoomin']],
                    'seconds' => $number,
                ], 'additionalProperties' => false],
                'size' => ['type' => 'object', 'description' => t('tool.video_edit.size'), 'properties' => [
                    'width' => ['type' => 'integer'], 'height' => ['type' => 'integer'], 'fit' => ['type' => 'string', 'enum' => ['pad', 'crop', 'stretch']],
                ], 'required' => ['width', 'height'], 'additionalProperties' => false],
                'fps' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 60],
                'color' => $color,
                'clip_volume' => ['type' => 'number', 'minimum' => 0, 'maximum' => 4, 'description' => t('tool.video_edit.clip_volume')],
                'audio' => ['type' => 'array', 'maxItems' => 8, 'description' => t('tool.video_edit.audio'), 'items' => ['type' => 'object', 'properties' => [
                    'file' => $path, 'volume' => $number, 'at' => $number, 'start' => $number, 'end' => $number, 'loop' => ['type' => 'boolean'], 'fade_in' => $number, 'fade_out' => $number,
                ], 'required' => ['file'], 'additionalProperties' => false]],
                'texts' => ['type' => 'array', 'maxItems' => 50, 'description' => t('tool.video_edit.texts'), 'items' => ['type' => 'object', 'properties' => [
                    'text' => ['type' => 'string', 'maxLength' => 500], 'start' => $number, 'end' => $number,
                    'position' => ['type' => 'string', 'enum' => ['top', 'center', 'bottom', 'top-left', 'top-right', 'bottom-left', 'bottom-right']],
                    'size' => ['type' => 'integer'], 'color' => ['type' => 'string'], 'border' => ['type' => 'integer'], 'border_color' => ['type' => 'string'], 'box' => ['type' => 'boolean'],
                ], 'required' => ['text'], 'additionalProperties' => false]],
                'subtitles' => ['type' => 'object', 'description' => t('tool.video_edit.subtitles'), 'properties' => [
                    'file' => $path,
                    'cues' => ['type' => 'array', 'maxItems' => 500, 'items' => ['type' => 'object', 'properties' => ['start' => $number, 'end' => $number, 'text' => ['type' => 'string', 'maxLength' => 500]], 'required' => ['start', 'end', 'text'], 'additionalProperties' => false]],
                    'size' => ['type' => 'integer'], 'color' => ['type' => 'string'], 'position' => ['type' => 'string', 'enum' => ['bottom', 'top', 'center']],
                    // spec: services/media-video/BRIEF.md#монтаж — the look of cues and the fonts of the sandbox
                    'font' => ['type' => 'string', 'maxLength' => 64], 'fonts' => ['type' => 'array', 'maxItems' => 4, 'items' => $path],
                    'bold' => ['type' => 'boolean'], 'border' => ['type' => 'integer'], 'border_color' => ['type' => 'string'], 'shadow' => ['type' => 'integer'],
                ], 'additionalProperties' => false],
                'crf' => ['type' => 'integer', 'minimum' => 14, 'maximum' => 40, 'description' => t('tool.video_edit.crf')],
                'output' => $path + ['description' => t('tool.video_edit.output')],
                'area' => self::areaProperty(),
            ],
            'additionalProperties' => false,
        ]);
    }

    protected function run(array $args, ToolContext $context, SandboxLimits $limits): ToolResult {
        if (!$this->sandbox instanceof StreamsFiles) {
            return ToolResult::error(t('tool.video_edit.no_streams'));
        }
        $holder = $this->holder($args, $context);
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'video-edit-' . bin2hex(random_bytes(8));
        if (!@mkdir($dir, 0700)) {
            return ToolResult::error(t('tool.video_edit.no_room'));
        }
        try {
            if (($args['action'] ?? 'edit') === 'probe') {
                $path = trim(Args::string($args, 'path') ?? '');
                if ($path === '') {
                    return ToolResult::error(t('tool.video_edit.probe_path'));
                }
                $this->sandbox->fetchTo($holder, $limits, $path, $this->maxBytes, "$dir/in", $context->cancellation);
                $info = $this->video->probe("$dir/in", $context->cancellation);
                return ToolResult::ok(sprintf(t('tool.video_edit.probed'), $path, self::n($info['seconds']), $info['width'], $info['height'], self::n($info['fps']),
                    $info['video'] ?? '—', $info['audio'] ?? '—', self::mb($info['bytes'])));
            }
            [$recipe, $paths] = self::recipe($args);
            $output = trim(Args::string($args, 'output') ?? '');
            $output = $output === '' ? 'video/edit-' . gmdate('Ymd-His') . '.mp4' : $output;
            if (strtolower(pathinfo($output, PATHINFO_EXTENSION)) !== 'mp4') {
                return ToolResult::error(t('tool.video_edit.output_mp4'));
            }
            $files = [];
            $total = 0;
            foreach ($paths as $k => $path) {
                $local = "$dir/in$k";
                if ($total >= $this->maxBytes) {
                    return ToolResult::error(sprintf(t('tool.video_edit.too_large'), intdiv($this->maxBytes, 1_000_000)));
                }
                $total += $this->sandbox->fetchTo($holder, $limits, $path, $this->maxBytes - $total, $local, $context->cancellation);
                $files[] = $local;
            }
            $made = $this->video->edit($recipe, $files, "$dir/out.mp4", $context->cancellation);
            $this->sandbox->putFrom($holder, $limits, $output, "$dir/out.mp4", $context->cancellation);
            return ToolResult::ok(sprintf(t('tool.video_edit.saved'), $output, self::n($made['seconds']), $made['width'], $made['height'], self::mb((int) @filesize("$dir/out.mp4"))));
        } catch (\InvalidArgumentException $e) {
            return ToolResult::error($e->getMessage());
        } catch (SandboxFailure | RuntimeException $e) {
            return ToolResult::error(sprintf(t('tool.video_edit.failed'), $e->getMessage()));
        } finally {
            $left = glob($dir . DIRECTORY_SEPARATOR . '*');
            foreach ($left === false ? [] : $left as $file) {
                @unlink($file);
            }
            @rmdir($dir);
        }
    }

    /**
     * The recipe for the module: the parts as the model gave them, a path of the sandbox in place of every `file` turned
     * into the number of the file in order of first use; the module checks the rest.
     *
     * @param array<string, mixed> $args
     * @return array{array<string, mixed>, list<string>}
     * @throws \InvalidArgumentException a message for the model
     */
    private static function recipe(array $args): array {
        $paths = [];
        $number = static function (mixed $file, string $where) use (&$paths): int {
            if (!is_string($file) || trim($file) === '') {
                throw new \InvalidArgumentException(sprintf(t('tool.video_edit.file_path'), $where));
            }
            $at = array_search(trim($file), $paths, true);
            if ($at === false) {
                $paths[] = trim($file);
                $at = count($paths) - 1;
            }
            if (count($paths) > self::MAX_FILES) {
                throw new \InvalidArgumentException(sprintf(t('tool.video_edit.too_many'), self::MAX_FILES));
            }
            return $at;
        };
        $clips = $args['clips'] ?? null;
        if (!is_array($clips) || $clips === []) {
            throw new \InvalidArgumentException(t('tool.video_edit.no_clips'));
        }
        $recipe = [];
        foreach (self::PARTS as $part) {
            if (!array_key_exists($part, $args)) {
                continue;
            }
            /** @var mixed $value */
            $value = $args[$part];
            if (($part === 'clips' || $part === 'audio') && is_array($value)) {
                /** @var mixed $item */
                foreach ($value as $i => $item) {
                    if (is_array($item)) {
                        $item['file'] = $number($item['file'] ?? null, $part . '[' . $i . ']');
                        $value[$i] = $item;
                    }
                }
            }
            if ($part === 'subtitles' && is_array($value) && isset($value['file'])) {
                $value['file'] = $number($value['file'], 'subtitles');
            }
            if ($part === 'subtitles' && is_array($value) && isset($value['fonts']) && is_array($value['fonts'])) {
                $fonts = [];
                /** @var mixed $font */
                foreach ($value['fonts'] as $i => $font) {
                    $fonts[] = $number($font, 'subtitles.fonts[' . $i . ']');
                }
                $value['fonts'] = $fonts;
            }
            $recipe = array_replace($recipe, [$part => $value]);
        }
        if (isset($args['crf'])) {
            $recipe['output'] = ['crf' => $args['crf']];
        }
        return [$recipe, $paths];
    }

    private static function n(float $value): string {
        return rtrim(rtrim(sprintf('%.2F', $value), '0'), '.');
    }

    private static function mb(int $bytes): string {
        return number_format($bytes / 1_000_000, 1, '.', '');
    }
}
