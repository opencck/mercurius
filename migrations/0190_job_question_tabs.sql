-- The tabs of the browser a question of a job hands to the place of its report: the profile they are in and their
-- names. While the question is open they keep the mark «handed to a person» and the conversation of the place works in
-- them; the mark goes when the question closes.
-- spec: brief/scheduler.md#вопрос-задания
ALTER TABLE job_questions ADD COLUMN IF NOT EXISTS profile text NOT NULL DEFAULT '';
ALTER TABLE job_questions ADD COLUMN IF NOT EXISTS tabs text NOT NULL DEFAULT '';
