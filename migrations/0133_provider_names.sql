-- The names of the providers as other agents name them: "openai" is the OpenAI API by a key (it was "openai" through
-- Chat Completions and "codex" through the Responses API — now one provider on the Responses API), "codex" is the
-- ChatGPT subscription (it was "chatgpt"). The word "codex" changes its meaning, so the order matters: first
-- codex: → openai:, then chatgpt: → codex:.
-- spec: brief/models.md#имена-провайдеров

-- full names "provider:model", alone or in comma lists (settings)
UPDATE conversations SET model = regexp_replace(model, '(^|[,;[:space:]])codex:', '\1openai:', 'g') WHERE model ~ '(^|[,;[:space:]])codex:';
UPDATE conversations SET model = regexp_replace(model, '(^|[,;[:space:]])chatgpt:', '\1codex:', 'g') WHERE model ~ '(^|[,;[:space:]])chatgpt:';
UPDATE runs SET model = regexp_replace(model, '^codex:', 'openai:') WHERE model LIKE 'codex:%';
UPDATE runs SET model = regexp_replace(model, '^chatgpt:', 'codex:') WHERE model LIKE 'chatgpt:%';
UPDATE runs SET fallback_model = regexp_replace(fallback_model, '^codex:', 'openai:') WHERE fallback_model LIKE 'codex:%';
UPDATE runs SET fallback_model = regexp_replace(fallback_model, '^chatgpt:', 'codex:') WHERE fallback_model LIKE 'chatgpt:%';
UPDATE llm_calls SET model = regexp_replace(model, '^codex:', 'openai:') WHERE model LIKE 'codex:%';
UPDATE llm_calls SET model = regexp_replace(model, '^chatgpt:', 'codex:') WHERE model LIKE 'chatgpt:%';
UPDATE routing_decisions SET model = regexp_replace(model, '^codex:', 'openai:') WHERE model LIKE 'codex:%';
UPDATE routing_decisions SET model = regexp_replace(model, '^chatgpt:', 'codex:') WHERE model LIKE 'chatgpt:%';
UPDATE experiences SET model = regexp_replace(model, '^codex:', 'openai:') WHERE model LIKE 'codex:%';
UPDATE experiences SET model = regexp_replace(model, '^chatgpt:', 'codex:') WHERE model LIKE 'chatgpt:%';
UPDATE experiences SET first_model = regexp_replace(first_model, '^codex:', 'openai:') WHERE first_model LIKE 'codex:%';
UPDATE experiences SET first_model = regexp_replace(first_model, '^chatgpt:', 'codex:') WHERE first_model LIKE 'chatgpt:%';
UPDATE media_prefs SET model = regexp_replace(model, '^codex:', 'openai:') WHERE model LIKE 'codex:%';
UPDATE media_prefs SET model = regexp_replace(model, '^chatgpt:', 'codex:') WHERE model LIKE 'chatgpt:%';
UPDATE eval_scores SET model = regexp_replace(model, '^codex:', 'openai:') WHERE model LIKE 'codex:%';
UPDATE eval_scores SET model = regexp_replace(model, '^chatgpt:', 'codex:') WHERE model LIKE 'chatgpt:%';
UPDATE settings SET value = regexp_replace(value, '(^|[,;[:space:]])codex:', '\1openai:', 'g') WHERE value ~ '(^|[,;[:space:]])codex:';
UPDATE settings SET value = regexp_replace(value, '(^|[,;[:space:]])chatgpt:', '\1codex:', 'g') WHERE value ~ '(^|[,;[:space:]])chatgpt:';

-- the provider in a column of its own
UPDATE model_roles SET provider = 'openai' WHERE provider = 'codex';
UPDATE model_roles SET provider = 'codex' WHERE provider = 'chatgpt';
UPDATE model_role_history SET provider = 'openai' WHERE provider = 'codex';
UPDATE model_role_history SET provider = 'codex' WHERE provider = 'chatgpt';

-- the catalog of the Responses models is read again under "openai"; the subscription keeps its rows
DELETE FROM model_catalog WHERE provider = 'codex';
UPDATE model_catalog SET provider = 'codex' WHERE provider = 'chatgpt';
