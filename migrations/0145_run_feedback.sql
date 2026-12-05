-- Отзыв на ответ агента: кнопки 👍/👎 под ответом в стриме Slack. Один голос участника на запуск, повторное нажатие
-- меняет его. Плохие ответы видны в trace_review для самоулучшения.
-- spec: brief/channels.md#slack-ответ-статус-и-стрим
CREATE TABLE run_feedback (
    run_id bigint NOT NULL REFERENCES runs (id) ON DELETE CASCADE,
    principal_id bigint NOT NULL REFERENCES principals (id) ON DELETE CASCADE,
    up boolean NOT NULL,
    at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (run_id, principal_id)
);

CREATE INDEX run_feedback_by_time ON run_feedback (at);
