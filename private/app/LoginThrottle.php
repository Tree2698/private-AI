<?php
declare(strict_types=1);
namespace App;

/** Failure counters are shared across PHP workers and survive cookie changes. */
final class LoginThrottle
{
    private static function key(string $scope): ?string
    {
        $peer = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        if ($peer === '' && PHP_SAPI === 'cli') return null;
        $forwarded = (string) ($_SERVER['HTTP_X_REAL_IP'] ?? '');
        // The existing loopback tunnel was verified to overwrite X-Real-IP.
        if (in_array($peer, ['127.0.0.1', '::1'], true) && filter_var($forwarded, FILTER_VALIDATE_IP)) {
            $peer = $forwarded;
        }
        return hash('sha256', $scope . "\0" . $peer);
    }

    private static function database(): \PDO
    {
        $db = Db::conn();
        $db->exec('CREATE TABLE IF NOT EXISTS login_attempts (
            client_hash TEXT PRIMARY KEY, failure_count INTEGER NOT NULL,
            window_started INTEGER NOT NULL, blocked_until INTEGER NOT NULL
        )');
        return $db;
    }

    public static function check(string $scope = 'login'): void
    {
        $key = self::key($scope);
        if ($key === null) return;
        $stmt = self::database()->prepare('SELECT blocked_until FROM login_attempts WHERE client_hash=?');
        $stmt->execute([$key]);
        if ((int) $stmt->fetchColumn() > time()) {
            throw new ApiException('尝试次数过多，请 15 分钟后再试。', 429);
        }
    }

    public static function fail(string $scope = 'login'): void
    {
        $key = self::key($scope);
        if ($key === null) return;
        $db = self::database();
        $now = time();
        // Atomic UPSERT prevents concurrent workers losing failed attempts.
        $stmt = $db->prepare('INSERT INTO login_attempts(client_hash,failure_count,window_started,blocked_until)
            VALUES(:client,1,:now,0)
            ON CONFLICT(client_hash) DO UPDATE SET
            failure_count=CASE WHEN window_started<=:cutoff THEN 1 ELSE failure_count+1 END,
            blocked_until=CASE WHEN window_started>:cutoff AND failure_count+1>=5 THEN :blocked ELSE 0 END,
            window_started=CASE WHEN window_started<=:cutoff THEN :now ELSE window_started END');
        $stmt->execute(['client'=>$key, 'now'=>$now, 'cutoff'=>$now-900, 'blocked'=>$now+900]);
        $db->prepare('DELETE FROM login_attempts WHERE window_started<? AND blocked_until<?')->execute([$now-86400,$now]);
    }

    public static function clear(string $scope = 'login'): void
    {
        $key = self::key($scope);
        if ($key === null) return;
        self::database()->prepare('DELETE FROM login_attempts WHERE client_hash=?')->execute([$key]);
    }
}
