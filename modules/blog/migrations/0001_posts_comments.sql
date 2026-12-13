-- Blog (D33). Times are Unix timestamps. Posts have no author: they are written by whoever has the
-- blog.dashboard permission, never by basic users.
CREATE TABLE posts (
    id INTEGER PRIMARY KEY,
    slug TEXT NOT NULL UNIQUE,
    title TEXT NOT NULL,
    summary TEXT NOT NULL,
    body TEXT NOT NULL,
    status TEXT NOT NULL CHECK (status IN ('draft', 'published')),
    published_at INTEGER,
    created_at INTEGER NOT NULL,
    updated_at INTEGER NOT NULL
) STRICT;

CREATE INDEX posts_published ON posts (status, published_at);

-- Comments: user_id is set for registered users (they may delete their own comments), NULL for anonymous ones.
-- No email and no IP address are stored. A pending comment waits for moderation.
CREATE TABLE comments (
    id INTEGER PRIMARY KEY,
    post_id INTEGER NOT NULL REFERENCES posts (id) ON DELETE CASCADE,
    user_id INTEGER REFERENCES users (id) ON DELETE SET NULL,
    author_name TEXT NOT NULL,
    body TEXT NOT NULL,
    status TEXT NOT NULL CHECK (status IN ('pending', 'published')),
    created_at INTEGER NOT NULL
) STRICT;

CREATE INDEX comments_post ON comments (post_id, status, created_at);
CREATE INDEX comments_status ON comments (status, created_at);

-- A deleted account keeps its comments, signed "Deleted user" (the foreign key then clears user_id).
CREATE TRIGGER comments_user_deleted BEFORE DELETE ON users
BEGIN
    UPDATE comments SET author_name = 'Deleted user' WHERE user_id = OLD.id;
END;
