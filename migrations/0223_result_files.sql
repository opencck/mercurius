-- The files long results of tools are kept in: whose they are, by the hash of what is in them, and where outside data in them
-- came from. The mark is here and not in the file: a file of the sandbox can be changed by any command.
-- spec: brief/agent-loop.md#файлы-результатов
CREATE TABLE result_files (
    id bigserial PRIMARY KEY,
    holder bigint NOT NULL REFERENCES members (id) ON DELETE CASCADE,
    sha256 text NOT NULL,
    bytes bigint NOT NULL,
    -- the source in the frame of outside data around the text; null — no frame
    frame text,
    -- the source the run that reads it is marked by; null — the agent's own output
    outside text,
    kept_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (holder, sha256)
);
CREATE INDEX result_files_kept ON result_files (kept_at);
