-- Rate limiting (D25): one fixed-window counter per key. id is the SHA-256 of the key, so no email or IP is stored.
CREATE TABLE rate_limits (
    id TEXT PRIMARY KEY,
    hits INTEGER NOT NULL,
    reset_at INTEGER NOT NULL
) STRICT;

CREATE INDEX rate_limits_reset_at ON rate_limits (reset_at);
