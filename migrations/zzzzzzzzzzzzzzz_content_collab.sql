CREATE TABLE IF NOT EXISTS content_collab (
  subject_type VARCHAR(8) NOT NULL COMMENT '内容类型：post 或 page',
  subject_id BIGINT UNSIGNED NOT NULL COMMENT '内容 ID',
  base_version BIGINT UNSIGNED NOT NULL COMMENT '协作开始时的内容版本',
  room CHAR(24) NOT NULL COMMENT '协作房间标识',
  seed MEDIUMTEXT NOT NULL COMMENT '协作正文快照',
  revision INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '当前协作修订号',
  changes MEDIUMTEXT NOT NULL COMMENT '快照之后的增量变更',
  peers TEXT NOT NULL COMMENT '在线成员与光标状态',
  expires_at DATETIME NOT NULL COMMENT '协作房间过期时间',
  PRIMARY KEY (subject_type, subject_id),
  KEY idx_collab_expiry (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='实时协作正文与房间状态';
