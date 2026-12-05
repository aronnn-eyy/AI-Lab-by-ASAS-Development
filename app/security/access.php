<?php
/* Optional unlock page. Off by default. Turn it on by setting an access password hash (php bin/ailab.php hash-password). */
function access_hash(): string { return (string)(getenv('AI_LAB_ACCESS_HASH') ?: (defined('SECURITY_ACCESS_PASSWORD_HASH') ? SECURITY_ACCESS_PASSWORD_HASH : '')); }
function access_required(): bool { return access_hash() !== ''; }
function access_unlocked(): bool { return !access_required() || !empty($_SESSION['unlocked']); }
/** Hash for a new access password: Argon2id (slow and memory-hard, so brute force is expensive); bcrypt only if this PHP has no Argon2. */
function access_hash_new(string $pw): string {
    if (defined('PASSWORD_ARGON2ID')) return password_hash($pw, PASSWORD_ARGON2ID, ['memory_cost' => 65536, 'time_cost' => 4, 'threads' => 1]);
    return password_hash($pw, PASSWORD_BCRYPT, ['cost' => 12]);
}
/** Handles POST ?unlock=1. Returns an error message or '' (success). */
function access_try_unlock(): string {
    if (!rate_hit('unlock', 8, 600)) return 'Too many attempts. Wait ten minutes.';
    if (!hash_equals((string)($_SESSION['csrf'] ?? ''), (string)($_POST['csrf'] ?? ''))) return 'The page expired. Reload and try again.';
    $pw = (string)($_POST['password'] ?? '');
    if ($pw !== '' && strlen($pw) < 512 && password_verify($pw, access_hash())) {
        session_regenerate_id(true); $_SESSION['unlocked'] = true; audit('unlock_ok'); return '';
    }
    usleep(400000); audit('unlock_failed');
    return 'Wrong password.';
}
function access_lock(): void { $_SESSION['unlocked'] = false; session_regenerate_id(true); }
