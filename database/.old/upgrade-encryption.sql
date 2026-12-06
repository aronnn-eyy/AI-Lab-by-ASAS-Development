-- Run once on a database created by an older version (the CLI does this for you: php bin/ailab.php migrate).
-- Encrypted text is about 1.4x longer than plain text, so the columns that were TEXT become MEDIUMTEXT.
USE triagent;
ALTER TABLE pipeline_runs     MODIFY prompt MEDIUMTEXT NOT NULL;
ALTER TABLE agent_trace_logs  MODIFY error_message MEDIUMTEXT NULL;
ALTER TABLE chat_messages     MODIFY meta MEDIUMTEXT NULL, MODIFY error MEDIUMTEXT NULL;
