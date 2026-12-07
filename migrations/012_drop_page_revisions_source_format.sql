SET @mdawiki_drop_revision_source_format = (
    SELECT IF(COUNT(*) > 0, 'ALTER TABLE page_revisions DROP COLUMN source_format', 'DO 0')
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'page_revisions'
      AND COLUMN_NAME = 'source_format'
);

PREPARE mdawiki_drop_revision_source_format FROM @mdawiki_drop_revision_source_format;
EXECUTE mdawiki_drop_revision_source_format;
DEALLOCATE PREPARE mdawiki_drop_revision_source_format;
