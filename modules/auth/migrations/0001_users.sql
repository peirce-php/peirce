-- Users (D23, D28). Times are Unix timestamps, like the core tables.
-- role: one role per user, checked with auth_can(); the registration gives AUTH_DEFAULT_ROLE ('user'), NULL grants nothing.
-- disabled_at: a disabled account cannot log in or set a password.
CREATE TABLE users (
    id INTEGER PRIMARY KEY,
    email TEXT NOT NULL UNIQUE COLLATE NOCASE,
    password_hash TEXT NOT NULL,
    role TEXT,
    disabled_at INTEGER,
    created_at INTEGER NOT NULL,
    updated_at INTEGER NOT NULL
) STRICT;

-- Single-use links to set a password (D28): registration and password reset alike.
-- id is the SHA-256 of the token sent by email, never the token itself. The email may not have an account yet.
CREATE TABLE auth_tokens (
    id TEXT PRIMARY KEY,
    email TEXT NOT NULL COLLATE NOCASE,
    expires_at INTEGER NOT NULL
) STRICT;

CREATE INDEX auth_tokens_email ON auth_tokens (email);
CREATE INDEX auth_tokens_expires_at ON auth_tokens (expires_at);
