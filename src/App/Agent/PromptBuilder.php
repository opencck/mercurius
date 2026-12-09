<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent;

use DateTimeImmutable;
use DateTimeZone;
use OpenCCK\App\Agent\Tool\Guard\UntrustedWrapper;
use OpenCCK\App\Service\SystemPrompt;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\Role;

use function Mercurius\I18n\t;

/**
 * The system prompt of a conversation, built once when it opens and kept unchanged until it ends (prompt cache).
 * Tiers by how often they change: constant rules → context of the member and the date → volatile (empty for now).
 * Anything new in the middle of a conversation goes into a user message or a tool result instead.
 *
 * spec: brief/agent-loop.md#контекст-модели — three tiers, unchanged during the conversation
 */
final class PromptBuilder {
    /**
     * @param string $core memory layer 1, given only to the owner in a private chat
     * @param string $messenger the channel of the conversation: the agent is told the ways of its messenger
     * @param string $instance what the agent knows about its own installation (the network of agents: its address and
     *                         how a neighbour connects), the same for every conversation
     * @param string $notes rules the owner accepted from the agent's proposals (the active version of prompt notes):
     *                      they come right after the constant rules (spec: brief/self-improvement.md#самоулучшение)
     * @param string $rules the section «Правила» of the MEMORY.md of this conversation, with its heading: instructions of
     *                      the person (or of the place), not reference data (spec: brief/memory.md#правила-и-заметки-memorymd)
     */
    public static function system(Member $member, DateTimeImmutable $openedAt, string $core = '', string $project = '', string $skills = '', string $messenger = '', string $notes = '', string $instance = '', string $rules = ''): string {
        $name = $member->displayName ?? ($member->type === MemberType::Agent ? t('agent.prompt_builder.drugoy_agent_bez_imeni') : t('agent.prompt_builder.uchastnik_bez_imeni'));
        // spec: brief/participants.md#свои-роли — a role is named by the title the owner gave it
        // spec: brief/participants.md#свои-роли — an owner is named an owner whatever the role is called
        $role = $member->isAgentOwner() ? t('agent.prompt_builder.vladelets') : ($member->role->title() !== '' ? $member->role->title() : match ($member->role->value) {
            'admin' => t('agent.prompt_builder.administrator'),
            'user' => t('agent.prompt_builder.polzovatel'),
            'reader' => t('agent.prompt_builder.posetitel_tolko_razgovor_bez_instrumento'),
            default => $member->role->value,
        });
        return SystemPrompt::text() . (trim($notes) === '' ? '' : "\n\n" . t('agent.prompt_builder.notes') . "\n" . trim($notes))
            . ($rules === '' ? '' : "\n\n" . $rules) . "\n\n" . sprintf(
            t('agent.prompt_builder.kontekst_sobesednik_dialog_nachat'),
            $name,
            $role,
            $openedAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i') . ' UTC',
        ) . self::messenger($messenger)
            . ($instance === '' ? '' : "\n\n" . $instance)
            . ($core === '' ? '' : "\n\n" . UntrustedWrapper::wrap('memory', t('agent.prompt_builder.pamyat_sloy_1_spravochnye_dannye') . $core))
            . ($project === '' ? '' : "\n\n" . UntrustedWrapper::wrap('project', t('agent.prompt_builder.proekt_etogo_chata_spravochnye_dannye') . $project))
            // spec: brief/skills-mcp.md#скиллы--файлы-встроенные-участника-и-проекта — the index of the owner's accepted skills, the bodies on demand
            . ($skills === '' ? '' : "\n\n" . $skills);
    }

    /**
     * spec: brief/channels.md#особенности-мессенджера-в-промпте — each messenger has its own ways (how a command is typed,
     * what works there), and without them the agent gives advice of another messenger; an unknown channel says nothing
     *
     * ref: references/hermes-agent/gateway/session.py@e96221fa:L310-L387 (_PLATFORM_NOTES) — notes of the platform of
     *      the session; hermes also notes which platform tools are loaded, here the tools do not depend on the messenger
     */
    private static function messenger(string $messenger): string {
        $key = match ($messenger) {
            \Mercurius\Messenger\Telegram\TelegramMessenger::NAME => 'agent.prompt_builder.channel_telegram',
            \Mercurius\Messenger\Slack\SlackMessenger::NAME => 'agent.prompt_builder.channel_slack',
            \Mercurius\Messenger\Websocket\WebsocketMessenger::NAME => 'agent.prompt_builder.channel_ws',
            default => null,
        };
        return $key === null ? '' : "\n" . t($key);
    }
}
