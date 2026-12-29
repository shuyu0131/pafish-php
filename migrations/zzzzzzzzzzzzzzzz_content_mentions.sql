CREATE TABLE IF NOT EXISTS content_mentions (
  note_id BIGINT UNSIGNED NOT NULL COMMENT '关联批注 ID',
  user_id BIGINT UNSIGNED NOT NULL COMMENT '被提醒用户 ID',
  read_at DATETIME NULL COMMENT '提醒已读时间',
  PRIMARY KEY (note_id,user_id),
  KEY idx_mention_user (user_id,read_at,note_id),
  CONSTRAINT fk_mention_note FOREIGN KEY (note_id) REFERENCES content_notes(id) ON DELETE CASCADE,
  CONSTRAINT fk_mention_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='批注成员提醒';
