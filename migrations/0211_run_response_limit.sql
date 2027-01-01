-- The response limit a cut answer raised for the rest of its run: a run that goes on after a card or a restart does not
-- hit the lower one again. NULL - never raised.
-- spec: brief/agent-loop.md#обрыв-ответа-по-пределу
ALTER TABLE runs ADD COLUMN IF NOT EXISTS response_limit integer;
