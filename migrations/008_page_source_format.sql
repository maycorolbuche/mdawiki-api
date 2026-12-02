ALTER TABLE pages
    ADD COLUMN source_format VARCHAR(8) NOT NULL DEFAULT 'wiki' AFTER source;

ALTER TABLE page_revisions
    ADD COLUMN source_format VARCHAR(8) NOT NULL DEFAULT 'wiki' AFTER source;

CREATE TABLE page_markdown_backups (
    page_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    wiki_source LONGTEXT NULL,
    markdown_hash CHAR(64) NOT NULL,
    converted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT page_markdown_backups_page_fk FOREIGN KEY (page_id) REFERENCES pages(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
