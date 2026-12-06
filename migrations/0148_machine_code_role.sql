-- spec: brief/connections.md#вход-клиента-без-мессенджеров — a code says which device it registers: a machine or a
-- desktop client (role "chat"); one kind of code never lets the other kind in
ALTER TABLE machine_codes ADD COLUMN IF NOT EXISTS role TEXT NOT NULL DEFAULT 'machine';
ALTER TABLE machine_codes DROP CONSTRAINT IF EXISTS machine_codes_role_check;
ALTER TABLE machine_codes ADD CONSTRAINT machine_codes_role_check CHECK (role IN ('machine', 'chat'));
