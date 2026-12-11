-- The last call of the agent's loop in a conversation, for the header of a chat in the client app: how much of the
-- context the conversation took. Without the index the lookup walks the calls of every conversation.
-- spec: brief/client-app.md#сведения-для-шапки-чата
CREATE INDEX IF NOT EXISTS llm_calls_agent_by_conversation ON llm_calls (conversation_id, id DESC)
    WHERE purpose = 'agent' AND conversation_id IS NOT NULL;
