-- Where the talk of a place ends for the collectors of facts: what was said before a fact of this scope was forgotten is
-- not read for new facts again.
-- spec: brief/memory.md#забывание
CREATE TABLE memory_forget_marks (
    scope text PRIMARY KEY,
    message_id bigint NOT NULL,
    at timestamptz NOT NULL DEFAULT now()
);
