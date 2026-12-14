-- Second factor (D45), chosen by each user among the ones AUTH_SECOND_FACTORS offers.
-- second_factor: NULL (password only), 'totp' (an authenticator app) or 'email' (a code sent by email).
-- totp_secret: the base32 key shared with the app; totp_last_step: the last 30-second step accepted, so a code
-- works only once.
ALTER TABLE users ADD COLUMN second_factor TEXT CHECK (second_factor IN ('totp', 'email'));
ALTER TABLE users ADD COLUMN totp_secret TEXT;
ALTER TABLE users ADD COLUMN totp_last_step INTEGER;

-- Single-use recovery codes of an authenticator app, for a lost phone. id is the SHA-256 of the code
-- (120 random bits: a plain hash is enough, ASVS 6.5.2).
CREATE TABLE auth_recovery_codes (
    id TEXT PRIMARY KEY,
    user_id INTEGER NOT NULL REFERENCES users (id) ON DELETE CASCADE
) STRICT;

CREATE INDEX auth_recovery_codes_user_id ON auth_recovery_codes (user_id);
