<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool\Memory;

use Mercurius\Llm\ToolDefinition;
use OpenCCK\App\Agent\Tool\Args;
use OpenCCK\App\Agent\Tool\Tool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Agent\Tool\ToolResult;
use OpenCCK\App\Job\MemberClock;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Repository\MemberPrefRepository;

use function Mercurius\I18n\t;

/**
 * The member's own time zone and quiet hours: their jobs run by their clock, reports wait for the end of their
 * night. Without arguments — what is set now. Each member changes only their own.
 *
 * spec: brief/members.md#несколько-пользователей
 */
final class MyPreferencesTool implements Tool, \OpenCCK\App\Agent\Tool\Unspillable {
    public const NAME = 'my_preferences';

    public function __construct(
        private readonly MemberPrefRepository $prefs,
        private readonly MemberClock $clock,
        /** spec: brief/agent-loop.md#уровни-точки-сжатия — the compaction point of the member's private chats */
        private readonly ?\OpenCCK\App\Agent\Context\LevelPoints $points = null,
        /** spec: brief/client-app.md#автор-коммитов-участника — whose name stands in the member's commits */
        private readonly ?\OpenCCK\Domain\Repository\GitPersonRepository $people = null,
    ) {}

    public function definition(): ToolDefinition {
        return new ToolDefinition(self::NAME, t('tool.my_preferences.about'), [
            'type' => 'object',
            'properties' => [
                'timezone' => ['type' => 'string', 'maxLength' => 64, 'description' => t('tool.my_preferences.timezone')],
                'quiet_hours' => ['type' => 'string', 'maxLength' => 16, 'description' => t('tool.my_preferences.quiet')],
                'point' => ['type' => 'string', 'maxLength' => 16, 'description' => t('tool.my_preferences.point')],
                'commit_name' => ['type' => 'string', 'maxLength' => 100, 'description' => t('tool.my_preferences.commit_name')],
                'commit_mail' => ['type' => 'string', 'maxLength' => 200, 'description' => t('tool.my_preferences.commit_mail')],
            ],
            'additionalProperties' => false,
        ]);
    }

    public function danger(array $args): DangerClass {
        return $args === [] ? DangerClass::Read : DangerClass::Write;
    }

    public function untrusted(): bool {
        return false;
    }

    public function timeout(): int {
        return 10;
    }

    public function execute(array $args, ToolContext $context): ToolResult {
        $id = $context->member->id;
        $current = $this->prefs->get($id);
        $zone = $current['timezone'];
        $quiet = $current['quiet'];
        $askedZone = Args::string($args, 'timezone');
        if ($askedZone !== null) {
            $askedZone = trim($askedZone);
            if ($askedZone === 'default') {
                $zone = null;
            } elseif (MemberClock::parseZone($askedZone) === null) {
                return ToolResult::error(t('tool.my_preferences.bad_zone'));
            } else {
                $zone = $askedZone;
            }
        }
        $askedQuiet = Args::string($args, 'quiet_hours');
        if ($askedQuiet !== null) {
            $askedQuiet = trim($askedQuiet);
            if ($askedQuiet === 'default') {
                $quiet = null;
            } elseif ($askedQuiet === 'none' || $askedQuiet === '') {
                $quiet = '';
            } elseif (MemberClock::parseQuiet($askedQuiet) === null) {
                return ToolResult::error(t('tool.my_preferences.bad_quiet'));
            } else {
                $quiet = $askedQuiet;
            }
        }
        if ($askedZone !== null || $askedQuiet !== null) {
            $this->prefs->save($id, $zone, $quiet);
        }
        $commits = '';
        if ($this->people !== null) {
            $askedName = Args::string($args, 'commit_name');
            $askedMail = Args::string($args, 'commit_mail');
            if ($askedName !== null || $askedMail !== null) {
                $now = $this->people->author($id);
                [$name, $mail] = [trim($askedName ?? $now->name ?? ''), trim($askedMail ?? $now->mail ?? '')];
                $author = \OpenCCK\Domain\Git\CommitAuthor::of($name, $mail);
                if ($author === null && $name . $mail !== '') {
                    return ToolResult::error(t('tool.my_preferences.bad_author'));
                }
                $this->people->saveAuthor($id, $author);
            }
            $author = $this->people->author($id);
            $commits = "\n" . ($author === null ? t('tool.my_preferences.no_author') : sprintf(t('tool.my_preferences.author'), $author->name, $author->mail));
        }
        $point = '';
        if ($this->points !== null) {
            $asked = Args::string($args, 'point');
            if ($asked !== null) {
                try {
                    $this->points->set($context->member, \OpenCCK\Domain\Repository\ContextLimitRepository::MEMBER, $id, $asked);
                } catch (\DomainException $e) {
                    return ToolResult::error($e->getMessage());
                }
            }
            $value = $this->points->value(\OpenCCK\Domain\Repository\ContextLimitRepository::MEMBER, $id) ?? t('agent.context_point.unset');
            $point = "\n" . sprintf(t('tool.my_preferences.point_now'), $value, $this->points->line($context->conversationId));
        }
        $hours = $this->clock->quiet($id);
        return ToolResult::ok(sprintf(
            t('tool.my_preferences.now'),
            $this->clock->zone($id)->getName(),
            $hours === null ? t('tool.my_preferences.no_quiet') : sprintf('%d–%d', $hours[0], $hours[1]),
            $zone === null && $quiet === null ? t('tool.my_preferences.defaults') : '',
        ) . $point . $commits);
    }
}
