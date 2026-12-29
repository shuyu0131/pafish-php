CREATE TABLE IF NOT EXISTS content_patterns (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '样板 ID',
  user_id BIGINT UNSIGNED NOT NULL COMMENT '样板所有者用户 ID',
  name VARCHAR(60) NOT NULL COMMENT '样板名称',
  document MEDIUMTEXT NOT NULL COMMENT '样板区块文档',
  PRIMARY KEY (id),
  UNIQUE KEY uq_pattern_name (user_id,name),
  CONSTRAINT fk_pattern_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='用户区块样板';
