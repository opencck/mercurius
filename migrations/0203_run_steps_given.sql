-- The steps that gave work to subagents, for the panel of subagents: a few among all the steps of a week.
-- spec: brief/client-app.md#задания-и-службы-в-приложении
CREATE INDEX IF NOT EXISTS run_steps_given ON run_steps (created_at) WHERE info->>'kind' = 'delegate';
