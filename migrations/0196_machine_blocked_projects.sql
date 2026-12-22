-- The projects whose owners took the folder of a machine away from the project: the client names the numbers of
-- projects itself, the server leaves these folders out.
-- spec: brief/connections.md#список-машин-и-отзыв
ALTER TABLE machines ADD COLUMN IF NOT EXISTS blocked_projects jsonb NOT NULL DEFAULT '[]'::jsonb;
