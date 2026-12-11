-- The folders a connect client names at every handshake: its working folder and the project folders the person chose
-- on the machine (project id → path). Words of the machine, for showing and for the default folder of commands and
-- files; what is allowed, the client decides.
-- spec: brief/connections.md#рабочий-каталог-машины
ALTER TABLE machines ADD COLUMN IF NOT EXISTS dir text NULL;
ALTER TABLE machines ADD COLUMN IF NOT EXISTS project_dirs jsonb NOT NULL DEFAULT '{}'::jsonb;
