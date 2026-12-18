-- The model chosen for a chat in a category other than text (vision, speech, voice, image, video, film): a call of the
-- category made for this chat tries it first. No row — the category goes by its list ("auto"). The text model of a
-- chat stays in chat_models.
-- spec: brief/models.md#модель-чата-по-категориям
CREATE TABLE IF NOT EXISTS chat_category_models (
    messenger text NOT NULL,
    chat_id text NOT NULL,
    thread_id text NOT NULL DEFAULT '',
    category text NOT NULL,
    model text NOT NULL,
    set_by bigint REFERENCES members (id) ON DELETE SET NULL,
    updated_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (messenger, chat_id, thread_id, category)
);
