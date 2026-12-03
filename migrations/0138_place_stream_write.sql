-- Право записи у потока места: агент сети пишет и спрашивает в месте, пока право не снято. По умолчанию — включено,
-- и у потоков, выданных раньше: владелец может выдать поток только для чтения или снять право.
-- spec: brief/network.md#сообщения-агента-в-места

ALTER TABLE place_streams ADD COLUMN IF NOT EXISTS write boolean NOT NULL DEFAULT true;
