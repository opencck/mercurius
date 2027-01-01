-- What is kept of a request of the loop beside its tokens: keyed fingerprints of its parts (no text), the place where
-- it stopped repeating the request before, the cause of a prompt cache miss, and its size in characters beside what
-- the loop expected. All empty for the calls of other purposes and for the older ones. No constraints: a value of the
-- observation must never cost the row of the spend.
-- spec: brief/operations.md#наблюдение-запроса-и-причина-промаха-кеша
ALTER TABLE llm_calls
    ADD COLUMN IF NOT EXISTS request_model text,
    ADD COLUMN IF NOT EXISTS effort text,
    ADD COLUMN IF NOT EXISTS request_kind text,
    ADD COLUMN IF NOT EXISTS fp_tools text,
    ADD COLUMN IF NOT EXISTS fp_system text,
    ADD COLUMN IF NOT EXISTS fp_head text,
    ADD COLUMN IF NOT EXISTS fp_all text,
    ADD COLUMN IF NOT EXISTS messages integer,
    ADD COLUMN IF NOT EXISTS head_messages integer,
    ADD COLUMN IF NOT EXISTS diverged_at integer,
    ADD COLUMN IF NOT EXISTS request_diff text,
    ADD COLUMN IF NOT EXISTS cache_miss text,
    ADD COLUMN IF NOT EXISTS idle_ms integer,
    ADD COLUMN IF NOT EXISTS fixed_ascii integer,
    ADD COLUMN IF NOT EXISTS fixed_other integer,
    ADD COLUMN IF NOT EXISTS msg_ascii integer,
    ADD COLUMN IF NOT EXISTS msg_other integer,
    ADD COLUMN IF NOT EXISTS predicted_tokens integer,
    ADD COLUMN IF NOT EXISTS anchored boolean;
