<?php

namespace Kanboard\Plugin\Realtime\Model;

use Normalizer;
use PDO;
use Throwable;

/**
 * Pre-auth throttle for personal-token ticket requests, keyed on the IP and on IP+username (never the username
 * alone, so a stranger cannot block a user everywhere). It never touches Kanboard's account lock or captcha.
 * Limits sit below BRUTEFORCE_LOCKDOWN; a window starts at its first charge.
 *
 * Each attempt is charged before its token is checked: one upsert increments and the count is read back under
 * the same write lock, so a parallel burst cannot all be verified against stale counts. A refused attempt and a
 * verified token give their charge back, so the budget counts wrong guesses.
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

    /** Charges one attempt; false means refuse it without checking the token. */
    public function charge(string $ip, string $username): bool
    {
        $now = time();
        $buckets = $this->buckets($ip, $username);
        $over = false;
        $this->atomic(function () use ($buckets, $now, &$over): void {
            $this->pdo->prepare('DELETE FROM '.self::TABLE.' WHERE expires_at <= ?')->execute([$now]);
            $increment = $this->pdo->prepare($this->incrementSql());
            $read = $this->pdo->prepare('SELECT hits FROM '.self::TABLE.' WHERE bucket = ?');
            foreach ($buckets as $bucket => $limit) {
                $increment->execute([$bucket, $now + self::WINDOW, $now, $now]);
                $read->execute([$bucket]);
                $over = $over || (int) $read->fetchColumn() > $limit;
                $read->closeCursor();
            }
        });
        if ($over) {
            $this->refund($ip, $username);
        }
        return !$over;
    }

    public function refund(string $ip, string $username): void
    {
        $refund = $this->pdo->prepare('UPDATE '.self::TABLE.' SET hits = hits - 1 WHERE bucket = ? AND hits > 0');
        foreach (array_keys($this->buckets($ip, $username)) as $bucket) {
            $refund->execute([$bucket]);
        }
    }

    private function incrementSql(): string
    {
        $sql = 'INSERT INTO '.self::TABLE.' (bucket, expires_at, hits) VALUES (?, ?, 1) ';
        return $sql.($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
            ? 'ON DUPLICATE KEY UPDATE
                hits = CASE WHEN expires_at <= ? THEN 1 ELSE hits + 1 END,
                expires_at = CASE WHEN expires_at <= ? THEN VALUES(expires_at) ELSE expires_at END'
            : 'ON CONFLICT (bucket) DO UPDATE SET
                hits = CASE WHEN '.self::TABLE.'.expires_at <= ? THEN 1 ELSE '.self::TABLE.'.hits + 1 END,
                expires_at = CASE WHEN '.self::TABLE.'.expires_at <= ? THEN excluded.expires_at ELSE '.self::TABLE.'.expires_at END');
    }

    private function atomic(callable $write): void
    {
        if ($this->pdo->inTransaction()) {
            $write();
            return;
        }
        $this->pdo->beginTransaction();
        try {
            $write();
            $this->pdo->commit();
        } catch (Throwable $error) {
            $this->pdo->rollBack();
            throw $error;
        }
    }

    /** @return array<string, int> hashed bucket => limit */
    private function buckets(string $ip, string $username): array
    {
        return [
            hash('sha256', "ip\0".$ip) => self::IP_LIMIT,
            hash('sha256', "ip-user\0".$ip."\0".$this->usernameKey($username)) => self::IP_USER_LIMIT,
        ];
    }

    /**
     * One key per account however the name is spelled: the stored name when the database matches it (MySQL's
     * collation matches case and accent variants), then NFKC and case folding. Unknown names fold the same way,
     * so the bucket never depends on whether the user exists, and neither does any response.
     */
    private function usernameKey(string $username): string
    {
        $query = $this->pdo->prepare('SELECT username FROM users WHERE username = ?');
        $query->execute([$username]);
        $stored = $query->fetchColumn();
        $query->closeCursor();
        $name = is_string($stored) && $stored !== '' ? $stored : $username;
        if (!mb_check_encoding($name, 'UTF-8')) {
            return $name;
        }
        if (class_exists(Normalizer::class)) {
            $name = Normalizer::normalize($name, Normalizer::FORM_KC) ?: $name;
            $name = mb_convert_case($name, MB_CASE_FOLD, 'UTF-8');
            return Normalizer::normalize($name, Normalizer::FORM_KC) ?: $name;
        }
        return mb_strtolower($name, 'UTF-8');
    }
}
