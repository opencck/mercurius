-- What a message of the history is for the model and which blocks the application put after the words of the person;
-- NULL — a message written before, read by its text.
-- spec: brief/agent-loop.md#вид-сообщения-для-модели
ALTER TABLE messages ADD COLUMN IF NOT EXISTS view jsonb;
