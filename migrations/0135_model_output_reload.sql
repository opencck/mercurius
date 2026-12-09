-- The catalog of OpenRouter loaded before 0134 has only the models that write text and no outputs: it is marked old,
-- so the module of the catalog loads it at the start with every output, not a day later.
-- spec: brief/models.md#что-выдаёт-модель

UPDATE model_catalog SET fetched_at = fetched_at - interval '2 days' WHERE provider = 'openrouter';
