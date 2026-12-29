CREATE TABLE IF NOT EXISTS content_collab_members (
  subject_type VARCHAR(8) NOT NULL COMMENT '内容类型：post 或 page',
  subject_id BIGINT UNSIGNED NOT NULL COMMENT '内容 ID',
  user_id BIGINT UNSIGNED NOT NULL COMMENT '协作成员用户 ID',
  access_role VARCHAR(12) NOT NULL COMMENT '协作权限角色',
  expires_at DATETIME NULL COMMENT '授权到期时间，空表示长期有效',
  PRIMARY KEY (subject_type,subject_id,user_id),
  KEY idx_collab_member (user_id,expires_at),
  CONSTRAINT fk_collab_member_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='内容协作授权与邀请';
