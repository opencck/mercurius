<?php

declare(strict_types=1);

namespace OpenCCK\App\Mcp;

use Closure;
use Mercurius\Messenger\Button;
use Mercurius\Messenger\CallbackHandler;
use Mercurius\Messenger\Messenger;
use Mercurius\Messenger\IncomingCallback;
use Mercurius\Messenger\OutgoingMessage;
use OpenCCK\App\Service\AgentOwnerDirectory;
use OpenCCK\App\Vault\Vault;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\Permission;

use function Mercurius\I18n\t;

/**
 * A new or changed entry of .mcp.json waits: the owners get a card with what it runs and which secrets it gets from
 * which layer, and approve or refuse it. A press decides the entry the card showed: one changed meanwhile has a card
 * of its own. Only a member with the permission mcp decides.
 *
 * spec: brief/skills-mcp.md#как-сделано-секреты-и-карточка-записи — the card of an entry; the approval is the consent to its secrets
 */
final class McpEntryCards implements CallbackHandler {
    public const PREFIX = 'mc';

    /** @param Closure(IncomingCallback): ?Member $presser who pressed, by their account in the channel */
    public function __construct(
        private readonly Messenger $messenger,
        private readonly AgentOwnerDirectory|string $agentOwnerChatId,
        private readonly McpFiles $files,
        private readonly McpSecrets $secrets,
        private readonly Closure $presser,
        /** @var (Closure(string): void)|null a secret reached a layer: the connections that waited for it wake */
        private readonly ?Closure $woken = null,
    ) {}

    public function ask(string $context, McpEntry $entry): void {
        [$text, $buttons] = $this->card($context, $entry);
        $this->messenger->send(new OutgoingMessage(AgentOwnerDirectory::chat($this->agentOwnerChatId), $text, buttons: $buttons));
    }

    /**
     * The text and the buttons of the card. A context other than a personal one that misses a secret gets one more
     * button: whoever presses it gives their own secret of that name to the context.
     *
     * spec: brief/skills-mcp.md#недостающий-секрет-и-кнопка-карточки
     *
     * @return array{string, list<list<Button>>}
     */
    private function card(string $context, McpEntry $entry): array {
        $lines = [];
        $missing = [];
        foreach ($this->secrets->layers($entry, $context) as $name => $layer) {
            $lines[] = sprintf(t('mcp.cards.secret_line'), $name, t('mcp.cards.layer.' . ($layer ?? 'none')));
            if ($layer === null) {
                $missing[] = $name;
            }
        }
        $offers = $missing !== [] && !str_starts_with($context, 'member:');
        $text = sprintf(t('mcp.cards.ask'), $entry->name, $context, $entry->address(), $lines === [] ? t('mcp.cards.no_secrets') : implode("\n", $lines))
            . ($entry->secretsInArgs() ? "\n" . t('mcp.cards.args_warning') : '')
            . ($offers ? "\n" . $this->secrets->hint($missing, $context, null) . ' ' . t('mcp.cards.take_about') : '');
        $tail = sprintf(':%s:%s|%s', self::tag($entry), $context, $entry->name);
        $buttons = [[
            new Button(t('mcp.cards.approve'), self::PREFIX . ':a' . $tail),
            new Button(t('mcp.cards.refuse'), self::PREFIX . ':r' . $tail),
        ]];
        if ($offers) {
            $buttons[] = [new Button(t('mcp.cards.take'), self::PREFIX . ':s' . $tail)];
        }
        return [$text, $buttons];
    }

    /** The presser's own secrets of the names the entry misses go to its context; the card is shown again. */
    private function take(IncomingCallback $callback, string $context, McpEntry $entry, Member $presser): void {
        $taken = [];
        foreach ($this->secrets->layers($entry, $context) as $name => $layer) {
            if ($layer === null && $this->secrets->adopt($name, $context, $presser)) {
                $taken[] = $name;
            }
        }
        if ($taken === []) {
            $this->messenger->answerCallback($callback->callbackId, t('mcp.cards.nothing_to_take'), true);
            return;
        }
        $this->messenger->answerCallback($callback->callbackId, mb_substr(sprintf(t('mcp.cards.taken'), implode(', ', $taken), $context), 0, 180));
        if ($callback->messageId !== null) {
            [$text, $buttons] = $this->card($context, $entry);
            $this->messenger->edit($callback->chatId, $callback->messageId, $text, buttons: $buttons);
        }
        $woken = $this->woken;
        if ($woken !== null) {
            foreach ($taken as $name) {
                $woken($name);
            }
        }
    }

    /** A short mark of the entry the card shows: the button carries it, a press checks it. */
    private static function tag(McpEntry $entry): string {
        return substr($entry->hash(), 0, 12);
    }

    public function handleCallback(IncomingCallback $callback): void {
        if (preg_match('~^mc:([ars]):([0-9a-f]{12}):((?:member|project):\d+|global|owners)\|([a-z0-9_-]{1,24})$~', $callback->data, $m) !== 1) {
            $this->messenger->answerCallback($callback->callbackId, t('mcp.cards.decided'));
            return;
        }
        [, $action, $tag, $context, $name] = $m;
        // a card sent before the global context had its name carries the old word
        $context = $context === \OpenCCK\Domain\Agent\WorkContext::OLD_GLOBAL ? \OpenCCK\Domain\Agent\WorkContext::GLOBAL : $context;
        $presser = ($this->presser)($callback);
        // an entry of the owners' context gets the agent's secrets: an owner of the agent decides on it
        if ($presser === null || !$presser->role->may(Permission::Mcp) || ($context === \OpenCCK\Domain\Agent\WorkContext::GLOBAL && !$presser->isAgentOwner())) {
            $this->messenger->answerCallback($callback->callbackId, t('mcp.cards.no_right'));
            return;
        }
        $entry = $this->files->current($context, $name);
        if ($entry === null || !hash_equals(self::tag($entry), $tag)) {
            $this->messenger->answerCallback($callback->callbackId, t('mcp.cards.decided'));
            return;
        }
        if ($action === 's') {
            $this->take($callback, $context, $entry, $presser);
            return;
        }
        if ($action === 'a') {
            $text = $this->files->approve($context, $name, $presser, $tag);
        } else {
            $this->files->refuse($context, $name, $presser, $entry);
            $text = sprintf(t('mcp.cards.refused'), $name, $context);
        }
        $this->messenger->answerCallback($callback->callbackId, mb_substr($text, 0, 180));
        if ($callback->messageId !== null) {
            $this->messenger->edit($callback->chatId, $callback->messageId, $text);
        }
    }
}
