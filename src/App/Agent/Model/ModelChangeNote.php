<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Model;

use function Mercurius\I18n\t;

/**
 * The note a conversation gets when its model changes: which model answered before, which answers now, and why. A model
 * does not know which it is; without the note it took the history for its own and named itself the old model (seen
 * live: after the lists changed, the new model said it was the one set a minute before, and could not tell which
 * answers above were whose).
 *
 * spec: brief/agent-loop.md#смена-модели-беседы
 * ref: references/hermes-agent/gateway/slash_commands_model.py@e96221f:L727-L729 — "model changed from … to …, adjust
 *      your self-identification"; hermes prepends it once to the next message, here it stays in the conversation as a
 *      system note, so a later run still sees where the answers of one model end
 */
final class ModelChangeNote {
    public static function text(string $from, string $to, string $why): string {
        return sprintf(t('agent.model_change.note'), $from, $to, $why, $to);
    }
}
