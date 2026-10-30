-- FinderPaws schema v1. Applied by setup_database.php to the configured database.
-- Compatible with MySQL 8 and MariaDB 10.4+. No existing tables are dropped.
CREATE TABLE IF NOT EXISTS app_state (
  singleton TINYINT UNSIGNED PRIMARY KEY,
  schema_version INT UNSIGNED NOT NULL,
  initialized TINYINT UNSIGNED NOT NULL DEFAULT 0,
  extra_json LONGTEXT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO app_state (singleton, schema_version, initialized, extra_json)
VALUES (1, 1, 0, '{}');

CREATE TABLE IF NOT EXISTS users (
  id VARCHAR(64) PRIMARY KEY,
  username VARCHAR(20) NOT NULL,
  email VARCHAR(254) DEFAULT NULL,
  display_name TEXT NOT NULL,
  role VARCHAR(20) NOT NULL,
  password_hash VARCHAR(255) NOT NULL,
  session_token VARCHAR(128) NOT NULL DEFAULT '',
  email_verified_at VARCHAR(40) DEFAULT NULL,
  created_at VARCHAR(40) DEFAULT NULL,
  position_index INT UNSIGNED NOT NULL,
  payload_json LONGTEXT NOT NULL,
  UNIQUE KEY uq_users_username (username),
  UNIQUE KEY uq_users_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS posts (
  id VARCHAR(64) PRIMARY KEY,
  author_id VARCHAR(64) NOT NULL,
  body LONGTEXT NOT NULL,
  category VARCHAR(30) NOT NULL,
  created_at VARCHAR(40) DEFAULT NULL,
  position_index INT UNSIGNED NOT NULL,
  payload_json LONGTEXT NOT NULL,
  KEY idx_posts_author (author_id),
  CONSTRAINT fk_posts_author FOREIGN KEY (author_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS post_images (
  id VARCHAR(96) PRIMARY KEY,
  post_id VARCHAR(64) NOT NULL,
  image_data LONGTEXT NOT NULL,
  position_index INT UNSIGNED NOT NULL,
  UNIQUE KEY uq_post_image_position (post_id, position_index),
  CONSTRAINT fk_images_post FOREIGN KEY (post_id) REFERENCES posts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS post_likes (
  id VARCHAR(129) PRIMARY KEY,
  post_id VARCHAR(64) NOT NULL,
  user_id VARCHAR(64) NOT NULL,
  position_index INT UNSIGNED NOT NULL,
  UNIQUE KEY uq_post_like (post_id, user_id),
  CONSTRAINT fk_post_likes_post FOREIGN KEY (post_id) REFERENCES posts(id) ON DELETE CASCADE,
  CONSTRAINT fk_post_likes_user FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS comments (
  id VARCHAR(64) PRIMARY KEY,
  post_id VARCHAR(64) NOT NULL,
  parent_id VARCHAR(64) DEFAULT NULL,
  author_id VARCHAR(64) NOT NULL,
  body LONGTEXT NOT NULL,
  created_at VARCHAR(40) DEFAULT NULL,
  position_index INT UNSIGNED NOT NULL,
  payload_json LONGTEXT NOT NULL,
  KEY idx_comments_post_parent (post_id, parent_id),
  CONSTRAINT fk_comments_post FOREIGN KEY (post_id) REFERENCES posts(id) ON DELETE CASCADE,
  CONSTRAINT fk_comments_parent FOREIGN KEY (parent_id) REFERENCES comments(id) ON DELETE CASCADE,
  CONSTRAINT fk_comments_author FOREIGN KEY (author_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS comment_likes (
  id VARCHAR(129) PRIMARY KEY,
  comment_id VARCHAR(64) NOT NULL,
  user_id VARCHAR(64) NOT NULL,
  position_index INT UNSIGNED NOT NULL,
  UNIQUE KEY uq_comment_like (comment_id, user_id),
  CONSTRAINT fk_comment_likes_comment FOREIGN KEY (comment_id) REFERENCES comments(id) ON DELETE CASCADE,
  CONSTRAINT fk_comment_likes_user FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS notifications (
  id VARCHAR(64) PRIMARY KEY,
  user_id VARCHAR(64) NOT NULL,
  type VARCHAR(50) NOT NULL,
  message LONGTEXT NOT NULL,
  is_read TINYINT UNSIGNED NOT NULL DEFAULT 0,
  created_at VARCHAR(40) DEFAULT NULL,
  position_index INT UNSIGNED NOT NULL,
  payload_json LONGTEXT NOT NULL,
  KEY idx_notifications_user_read (user_id, is_read),
  CONSTRAINT fk_notifications_user FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS messages (
  id VARCHAR(64) PRIMARY KEY,
  sender_id VARCHAR(64) NOT NULL,
  receiver_id VARCHAR(64) NOT NULL,
  body LONGTEXT NOT NULL,
  is_read TINYINT UNSIGNED NOT NULL DEFAULT 0,
  unsent TINYINT UNSIGNED NOT NULL DEFAULT 0,
  created_at VARCHAR(40) DEFAULT NULL,
  position_index INT UNSIGNED NOT NULL,
  payload_json LONGTEXT NOT NULL,
  KEY idx_messages_pair (sender_id, receiver_id),
  CONSTRAINT fk_messages_sender FOREIGN KEY (sender_id) REFERENCES users(id),
  CONSTRAINT fk_messages_receiver FOREIGN KEY (receiver_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS message_hidden_for (
  id VARCHAR(129) PRIMARY KEY,
  message_id VARCHAR(64) NOT NULL,
  user_id VARCHAR(64) NOT NULL,
  position_index INT UNSIGNED NOT NULL,
  UNIQUE KEY uq_hidden_message (message_id, user_id),
  CONSTRAINT fk_hidden_message FOREIGN KEY (message_id) REFERENCES messages(id) ON DELETE CASCADE,
  CONSTRAINT fk_hidden_user FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS friendships (
  id VARCHAR(64) PRIMARY KEY,
  sender_id VARCHAR(64) NOT NULL,
  receiver_id VARCHAR(64) NOT NULL,
  status VARCHAR(20) NOT NULL,
  created_at VARCHAR(40) DEFAULT NULL,
  position_index INT UNSIGNED NOT NULL,
  payload_json LONGTEXT NOT NULL,
  KEY idx_friendships_pair (sender_id, receiver_id),
  CONSTRAINT fk_friendships_sender FOREIGN KEY (sender_id) REFERENCES users(id),
  CONSTRAINT fk_friendships_receiver FOREIGN KEY (receiver_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Camera image files live in protected server storage; metadata lives here.
CREATE TABLE IF NOT EXISTS camera_captures (
  id CHAR(32) PRIMARY KEY,
  trap_id VARCHAR(64) NOT NULL,
  admin_id VARCHAR(64) DEFAULT NULL,
  capture_source VARCHAR(16) NOT NULL,
  relative_path VARCHAR(128) NOT NULL,
  confidence DECIMAL(7,6) DEFAULT NULL,
  confidence_threshold DECIMAL(7,6) DEFAULT NULL,
  model_name VARCHAR(64) DEFAULT NULL,
  captured_at VARCHAR(40) NOT NULL,
  saved_at DATETIME(6) NOT NULL,
  width INT UNSIGNED NOT NULL,
  height INT UNSIGNED NOT NULL,
  size_bytes INT UNSIGNED NOT NULL,
  UNIQUE KEY uq_camera_path (relative_path),
  KEY idx_camera_gallery (saved_at, id),
  KEY idx_camera_source (capture_source, saved_at),
  KEY idx_camera_admin_trap (admin_id, trap_id, saved_at),
  CONSTRAINT fk_camera_admin FOREIGN KEY (admin_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- Account security tables are additive; existing community data is preserved.
CREATE TABLE IF NOT EXISTS account_security_state (
  singleton TINYINT UNSIGNED PRIMARY KEY,
  email_gate_migrated TINYINT UNSIGNED NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
INSERT IGNORE INTO account_security_state (singleton, email_gate_migrated) VALUES (1, 0);

CREATE TABLE IF NOT EXISTS email_pin_challenges (
  id CHAR(64) PRIMARY KEY,
  purpose VARCHAR(20) NOT NULL,
  user_id VARCHAR(64) DEFAULT NULL,
  username VARCHAR(20) NOT NULL,
  email VARCHAR(254) NOT NULL,
  display_name TEXT NOT NULL,
  password_hash VARCHAR(255) DEFAULT NULL,
  pin_hash CHAR(64) NOT NULL,
  attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
  created_at BIGINT UNSIGNED NOT NULL,
  expires_at BIGINT UNSIGNED NOT NULL,
  hard_expires_at BIGINT UNSIGNED NOT NULL,
  last_sent_at BIGINT UNSIGNED NOT NULL,
  delivered_at BIGINT UNSIGNED DEFAULT NULL,
  consumed_at BIGINT UNSIGNED DEFAULT NULL,
  KEY idx_pin_cleanup (hard_expires_at),
  KEY idx_pin_email (email),
  CONSTRAINT fk_pin_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS account_security_limits (
  limit_key CHAR(64) PRIMARY KEY,
  window_start BIGINT UNSIGNED NOT NULL,
  hits INT UNSIGNED NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

