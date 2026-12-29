-- 内容修订历史（文章/页面的改前快照；保留最近若干份，供恢复与对比）。
CREATE TABLE IF NOT EXISTS content_revisions (
  id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '记录主键',
  subject_type   VARCHAR(16)     NOT NULL COMMENT '内容类型：post 或 page',
  subject_id     BIGINT UNSIGNED NOT NULL COMMENT '内容 ID',
  title          VARCHAR(255)    NOT NULL DEFAULT '' COMMENT '保存时的标题',
  content        MEDIUMTEXT      NOT NULL COMMENT '保存时的正文原文',
  content_format VARCHAR(16)     NOT NULL DEFAULT 'markdown' COMMENT '保存时的正文格式：markdown/html/blocks',
  content_text   MEDIUMTEXT      NULL COMMENT '保存时的正文纯文本派生',
  author_id      BIGINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '修改人用户 ID，0 表示系统或迁移',
  source         VARCHAR(16)     NOT NULL DEFAULT 'save' COMMENT '来源：save|import|restore|ai|collab',
  summary        VARCHAR(255)    NOT NULL DEFAULT '' COMMENT '修订说明',
  created_at     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '记录时间',
  PRIMARY KEY (id),
  KEY idx_content_revisions_subject (subject_type, subject_id, id),
  KEY idx_content_revisions_created (created_at)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT='文章与页面正文的历史修订快照';

-- 内容编辑占用租约（自动保存与冲突提示；过期视为空闲）。
CREATE TABLE IF NOT EXISTS content_locks (
  subject_type VARCHAR(16)     NOT NULL COMMENT '内容类型：post 或 page',
  subject_id   BIGINT UNSIGNED NOT NULL COMMENT '内容 ID',
  user_id      BIGINT UNSIGNED NOT NULL COMMENT '占用编辑的用户 ID',
  user_name    VARCHAR(100)    NOT NULL DEFAULT '' COMMENT '占用者显示名',
  token        CHAR(64)        NOT NULL COMMENT '本次编辑会话令牌',
  expires_at   DATETIME        NOT NULL COMMENT '租约到期时间',
  updated_at   DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '最近心跳时间',
  PRIMARY KEY (subject_type, subject_id),
  KEY idx_content_locks_expires (expires_at)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT='文章与页面编辑占用租约';
