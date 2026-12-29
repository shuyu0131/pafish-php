ALTER TABLE content_collab_members ADD COLUMN invited_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '最近邀请或授权变更时间';
ALTER TABLE content_collab_members ADD COLUMN read_at DATETIME NULL COMMENT '邀请已读时间';
