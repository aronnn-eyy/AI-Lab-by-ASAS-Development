<?php
/* MySQL connection. */
function db(): ?PDO {
    static $pdo = false;
    if ($pdo === false) {
        try { $pdo = new PDO(DB_DSN, DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]); }
        catch (Throwable $e) { $pdo = null; }   // the app still runs without a database
    }
    return $pdo;
}
/** The database handle for stored documents: only handed out when encryption is ready (or deliberately switched off), so nothing is ever saved as plain text by accident. */
function db_secure(): ?PDO {
    if (crypto_enabled() && !crypto_ready()) { static $said = false; if (!$said) { $said = true; audit('db_blocked_no_key'); } return null; }
    return db();
}
