-- Existing shared staging version 28 already has this column. Use only in a
-- separately reviewed isolated registry where PRAGMA table_info proves absent.
-- Does not create permissions or modify any existing grant.
ALTER TABLE central_site_grants ADD COLUMN manual_write_binding_epoch TEXT;
