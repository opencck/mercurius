-- How a job runs: its check may be the whole of it, without the model; a run only when the output of the check changed; its
-- own list of tools and the skills that come with its first message.
-- spec: brief/scheduler.md#задание-без-модели
ALTER TABLE jobs
    ADD COLUMN no_model boolean NOT NULL DEFAULT false,
    ADD COLUMN on_change boolean NOT NULL DEFAULT false,
    ADD COLUMN check_hash text,
    -- null — every tool of the policy
    ADD COLUMN tools jsonb,
    ADD COLUMN skills jsonb NOT NULL DEFAULT '[]';
