-- What a model of the catalog outputs: text, image, speech, video, transcription; an empty list — text, as before the
-- catalog knew. A model that writes no text answers in no conversation; it stands in its media category.
-- spec: brief/models.md#что-выдаёт-модель
ALTER TABLE model_catalog ADD COLUMN output_modalities jsonb NOT NULL DEFAULT '[]'::jsonb;
