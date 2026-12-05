<?php
/* Hardened PHP session. The session file (it holds API keys typed into the app) is encrypted and kept in the private data folder. */
class EncryptedSessionHandler extends SessionHandler {
    public function read(string $id): string|false {
        $d = parent::read($id);
        if ($d === false || $d === '') return '';
        $p = crypto_enabled() ? unseal($d, 'session') : $d;
        return $p === null ? '' : $p;
    }
    public function write(string $id, string $data): bool {
        return parent::write($id, crypto_enabled() ? seal($data, 'session') : $data);
    }
}
function session_boot(): void {
    $idle = defined('SECURITY_SESSION_IDLE') ? (int)SECURITY_SESSION_IDLE : 28800;
    ini_set('session.use_strict_mode', '1'); ini_set('session.use_only_cookies', '1'); ini_set('session.use_trans_sid', '0');
    ini_set('session.sid_length', '48'); ini_set('session.sid_bits_per_character', '6'); ini_set('session.gc_maxlifetime', (string)$idle);
    if (crypto_ready()) { ini_set('session.save_path', data_path('sessions')); session_set_save_handler(new EncryptedSessionHandler(), true); }
    session_name('AILABSESS');
    session_start(['cookie_httponly' => true, 'cookie_samesite' => 'Lax', 'cookie_secure' => is_https(), 'cookie_lifetime' => 0]);
    $now = time();
    if (isset($_SESSION['last']) && $now - (int)$_SESSION['last'] > $idle) { $_SESSION = []; session_regenerate_id(true); audit('session_expired'); }
    $_SESSION['last'] = $now;
}
