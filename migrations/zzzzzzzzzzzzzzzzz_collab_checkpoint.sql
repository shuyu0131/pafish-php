ALTER TABLE content_collab ADD COLUMN seed_revision INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '正文快照对应的协作修订号' AFTER revision;
