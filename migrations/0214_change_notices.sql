-- What a conversation was told of the machines and the skills of a member: the next message tells only the difference,
-- also after a restart. Names and prints only, no text of a conversation.
-- spec: brief/agent-loop.md#объявления-изменений
CREATE TABLE IF NOT EXISTS change_notices (
    conversation_id bigint NOT NULL REFERENCES conversations (id) ON DELETE CASCADE,
    member_id bigint NOT NULL REFERENCES members (id) ON DELETE CASCADE,
    kind text NOT NULL,
    told jsonb NOT NULL,
    message_id bigint NOT NULL,
    updated_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (conversation_id, member_id, kind)
);
