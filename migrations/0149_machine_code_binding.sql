-- spec: brief/connections.md#вход-клиента-без-мессенджеров — where a code came from (the server command or the Mini App
-- of the participant) and, when it was issued for one device key, which: such a code lets in only that key
ALTER TABLE machine_codes ADD COLUMN IF NOT EXISTS source TEXT NOT NULL DEFAULT 'server';
ALTER TABLE machine_codes ADD COLUMN IF NOT EXISTS fingerprint TEXT;
ALTER TABLE machine_codes DROP CONSTRAINT IF EXISTS machine_codes_source_check;
ALTER TABLE machine_codes ADD CONSTRAINT machine_codes_source_check CHECK (source IN ('server', 'chat', 'miniapp'));
