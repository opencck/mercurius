-- The consent of the holder of a machine to the skills of one of its folders. It holds for the folder as the machine
-- named it when asked (print: the key of the machine and the path); a new path asks again.
-- spec: brief/skills-mcp.md#согласие-и-проверка
CREATE TABLE IF NOT EXISTS machine_skill_consents (
    machine_id bigint NOT NULL REFERENCES machines (id) ON DELETE CASCADE,
    folder text NOT NULL,
    print text NOT NULL,
    decision text NOT NULL DEFAULT 'asked',
    decided_by bigint NULL REFERENCES members (id) ON DELETE SET NULL,
    changed_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (machine_id, folder)
);
