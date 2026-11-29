-- GFH core database, migration 0003: encrypted read-only reader connection per organization.
-- Used by the Super Admin console to read org_contract views as gfh_reader (never writes to org DBs).
-- Stores base64-encoded SecretBox ciphertext encrypted with APP_KEY in .env; NULL until configured.
-- The Migrator wraps this file in a transaction: never put BEGIN or COMMIT in a migration.

ALTER TABLE organizations
  ADD COLUMN reader_connection_encrypted text NULL;
