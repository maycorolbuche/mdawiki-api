SET @mdawiki_drop_source_format = (
    SELECT IF(COUNT(*) > 0, 'ALTER TABLE pages DROP COLUMN source_format', 'DO 0')
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'pages'
      AND COLUMN_NAME = 'source_format'
);

PREPARE mdawiki_drop_source_format FROM @mdawiki_drop_source_format;
EXECUTE mdawiki_drop_source_format;
DEALLOCATE PREPARE mdawiki_drop_source_format;
