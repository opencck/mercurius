-- A background command of a connected machine: null — of the sandbox. The holder is then the holder of the machine.
-- spec: brief/connections.md#фоновая-команда-на-машине
ALTER TABLE background_commands ADD COLUMN machine_id bigint;
