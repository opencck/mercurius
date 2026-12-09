-- The reverse of 0162_device_type.sql: run by hand (psql -f) together with the code before it, after bin/backup.sh.
-- Not applied by the migrator: it reads only the .sql files of migrations/ itself.
BEGIN;
ALTER TABLE enroll_codes RENAME CONSTRAINT enroll_codes_type_check TO enroll_codes_role_check;
ALTER TABLE machines RENAME CONSTRAINT machines_type_check TO machines_role_check;
ALTER TABLE enroll_codes RENAME COLUMN type TO role;
ALTER TABLE machines RENAME COLUMN type TO role;
DELETE FROM schema_migrations WHERE version = 162;
COMMIT;
