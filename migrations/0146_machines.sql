-- Машины участников: компьютеры и серверы с клиентом mercurius-connect, известные по ключу P-256. Машина живёт в
-- контексте, где её подключили: личный (project_id пуст) или проект. Коды подключения хранятся только хешем.
-- spec: brief/connections.md#регистрация-машины
CREATE TABLE machines (
    id bigserial PRIMARY KEY,
    principal_id bigint NOT NULL REFERENCES principals (id) ON DELETE CASCADE,
    project_id bigint REFERENCES projects (id) ON DELETE CASCADE,
    name text NOT NULL,
    role text NOT NULL CHECK (role IN ('machine', 'chat')),
    fingerprint text NOT NULL UNIQUE,
    public_key text NOT NULL,
    -- что машина сказала о себе: текст машины, показывается как данные
    info jsonb NOT NULL DEFAULT '{}',
    capabilities jsonb NOT NULL DEFAULT '[]',
    status text NOT NULL CHECK (status IN ('pending', 'active', 'revoked')),
    chat_id text NOT NULL,
    thread_id text,
    client text NOT NULL DEFAULT '',
    created_at timestamptz NOT NULL DEFAULT now(),
    decided_by bigint REFERENCES principals (id) ON DELETE SET NULL,
    decided_at timestamptz,
    last_seen_at timestamptz
);

CREATE INDEX machines_context ON machines (principal_id, project_id) WHERE status <> 'revoked';

CREATE TABLE machine_codes (
    id bigserial PRIMARY KEY,
    hash text NOT NULL UNIQUE,
    principal_id bigint NOT NULL REFERENCES principals (id) ON DELETE CASCADE,
    project_id bigint REFERENCES projects (id) ON DELETE CASCADE,
    chat_id text NOT NULL,
    thread_id text,
    created_at timestamptz NOT NULL DEFAULT now(),
    expires_at timestamptz NOT NULL,
    used_at timestamptz
);

CREATE INDEX machine_codes_live ON machine_codes (principal_id) WHERE used_at IS NULL;
