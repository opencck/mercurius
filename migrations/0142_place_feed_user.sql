-- Кто написал запись ленты места: номер участника в мессенджере или агент сети (agent-<номер>). Агенту, читающему
-- ленту, номер мессенджера не отдаётся — из него получается постоянный знак участника.
-- spec: brief/network.md#кто-пишет-в-ленте

ALTER TABLE place_feed ADD COLUMN IF NOT EXISTS user_id text NOT NULL DEFAULT '';
