-- The place of a step among the messages of its chat: one sequence numbers both, so a step stands above the first
-- message written after it. NULL — a step no feed shows (of a subagent). message_id is not written any more; it goes
-- with a later version.
-- spec: brief/client-app.md#порядок-ленты
ALTER TABLE run_steps ADD COLUMN IF NOT EXISTS pos bigint NULL;

UPDATE run_steps s SET pos = m.id - 1 FROM app_messages m
WHERE s.pos IS NULL AND m.chat_id = s.chat_id AND m.message_id = s.message_id;

-- a step without a message of its own takes its place by time (a message keeps whole seconds); after the last message
-- it stays at the end of the chat; in another messenger there is no order, only not NULL
UPDATE run_steps s SET pos = COALESCE(
    (SELECT min(m.id) - 1 FROM app_messages m WHERE m.chat_id = s.chat_id AND m.at >= date_trunc('second', s.created_at)),
    (SELECT max(m.id) FROM app_messages m WHERE m.chat_id = s.chat_id),
    0
)
WHERE s.pos IS NULL;

ALTER TABLE run_steps ALTER COLUMN pos SET DEFAULT nextval('app_messages_id_seq');

CREATE INDEX IF NOT EXISTS run_steps_order ON run_steps (chat_id, pos, id);
