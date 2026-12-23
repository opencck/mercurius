-- A card nobody answered in the client app is repeated once in the messenger of the one who decides: when, what it says
-- (masked as the card is; buttons as [[[text, data], ...], ...], null — the action was too long for a card) and the
-- messages sent, [[chat, message], ...].
-- spec: brief/agent-loop.md#напоминание-о-карточке
ALTER TABLE approvals ADD COLUMN IF NOT EXISTS remind_at timestamptz;
ALTER TABLE approvals ADD COLUMN IF NOT EXISTS reminder jsonb;
ALTER TABLE approvals ADD COLUMN IF NOT EXISTS reminders jsonb NOT NULL DEFAULT '[]';
CREATE INDEX IF NOT EXISTS approvals_remind_at ON approvals (remind_at) WHERE remind_at IS NOT NULL;
