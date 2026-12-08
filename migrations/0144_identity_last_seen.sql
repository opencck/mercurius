-- Когда человек последний раз писал с учётной записи: в мессенджер, откуда он писал последним, ему и пишут.
-- spec: brief/channels.md#домашний-мессенджер
ALTER TABLE channel_identities ADD COLUMN last_seen_at timestamptz;
