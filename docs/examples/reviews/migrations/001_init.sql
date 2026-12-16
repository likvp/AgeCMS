CREATE TABLE mod_reviews_items (
    id INTEGER PRIMARY KEY,
    author TEXT NOT NULL,
    body TEXT NOT NULL,
    approved INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL
);
CREATE INDEX mod_reviews_items_list ON mod_reviews_items (approved, id);
