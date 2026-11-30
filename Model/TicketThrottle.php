<?php

namespace Kanboard\Plugin\Realtime\Model;

use PDO;
use PDOException;

/**
 * Pre-auth throttle for personal-token ticket requests, keyed on the IP and on IP+username (never the username
 * alone, so a stranger cannot block a user everywhere). It never touches Kanboard's account lock or captcha.
 * Limits sit below BRUTEFORCE_LOCKDOWN; a window starts at its first failure.
 */
final class TicketThrottle
{
    public const IP_USER_LIMIT = 3;
    public const IP_LIMIT = 5;
    public const WINDOW = 300;
    private const TABLE = 'realtime_auth_failures';

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function blocked(string $ip, string $username): bool
    {
        $now = time();
        $query = $this->pdo->prepare('SELECT hits FROM '.self::TABLE.' WHERE bucket = ? AND expires_at > ?');
        foreach ($this->buckets($ip, $username) as $bucket => $limit) {
            $query->execute([$bucket, $now]);
            $hits = $query->fetchColumn();
            $query->closeCursor();
            if ($hits !== false && (int) $hits >= $limit) {
                return true;
            }
        }
        return false;
    }

    public function fail(string $ip, string $username): void
    {
        $now = time();
        $this->pdo->prepare('DELETE FROM '.self::TABLE.' WHERE expires_at <= ?')->execute([$now]);
        $update = $this->pdo->prepare('UPDATE '.self::TABLE.' SET hits = hits + 1 WHERE bucket = ?');
        $insert = $this->pdo->prepare('INSERT INTO '.self::TABLE.' (bucket, expires_at, hits) VALUES (?, ?, 1)');
        foreach (array_keys($this->buckets($ip, $username)) as $bucket) {
            $update->execute([$bucket]);
            if ($update->rowCount() > 0) {
                continue;
            }
            try {
                $insert->execute([$bucket, $now + self::WINDOW]);
            } catch (PDOException) {
                $update->execute([$bucket]); // another request inserted it first
            }
        }
    }

    /** @return array<string, int> hashed bucket => limit */
    private function buckets(string $ip, string $username): array
    {
        return [
            hash('sha256', "ip\0".$ip) => self::IP_LIMIT,
            hash('sha256', "ip-user\0".$ip."\0".strtolower($username)) => self::IP_USER_LIMIT,
        ];
    }
}
