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
        /** spec: brief/agent-loop.md#объём-беседы-и-порог-сжатия — the limits of the context in the member's private chats */
        private readonly ?\OpenCCK\Domain\Repository\ContextLimitRepository $limits = null,
        /** spec: brief/client-app.md#автор-коммитов-участника — whose name stands in the member's commits */
        private readonly ?\OpenCCK\Domain\Repository\GitPersonRepository $people = null,
        /** @var (\Closure(int, ?int, ?int): string)|null what is in force in a conversation with these tokens and percent */
        private readonly ?\Closure $describeLimits = null,
    ) {}

    public function definition(): ToolDefinition {
        return new ToolDefinition(self::NAME, t('tool.my_preferences.about'), [
            'type' => 'object',
            'properties' => [
                'timezone' => ['type' => 'string', 'maxLength' => 64, 'description' => t('tool.my_preferences.timezone')],
                'quiet_hours' => ['type' => 'string', 'maxLength' => 16, 'description' => t('tool.my_preferences.quiet')],
                'context_tokens' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 10_000_000, 'description' => t('tool.my_preferences.context_tokens')],
                'commit_name' => ['type' => 'string', 'maxLength' => 100, 'description' => t('tool.my_preferences.commit_name')],
                'commit_mail' => ['type' => 'string', 'maxLength' => 200, 'description' => t('tool.my_preferences.commit_mail')],
                'compact_percent' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 95, 'description' => t('tool.my_preferences.compact_percent')],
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
        $conversationId = $context->conversationId;
        $context = '';
        if ($this->limits !== null) {
            [$tokens, $percent] = $this->limits->get(\OpenCCK\Domain\Repository\ContextLimitRepository::MEMBER, $id);
            $askedTokens = isset($args['context_tokens']) && is_int($args['context_tokens']) ? $args['context_tokens'] : null;
            $askedPercent = isset($args['compact_percent']) && is_int($args['compact_percent']) ? $args['compact_percent'] : null;
            if ($askedTokens !== null) {
                [$tokens, $error] = \OpenCCK\App\Agent\Context\ContextLimits::tokens($askedTokens);
                if ($error !== null) {
                    return ToolResult::error($error);
                }
            }
            if ($askedPercent !== null) {
                [$percent, $error] = \OpenCCK\App\Agent\Context\ContextLimits::percent($askedPercent);
                if ($error !== null) {
                    return ToolResult::error($error);
                }
            }
            if ($askedTokens !== null || $askedPercent !== null) {
                $this->limits->save(\OpenCCK\Domain\Repository\ContextLimitRepository::MEMBER, $id, $tokens, $percent);
            }
            $context = "\n" . ($this->describeLimits === null
                ? \OpenCCK\App\Agent\Context\ContextLimits::describe($tokens, $percent)
                : ($this->describeLimits)($conversationId, $tokens, $percent));
        }
        $hours = $this->clock->quiet($id);
        return ToolResult::ok(sprintf(
            t('tool.my_preferences.now'),
            $this->clock->zone($id)->getName(),
            $hours === null ? t('tool.my_preferences.no_quiet') : sprintf('%d–%d', $hours[0], $hours[1]),
            $zone === null && $quiet === null ? t('tool.my_preferences.defaults') : '',
        ) . $context . $commits);
    }
}
