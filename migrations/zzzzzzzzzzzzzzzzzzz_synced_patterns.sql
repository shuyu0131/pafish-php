ALTER TABLE content_patterns ADD COLUMN sync_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL COMMENT '同步引用标识，普通样板为空';
ALTER TABLE content_patterns ADD COLUMN revision INT UNSIGNED NOT NULL DEFAULT 1 COMMENT '样板修订号';
ALTER TABLE content_patterns ADD UNIQUE KEY uq_pattern_sync (sync_key);
