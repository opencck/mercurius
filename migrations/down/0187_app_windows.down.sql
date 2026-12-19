DELETE FROM app_layouts WHERE window_key <> 'main';
ALTER TABLE app_layouts DROP CONSTRAINT IF EXISTS app_layouts_pkey;
ALTER TABLE app_layouts DROP COLUMN IF EXISTS window_key;
ALTER TABLE app_layouts ADD PRIMARY KEY (member_id, project_key);
DROP TABLE IF EXISTS app_windows;
