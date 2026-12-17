-- Known voices: the voiceprint of a person a member named, kept encrypted with the master key of the vault; the sound
-- of the sample is not kept. A voice belongs to the member who named it and goes with them.
-- spec: brief/internet.md#известные-голоса
CREATE TABLE IF NOT EXISTS known_voices (
    id bigserial PRIMARY KEY,
    member_id bigint NOT NULL REFERENCES members (id) ON DELETE CASCADE,
    name text NOT NULL,
    -- the model the print was taken by: prints of another model do not compare
    model text NOT NULL,
    nonce bytea NOT NULL,
    ciphertext bytea NOT NULL,
    -- samples averaged into the print, at most three
    samples smallint NOT NULL DEFAULT 1 CHECK (samples BETWEEN 1 AND 3),
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now()
);

CREATE UNIQUE INDEX IF NOT EXISTS known_voices_member_name ON known_voices (member_id, lower(name));
