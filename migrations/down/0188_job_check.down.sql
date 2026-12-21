DROP INDEX IF EXISTS jobs_message_place;
ALTER TABLE jobs DROP COLUMN IF EXISTS message_filter;
ALTER TABLE jobs DROP COLUMN IF EXISTS token_budget;
ALTER TABLE jobs DROP COLUMN IF EXISTS check_command;
