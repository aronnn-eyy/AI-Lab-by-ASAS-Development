-- Run once on a database created by an older version (the app also creates this table by itself on first use).
-- Profiles an older version "remembered" in ~/.ai-lab/profiles.enc are imported into this table automatically, once.
USE triagent;
CREATE TABLE IF NOT EXISTS saved_profiles (
  id INT AUTO_INCREMENT PRIMARY KEY,
  pid CHAR(9) NOT NULL,
  name VARCHAR(40) NOT NULL,
  color VARCHAR(9) NOT NULL DEFAULT '',
  icon VARCHAR(24) NOT NULL DEFAULT 'person',
  note VARCHAR(120) NOT NULL DEFAULT '',
  api_keys MEDIUMTEXT NOT NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 0,
  created_at INT NOT NULL,
  updated_at INT NOT NULL,
  UNIQUE KEY uq_pid (pid)
) CHARACTER SET utf8mb4;
