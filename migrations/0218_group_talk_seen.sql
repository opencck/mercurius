-- The talk of a group is shown to a conversation once: up to which line it was shown, and which lines are turns of a
-- conversation already (the thread of that conversation; NULL - nobody asked the agent with it).
-- spec: brief/channels.md#разговор-группы
ALTER TABLE conversations ADD COLUMN IF NOT EXISTS talk_seen bigint NOT NULL DEFAULT 0;
ALTER TABLE group_talk ADD COLUMN IF NOT EXISTS turn_thread text;
UPDATE group_talk SET turn_thread = thread_id WHERE delivered AND turn_thread IS NULL;
