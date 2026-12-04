-- Связь учётных записей одного участника в разных мессенджерах: одноразовые коды (только хеш, один действующий на
-- участника), попытки ввода (5 в час с одной учётной записи), связи, ждущие карточки владельца, и журнал связей,
-- слияний и отвязок.
-- spec: brief/participants.md#связь-учётных-записей

CREATE TABLE IF NOT EXISTS link_codes (
    principal_id bigint PRIMARY KEY REFERENCES principals (id) ON DELETE CASCADE,
    code_hash text NOT NULL UNIQUE,
    created_at timestamptz NOT NULL DEFAULT now(),
    expires_at timestamptz NOT NULL
);

CREATE TABLE IF NOT EXISTS link_attempts (
    id bigserial PRIMARY KEY,
    channel text NOT NULL,
    external_id text NOT NULL,
    at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS link_attempts_who ON link_attempts (channel, external_id, at);

CREATE TABLE IF NOT EXISTS link_pending (
    id bigserial PRIMARY KEY,
    principal_id bigint NOT NULL REFERENCES principals (id) ON DELETE CASCADE,
    channel text NOT NULL,
    external_id text NOT NULL,
    display_name text,
    created_at timestamptz NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS account_links (
    id bigserial PRIMARY KEY,
    principal_id bigint REFERENCES principals (id) ON DELETE SET NULL,
    action text NOT NULL CHECK (action IN ('link', 'merge', 'unlink')),
    channel text NOT NULL,
    external_id text NOT NULL,
    merged_from bigint,
    details jsonb NOT NULL DEFAULT '{}',
    at timestamptz NOT NULL DEFAULT now()
);
