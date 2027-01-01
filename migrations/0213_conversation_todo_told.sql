-- Whether the conversation was last told of an open todo list: when the list closes, this is said once.
-- spec: brief/agent-loop.md#список-дел-беседы
ALTER TABLE conversations ADD COLUMN IF NOT EXISTS todo_told boolean NOT NULL DEFAULT false;
