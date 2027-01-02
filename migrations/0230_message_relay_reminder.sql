-- Every message the agent passes to a person is kept with its number: an answer by quotation finds its question, and a
-- message that waits for no answer is told to the agent once, when the person writes next. The text stays where it was
-- (sent_texts, app_messages).
-- spec: brief/channels.md#напоминание-о-переданном
ALTER TABLE message_relays
    ADD COLUMN message_id text,
    ADD COLUMN expects_reply boolean NOT NULL DEFAULT true,
    ADD COLUMN told_at timestamptz,
    -- asked by an owner of the agent in a run without outside data: telling of it does not mark the run
    ADD COLUMN trusted boolean NOT NULL DEFAULT false;
CREATE INDEX message_relays_untold ON message_relays (messenger, recipient_chat_id, id) WHERE NOT expects_reply AND told_at IS NULL;
CREATE INDEX message_relays_number ON message_relays (messenger, recipient_chat_id, message_id);
