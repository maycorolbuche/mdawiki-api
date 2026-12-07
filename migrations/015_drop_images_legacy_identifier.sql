SET @mdawiki_drop_legacy_image_identifier = (
    SELECT IF(COUNT(*) > 0, 'ALTER TABLE images DROP COLUMN legacy_identifier', 'DO 0')
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'images'
      AND COLUMN_NAME = 'legacy_identifier'
);

PREPARE mdawiki_drop_legacy_image_identifier FROM @mdawiki_drop_legacy_image_identifier;
EXECUTE mdawiki_drop_legacy_image_identifier;
DEALLOCATE PREPARE mdawiki_drop_legacy_image_identifier;
