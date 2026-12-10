CRUD checklist, tick every line before answering:
- List: pagination (LIMIT/OFFSET with a maximum of 100), search through a prepared LIKE, ORDER BY from a whitelist of column names.
- Create: required fields, length limits, unique keys handled (duplicate entry gives a friendly 409 message).
- Update: fetch the row first, return 404 when missing, update only whitelisted columns, set updated_at.
- Delete: POST or DELETE only (never GET), confirm in the UI, soft delete (deleted_at) when records are referenced elsewhere.
- Every query uses bound parameters. Never concatenate request data into SQL, not even integers.
- Errors go to the log, the user gets a generic message.
