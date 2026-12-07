CREATE TABLE link_preview_hits (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  hit_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  KEY link_preview_hits_user_time (user_id, hit_at),
  CONSTRAINT link_preview_hits_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
