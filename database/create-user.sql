-- Optional but recommended: run AI Lab with its own MySQL user instead of root.
-- 1) Change the password below, 2) run this file in phpMyAdmin or the mysql client as root,
-- 3) set  AI_LAB_DB_USER=ailab  and  AI_LAB_DB_PASS=<password>  (or edit DB_USER / DB_PASS in config/config.php).
CREATE USER IF NOT EXISTS 'ailab'@'localhost' IDENTIFIED BY 'CHANGE-THIS-PASSWORD';
GRANT SELECT, INSERT, UPDATE, DELETE ON triagent.* TO 'ailab'@'localhost';
-- The app creates the chat table itself on first use. If you prefer, give it that one right as well:
-- GRANT CREATE ON triagent.* TO 'ailab'@'localhost';
-- Same for the saved_profiles table (profiles and encrypted API keys); or run database/upgrade-profiles.sql once as root.
FLUSH PRIVILEGES;
