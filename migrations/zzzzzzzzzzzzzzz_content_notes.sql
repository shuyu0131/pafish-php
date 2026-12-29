CREATE TABLE IF NOT EXISTS content_notes (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '批注 ID',
  subject_type VARCHAR(8) NOT NULL COMMENT '内容类型：post 或 page',
  subject_id BIGINT UNSIGNED NOT NULL COMMENT '内容 ID',
  author_id BIGINT UNSIGNED NOT NULL COMMENT '批注作者用户 ID',
  request_id CHAR(24) NOT NULL COMMENT '批注请求去重标识',
  thread_id BIGINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '所属讨论串 ID',
  payload TEXT NOT NULL COMMENT '批注事件内容',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '批注创建时间',
  PRIMARY KEY (id),
  UNIQUE KEY uq_note_request (subject_type,subject_id,author_id,request_id),
  KEY idx_note_stream (subject_type,subject_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='内容协作批注与讨论';
