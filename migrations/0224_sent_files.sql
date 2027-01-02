-- Where a file the agent sent to a chat lies: a reply to it gives the agent its path, not one more copy.
-- spec: brief/internet.md#приём
CREATE TABLE sent_files (
    chat_id text NOT NULL,
    message_id text NOT NULL,
    holder bigint NOT NULL,
    path text NOT NULL,
    size bigint NOT NULL,
    modified bigint NOT NULL,
    sent_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (chat_id, message_id)
);
CREATE INDEX sent_files_sent ON sent_files (sent_at);
