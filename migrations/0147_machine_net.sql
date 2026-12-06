-- Сеть через машину: направления, которые хозяин машины открыл для контекста (личного или проекта), и учётные данные
-- двери SOCKS5 — маршрут для MCP или один проброс. Пароль двери хранится только хешем.
-- spec: brief/connections.md#сеть-через-машину
CREATE TABLE machine_directions (
    id bigserial PRIMARY KEY,
    machine_id bigint NOT NULL REFERENCES machines (id) ON DELETE CASCADE,
    -- member:<id> или project:<id>: направление открыто для учётных данных этого контекста
    context text NOT NULL,
    host text NOT NULL,
    port integer NOT NULL CHECK (port BETWEEN 1 AND 65535),
    opened_by bigint REFERENCES principals (id) ON DELETE SET NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (machine_id, context, host, port)
);

CREATE TABLE machine_doors (
    id bigserial PRIMARY KEY,
    hash text NOT NULL UNIQUE,
    principal_id bigint NOT NULL REFERENCES principals (id) ON DELETE CASCADE,
    context text NOT NULL,
    machine_id bigint NOT NULL REFERENCES machines (id) ON DELETE CASCADE,
    kind text NOT NULL CHECK (kind IN ('route', 'forward')),
    -- у проброса — одно направление; у маршрута пусто: любое открытое направление контекста
    host text,
    port integer,
    -- имя секрета маршрута или сокета проброса — для списка и закрытия
    label text NOT NULL DEFAULT '',
    created_at timestamptz NOT NULL DEFAULT now(),
    expires_at timestamptz,
    revoked_at timestamptz
);

CREATE INDEX machine_doors_live ON machine_doors (principal_id, kind) WHERE revoked_at IS NULL;
