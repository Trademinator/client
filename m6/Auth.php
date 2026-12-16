<?php
declare(strict_types=1);

namespace Trademinator\Client\M6;

use Closure;
use PDO;
use PDOStatement;
use RuntimeException;
use Throwable;
use Trademinator\Client\M1\Backup;
use Trademinator\Client\M1\Control;

/**
 * One principal per instance. Never reuse the M1 control socket's authority.
 * Bearer secrets leave the daemon only on successful login. A public id is
 * sufficient to terminate a session but cannot be used to resume it.
 */
final class Auth
{
    private const ADMIN_IDLE = 1800;
    private const REMEMBER = 30 * 86400;
    private const DISCONNECTED = 86400;
    private const PROOF_TTL = 60;
    private readonly PDO $db;
    private readonly Closure $clock;
    private array $connections = [];
    private array $proofs = [];
    private array $failures = [];

    public function __construct(string $dir, ?Closure $clock = null)
    {
        $this->clock = $clock ?? static fn(): int => time();
        $path = $dir.'/auth.sqlite';
        if (is_link($dir) || is_link($path) || (file_exists($path) && !is_file($path))) {
            throw new RuntimeException('unsafe_auth_storage');
        }
        Backup::ensureDirectory($dir);
        if (PHP_OS_FAMILY === 'Windows') {
            Control::hardenWindowsDirectory($dir);
        } elseif (!chmod($dir, 0700) || (is_file($path) && !chmod($path, 0600))) {
            throw new RuntimeException('unsafe_auth_storage');
        }
        $mask = umask(0077);
        try {
            $this->db = new PDO('sqlite:'.$path, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
        } finally { umask($mask); }
        if (PHP_OS_FAMILY !== 'Windows' && !chmod($path, 0600)) { throw new RuntimeException('unsafe_auth_storage'); }
        $this->db->exec('PRAGMA busy_timeout=30; PRAGMA secure_delete=ON; PRAGMA trusted_schema=OFF;
            CREATE TABLE IF NOT EXISTS admin (
                id INTEGER PRIMARY KEY CHECK(id = 1), password_hash TEXT NOT NULL,
                totp_sealed TEXT, last_step INTEGER NOT NULL
            );
            CREATE TABLE IF NOT EXISTS sessions (
                id TEXT PRIMARY KEY, digest TEXT UNIQUE NOT NULL,
                created_at INTEGER NOT NULL, last_admin INTEGER NOT NULL, seen INTEGER NOT NULL, remember INTEGER NOT NULL
            );');
    }

    private function query(string $sql, array $params = []): PDOStatement
    {
        $q = $this->db->prepare($sql);
        $q->execute($params);
        return $q;
    }

    public static function setup(string $dir, array $options): array
    {
        return AuthSetup::run(new self($dir), $options);
    }

    public function configured(): bool
    {
        return (bool) $this->query('SELECT 1 FROM admin WHERE id=1')->fetchColumn();
    }

    public function totpEnabled(): bool
    {
        return (bool) $this->query('SELECT totp_sealed IS NOT NULL FROM admin WHERE id=1')->fetchColumn();
    }

    /** Local CLI only. Replacement and revocation must succeed or roll back together. */
    public function provision(#[\SensitiveParameter] string $password, bool $replace,
        #[\SensitiveParameter] ?string $seed = null, #[\SensitiveParameter] string $code = ''): array
    {
        if (strlen($password) < 12 || strlen($password) > 1024 || trim($password) === ''
            || preg_match('/[\x00\r\n]/', $password) || !preg_match('//u', $password)) {
            throw new RuntimeException('Use a password of 12 to 1024 UTF-8 bytes on one line.');
        }
        if (!defined('PASSWORD_ARGON2ID')) { throw new RuntimeException('Argon2id is required for Web UI access.'); }
        $sealed = null;
        $step = -1;
        if ($seed !== null) {
            $step = Totp::match($seed, $code, ($this->clock)(), -1);
            if ($step === null) { throw new RuntimeException('Invalid verification code. Settings unchanged.'); }
            $sealed = Totp::seal($password, $seed);
        }
        $hash = password_hash($password, PASSWORD_ARGON2ID, ['memory_cost'=>19456, 'time_cost'=>2, 'threads'=>1]);
        $this->db->beginTransaction();
        try {
            if ($this->configured() && !$replace) { throw new RuntimeException('Already configured. Use --replace to reset access.'); }
            $this->query('INSERT OR REPLACE INTO admin VALUES(1,?,?,?)', [$hash, $sealed, $step]);
            $this->db->exec('DELETE FROM sessions');
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        $this->connections = $this->proofs = $this->failures = [];
        return ['configured'=>true, 'totp'=>$sealed !== null];
    }

    /**
     * Rate limit across all sockets, including reconnects. The transaction
     * prevents a concurrent reset from authenticating an obsolete credential.
     */
    private function verify(#[\SensitiveParameter] string $password, #[\SensitiveParameter] string $code, bool $login): bool
    {
        $now = ($this->clock)();
        $this->failures = array_filter($this->failures, static fn(int $at): bool => $at > $now - 60);
        if (count($this->failures) >= 5) { throw new RuntimeException('rate_limited'); }
        $admin = $this->query('SELECT * FROM admin WHERE id=1')->fetch();
        if (!$admin) { throw new RuntimeException('authentication_unavailable'); }
        $valid = strlen($password) <= 1024 && str_starts_with($admin['password_hash'], '$argon2id$')
            && password_verify($password, $admin['password_hash']);
        $verified = false;
        if ($valid && $admin['totp_sealed'] !== null && ($login || $code !== '')) {
            $seed = Totp::open($password, $admin['totp_sealed']);
            $step = Totp::match($seed, $code, $now, $admin['last_step']);
            if ($step === null) {
                $valid = false;
            } else {
                $this->query('UPDATE admin SET last_step=? WHERE id=1', [$step]);
                $verified = true;
            }
        }
        if (!$valid) {
            $this->failures[] = $now;
            throw new RuntimeException('authentication_failed');
        }
        return $verified;
    }

    public function login(string $clientId, #[\SensitiveParameter] string $password,
        #[\SensitiveParameter] string $code = '', bool $remember = false): array
    {
        $this->disconnect($clientId);
        $id = bin2hex(random_bytes(16));
        $token = bin2hex(random_bytes(32));
        $now = ($this->clock)();
        $this->db->beginTransaction();
        try {
            $this->verify($password, $code, true);
            $this->purge($now);
            $this->query('INSERT INTO sessions VALUES(?,?,?,?,?,?)',
                [$id, hash('sha256', $token), $now, $now, $now, (int) $remember]);
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        $this->connections[$clientId] = $id;
        return $this->session($clientId) + ['token'=>$token];
    }

    public function resume(string $clientId, #[\SensitiveParameter] string $token): array
    {
        $this->disconnect($clientId);
        if (!preg_match('/^[0-9a-f]{64}$/D', $token)) { throw new RuntimeException('authentication_required'); }
        $id = $this->query('SELECT id FROM sessions WHERE digest=?', [hash('sha256', $token)])->fetchColumn();
        if (!$id) { throw new RuntimeException('authentication_required'); }
        $this->connections[$clientId] = $id;
        return $this->session($clientId);
    }

    public function session(string $clientId): array
    {
        $now = ($this->clock)();
        $id = $this->connections[$clientId] ?? null;
        $s = $id === null ? null : $this->query('SELECT id, created_at, last_admin, seen, remember FROM sessions WHERE id=?', [$id])->fetch();
        if (!$s || ($s['remember'] ? $s['created_at'] + self::REMEMBER : $s['seen'] + self::DISCONNECTED) <= $now) {
            $this->disconnect($clientId);
            throw new RuntimeException('authentication_required');
        }
        // Telemetry keeps monitoring alive but cannot extend administrative access.
        if ($s['seen'] <= $now - 300) { $this->query('UPDATE sessions SET seen=? WHERE id=?', [$now, $id]); }
        $idle = $now - $s['last_admin'];
        return ['id'=>$id, 'authenticated'=>true, 'remember'=>(bool) $s['remember'],
            'admin_active'=>$idle >= 0 && $idle < self::ADMIN_IDLE, 'admin_idle_seconds'=>max(0, $idle),
            'totp'=>$this->totpEnabled()];
    }

    public function reauthenticate(string $clientId, #[\SensitiveParameter] string $password,
        #[\SensitiveParameter] string $code = ''): array
    {
        unset($this->proofs[$clientId]);
        $this->db->beginTransaction();
        try {
            $id = $this->session($clientId)['id'];
            $verified = $this->verify($password, $code, false);
            $now = ($this->clock)();
            $this->query('UPDATE sessions SET last_admin=? WHERE id=?', [$now, $id]);
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        $this->proofs[$clientId] = ['at'=>$now, 'totp'=>$verified];
        return $this->session($clientId);
    }

    /** A login, a resumed session and a different socket never carry a fresh proof. */
    public function authorize(string $clientId, string $level, array $args): void
    {
        $s = $this->session($clientId);
        if ($level === 'read') { return; }
        if (!in_array($level, ['confirm', 'reauth', 'critical'], true)) { throw new RuntimeException('forbidden'); }
        if (!$s['admin_active']) { throw new RuntimeException('reauthentication_required'); }
        if (in_array($level, ['confirm','critical'], true) && ($args['confirm'] ?? null) !== true) {
            throw new RuntimeException('confirmation_required');
        }
        $now = ($this->clock)();
        if ($level !== 'confirm') {
            $proof = $this->proofs[$clientId] ?? null;
            unset($this->proofs[$clientId]);
            if (!$proof || $proof['at'] > $now || $now - $proof['at'] >= self::PROOF_TTL
                || ($level === 'critical' && $s['totp'] && !$proof['totp'])) {
                throw new RuntimeException('reauthentication_required');
            }
        }
        $this->query('UPDATE sessions SET last_admin=? WHERE id=?', [$now, $s['id']]);
    }

    private function purge(int $now): void
    {
        $this->query('DELETE FROM sessions WHERE (remember=1 AND created_at<=?) OR (remember=0 AND seen<=?)',
            [$now - self::REMEMBER, $now - self::DISCONNECTED]);
    }

    public function sessions(string $clientId): array
    {
        $current = $this->session($clientId)['id'];
        $this->purge(($this->clock)());
        $items = [];
        foreach ($this->query('SELECT id,created_at,remember FROM sessions ORDER BY created_at DESC,id') as $s) {
            $items[] = ['id'=>$s['id'], 'current'=>$s['id'] === $current,
                'created_at'=>gmdate('Y-m-d\TH:i:s\Z', $s['created_at']), 'remember'=>(bool) $s['remember']];
        }
        return $items;
    }

    /** The registry checks the caller's reauthentication before remote revocation. */
    public function revoke(string $clientId, string $id): void
    {
        $this->session($clientId);
        $this->query('DELETE FROM sessions WHERE id=?', [$id]);
    }

    public function logout(string $clientId): void
    {
        if (isset($this->connections[$clientId])) {
            $this->query('DELETE FROM sessions WHERE id=?', [$this->connections[$clientId]]);
        }
        $this->disconnect($clientId);
    }

    public function disconnect(string $clientId): void
    {
        unset($this->connections[$clientId], $this->proofs[$clientId]);
    }
}
