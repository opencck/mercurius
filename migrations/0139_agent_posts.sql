-- Сообщения и вопросы агентов сети в местах: по номеру сообщения повтор получает тот же ответ, а не второе сообщение
-- в чате. Вопрос помнит свою задачу A2A.
-- spec: brief/network.md#сообщения-агента-в-места

CREATE TABLE IF NOT EXISTS agent_posts (
    id bigserial PRIMARY KEY,
    principal_id bigint NOT NULL REFERENCES principals (id) ON DELETE CASCADE,
    message_id text NOT NULL,
    kind text NOT NULL,
    place text NOT NULL DEFAULT '',
    task_id text,
    created_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (principal_id, message_id)
);
