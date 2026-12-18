-- The PIN columns verify_wallet.php reads and writes.
--
-- backend/public/api/v1/mno/verify_wallet.php checks a wallet's PIN against users.pin_hash,
-- counts wrong tries in users.pin_failed_attempts and locks the PIN until
-- users.pin_locked_until. The users table in scema.sql has only the plain pin column, so a
-- verify failed on a fresh database. This adds the three columns; the pin column stays.
--
-- Apply by hand:
--     psql "$DATABASE_URL" -v ON_ERROR_STOP=1 -f database/migrations/2026_12_07_user_pin_columns.sql
--
-- Idempotent, safe to re-run.

BEGIN;

ALTER TABLE users ADD COLUMN IF NOT EXISTS pin_hash             TEXT;
ALTER TABLE users ADD COLUMN IF NOT EXISTS pin_failed_attempts  INTEGER DEFAULT 0;
ALTER TABLE users ADD COLUMN IF NOT EXISTS pin_locked_until     TIMESTAMP;

COMMIT;
