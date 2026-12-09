-- Where commands run, as the glossary names it: a device is a machine or a chat client — its type, not a role. One
-- migration in a transaction; the reverse one lies in migrations/down/ and is not run by itself. The field role of the
-- device protocol stays: the other side knows it.
-- spec: brief/glossary.md#где-исполняются-команды-в8
ALTER TABLE machines RENAME COLUMN role TO type;
ALTER TABLE enroll_codes RENAME COLUMN role TO type;
ALTER TABLE machines RENAME CONSTRAINT machines_role_check TO machines_type_check;
ALTER TABLE enroll_codes RENAME CONSTRAINT enroll_codes_role_check TO enroll_codes_type_check;
