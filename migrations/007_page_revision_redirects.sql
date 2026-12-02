ALTER TABLE page_revisions ADD COLUMN redirect_target_id BIGINT UNSIGNED DEFAULT NULL AFTER templates;
