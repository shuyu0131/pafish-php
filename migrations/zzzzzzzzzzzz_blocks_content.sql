-- 块编辑器与协同基础：正文纯文本派生列、内容版本号、全文索引。
-- 新安装的基线已包含这些结构；Migrator 会跳过已存在的列与索引。
ALTER TABLE posts ADD COLUMN content_text MEDIUMTEXT NULL COMMENT '正文纯文本派生，搜索/摘要/AI 使用；由保存与迁移回填' AFTER content_format;
ALTER TABLE posts ADD COLUMN content_version INT UNSIGNED NOT NULL DEFAULT 1 COMMENT '内容版本号，乐观锁与协同使用' AFTER content_text;
ALTER TABLE pages ADD COLUMN content_text MEDIUMTEXT NULL COMMENT '正文纯文本派生，搜索/摘要/AI 使用；由保存与迁移回填' AFTER content_format;
ALTER TABLE pages ADD COLUMN content_version INT UNSIGNED NOT NULL DEFAULT 1 COMMENT '内容版本号，乐观锁与协同使用' AFTER content_text;
ALTER TABLE posts ADD FULLTEXT INDEX ft_posts_content_text (title, excerpt, content_text) WITH PARSER ngram;
