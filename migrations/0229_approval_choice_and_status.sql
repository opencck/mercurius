-- The status message of the run that waits for a decision, so the run goes on in it after a restart too; and which of the
-- ways to allow was pressed, when a card offers a choice of its own.
-- spec: brief/agent-loop.md#приостановленный-вызов-и-исход
ALTER TABLE approvals
    ADD COLUMN status_message_id text,
    ADD COLUMN choice text;
