-- How many items of a list of lacking grants its card showed: the button of the card gives those and no more. An item
-- that joined the list after the card went waits for a card of its own.
-- spec: brief/scheduler.md#разрешения-задания
ALTER TABLE grant_requests ADD COLUMN IF NOT EXISTS shown integer NOT NULL DEFAULT 0;
