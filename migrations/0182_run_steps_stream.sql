-- An answer finds the steps of its run by the stream they were told in; without this every answer read all the steps its
-- chat ever had.
-- spec: brief/client-app.md#подробности-шага
CREATE INDEX IF NOT EXISTS run_steps_stream ON run_steps (chat_id, stream_id) WHERE message_id IS NULL;
