DROP TABLE IF EXISTS comments;

CREATE TABLE page_comments (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    page_id BIGINT UNSIGNED NULL,
    page_title VARCHAR(250) NOT NULL,
    user_id INT NULL,
    author_name VARCHAR(150) NOT NULL,
    parent_id BIGINT UNSIGNED NULL,
    thread_id BIGINT UNSIGNED NULL,
    body TEXT NOT NULL,
    history JSON NULL,
    created_at DATETIME NOT NULL,
    edited_at DATETIME NULL,
    deleted_at DATETIME NULL,
    KEY comments_page_threads (page_id, thread_id, id),
    KEY comments_thread_replies (thread_id, deleted_at, id),
    KEY comments_parent_visible (parent_id, deleted_at),
    KEY comments_author_date (user_id, created_at),
    CONSTRAINT comments_page_fk FOREIGN KEY (page_id) REFERENCES pages (id) ON DELETE
    SET
        NULL,
        CONSTRAINT comments_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE
    SET
        NULL,
        CONSTRAINT comments_parent_fk FOREIGN KEY (parent_id) REFERENCES page_comments (id),
        CONSTRAINT comments_thread_fk FOREIGN KEY (thread_id) REFERENCES page_comments (id)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;