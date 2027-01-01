-- The message a compaction puts in place of the early part of a conversation, as it was first sent: built anew at each
-- request it followed the todo list and the model, and the start of the request changed with them.
-- spec: brief/agent-loop.md#готовое-сообщение-резюме
ALTER TABLE conversations ADD COLUMN IF NOT EXISTS summary_message text;
