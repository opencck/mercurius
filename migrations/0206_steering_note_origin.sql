-- A message added to a running run keeps whose words it is and where its outside data came from: what is left of it
-- starts the next run with the author's rights and with the mark. A row written before has no author: outside data.
-- spec: brief/agent-loop.md#запуск-и-цикл
ALTER TABLE steering_notes
    ADD COLUMN IF NOT EXISTS kind text NOT NULL DEFAULT 'outside' CHECK (kind IN ('member', 'outside', 'system')),
    ADD COLUMN IF NOT EXISTS author_member_id bigint REFERENCES members (id) ON DELETE SET NULL,
    ADD COLUMN IF NOT EXISTS outside_source text,
    ADD COLUMN IF NOT EXISTS own_text text;
-- Who joined a run and narrowed its rights (0 — someone who is no member): kept through an approval and a restart.
-- spec: brief/channels.md#права-запуска-в-группе
ALTER TABLE runs ADD COLUMN IF NOT EXISTS narrowed_by jsonb NOT NULL DEFAULT '[]';
-- Outside data that came to a conversation between its runs: the next run is marked with it.
-- spec: brief/agent-loop.md#запуск-начатый-внешними-данными
ALTER TABLE conversations ADD COLUMN IF NOT EXISTS pending_outside text;
