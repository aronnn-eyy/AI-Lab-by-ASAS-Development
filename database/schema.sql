-- AI Lab database. Text columns marked 'stored encrypted' hold AES-256-GCM ciphertext written by the app (see README, Security).
-- Ciphertext is about 1.4x longer than the text, so these columns are MEDIUMTEXT.
CREATE DATABASE IF NOT EXISTS triagent CHARACTER SET utf8mb4;
USE triagent;
CREATE TABLE IF NOT EXISTS pipeline_runs (
  id INT AUTO_INCREMENT PRIMARY KEY,
  prompt MEDIUMTEXT NOT NULL,   -- stored encrypted (enc1:...)
  frontend_mode VARCHAR(10) NOT NULL DEFAULT 'both',
  stack VARCHAR(20) NOT NULL DEFAULT 'php-mysql',
  outage_sim VARCHAR(10) NOT NULL DEFAULT 'none',
  status VARCHAR(10) NOT NULL DEFAULT 'running',
  failover_used TINYINT(1) NOT NULL DEFAULT 0,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE IF NOT EXISTS agent_trace_logs (
  id INT AUTO_INCREMENT PRIMARY KEY,
  run_id INT NOT NULL,
  step_no TINYINT NOT NULL,
  agent VARCHAR(20) NOT NULL,
  provider_requested VARCHAR(10) NOT NULL,
  provider_used VARCHAR(10) NOT NULL,
  failover_used TINYINT(1) NOT NULL DEFAULT 0,
  status VARCHAR(10) NOT NULL,
  duration_ms INT NOT NULL DEFAULT 0,
  error_message MEDIUMTEXT NULL,   -- stored encrypted
  output MEDIUMTEXT NULL,   -- stored encrypted
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (run_id) REFERENCES pipeline_runs(id) ON DELETE CASCADE
);

-- Resumable chat (created automatically on first use as well). One row per message; an assistant row starts as
-- status 'generating' and ends as 'completed', 'stopped' (Stop button) or 'error'.
CREATE TABLE IF NOT EXISTS chat_messages (
  id INT AUTO_INCREMENT PRIMARY KEY,
  conv_id VARCHAR(40) NOT NULL,
  role VARCHAR(10) NOT NULL,
  content MEDIUMTEXT NOT NULL,   -- stored encrypted (several enc1:...; pieces while a reply streams in)
  status VARCHAR(12) NOT NULL DEFAULT 'completed',
  stream_id CHAR(32) NULL,
  provider VARCHAR(16) NULL,
  model VARCHAR(100) NULL,
  ms INT NOT NULL DEFAULT 0,
  meta MEDIUMTEXT NULL,   -- stored encrypted
  error MEDIUMTEXT NULL,   -- stored encrypted
  cancel_requested TINYINT(1) NOT NULL DEFAULT 0,
  created_at INT NOT NULL,
  updated_at INT NOT NULL,
  UNIQUE KEY uq_stream (stream_id),
  KEY idx_conv (conv_id, id),
  KEY idx_status (status, updated_at)
) CHARACTER SET utf8mb4;

-- Saved profiles with their API keys (created automatically on first use as well).
-- api_keys holds ONE sealed JSON document (AES-256-GCM, enc1:...), so no key is ever readable in this table.
-- Rows are never deleted by the app except when you press Delete on a profile.
CREATE TABLE IF NOT EXISTS saved_profiles (
  id INT AUTO_INCREMENT PRIMARY KEY,
  pid CHAR(9) NOT NULL,
  name VARCHAR(40) NOT NULL,
  color VARCHAR(9) NOT NULL DEFAULT '',
  icon VARCHAR(24) NOT NULL DEFAULT 'person',
  note VARCHAR(120) NOT NULL DEFAULT '',
  api_keys MEDIUMTEXT NOT NULL,   -- stored encrypted
  is_active TINYINT(1) NOT NULL DEFAULT 0,
  created_at INT NOT NULL,
  updated_at INT NOT NULL,
  UNIQUE KEY uq_pid (pid)
) CHARACTER SET utf8mb4;
