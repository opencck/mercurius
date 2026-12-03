-- Вход MCP по HTTP: клиенты OAuth (динамическая регистрация), фразы входа, одноразовые коды и токены. Коды и токены —
-- только sha256; токен несёт участника-агента и отпечаток ключа, которым тот вошёл.
-- spec: brief/network.md#как-устроен-вход-mcp

CREATE TABLE IF NOT EXISTS mcp_clients (
    id text PRIMARY KEY,
    name text NOT NULL DEFAULT '',
    redirect_uris jsonb NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    used_at timestamptz
);

CREATE TABLE IF NOT EXISTS mcp_logins (
    nonce text PRIMARY KEY,
    client_id text NOT NULL REFERENCES mcp_clients (id) ON DELETE CASCADE,
    redirect_uri text NOT NULL,
    state text NOT NULL DEFAULT '',
    code_challenge text NOT NULL,
    resource text NOT NULL,
    fingerprint text,
    expires_at timestamptz NOT NULL
);

CREATE TABLE IF NOT EXISTS mcp_codes (
    hash text PRIMARY KEY,
    client_id text NOT NULL REFERENCES mcp_clients (id) ON DELETE CASCADE,
    principal_id bigint NOT NULL REFERENCES principals (id) ON DELETE CASCADE,
    fingerprint text NOT NULL,
    redirect_uri text NOT NULL,
    code_challenge text NOT NULL,
    resource text NOT NULL,
    expires_at timestamptz NOT NULL
);

CREATE TABLE IF NOT EXISTS mcp_tokens (
    hash text PRIMARY KEY,
    kind text NOT NULL,
    client_id text NOT NULL REFERENCES mcp_clients (id) ON DELETE CASCADE,
    principal_id bigint NOT NULL REFERENCES principals (id) ON DELETE CASCADE,
    fingerprint text NOT NULL,
    resource text NOT NULL,
    expires_at timestamptz NOT NULL
);

CREATE INDEX IF NOT EXISTS mcp_tokens_fingerprint ON mcp_tokens (fingerprint);
