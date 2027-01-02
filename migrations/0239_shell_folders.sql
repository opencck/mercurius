-- The folder the last command of a conversation ended in: the next one starts there. A table and not the memory of the
-- process: a folder lost by a restart without a word would take the next command elsewhere.
-- spec: brief/connections.md#текущий-каталог-оболочки
CREATE TABLE shell_folders (
    conversation_id bigint NOT NULL REFERENCES conversations (id) ON DELETE CASCADE,
    -- who calls: another member of the same conversation has a folder of their own
    member_id bigint NOT NULL REFERENCES members (id) ON DELETE CASCADE,
    -- sandbox | machine:N
    target text NOT NULL,
    -- whose sandbox folder or machine it is
    holder bigint NOT NULL,
    shell text NOT NULL,
    folder text NOT NULL,
    -- the default folder when it was kept: another one now resets the kept
    base text NOT NULL,
    updated_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (conversation_id, member_id, target, holder, shell)
);
CREATE INDEX shell_folders_updated_at ON shell_folders (updated_at);
