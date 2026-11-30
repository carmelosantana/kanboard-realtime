<?php

namespace Kanboard\Plugin\Realtime\Model;

use PDO;
use Throwable;

/**
 * Pre-auth throttle for personal-token ticket requests, keyed on the IP and on IP+username (never the username
 * alone, so a stranger cannot block a user everywhere). It never touches Kanboard's account lock or captcha.
 *
 * Each bucket holds committed failures (limits below BRUTEFORCE_LOCKDOWN, in a window that starts at its first
 * failure) and in-flight reservations. reserve() runs before the token is checked: under the bucket's row lock it
 * refuses when failures reached the limit or the in-flight cap is full, and otherwise records a reservation. A
 * bad token then commits a failure and ends the reservation in one transaction (fail); a valid one only ends it
 * (release). So a burst cannot all be verified against stale counts, and parallel valid calls never refuse each
 * other. A reservation whose request crashed lapses after RESERVATION_TTL seconds.
 */
final class TicketThrottle
{
    public const IP_USER_LIMIT = 3;
    public const IP_LIMIT = 5;
    public const IP_USER_IN_FLIGHT = 8;
    public const IP_IN_FLIGHT = 16;
    public const WINDOW = 300;
    public const RESERVATION_TTL = 30;
    private const TABLE = 'realtime_auth_failures';
    private const RESERVATIONS = 'realtime_auth_reservations';

    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return array{list<string>, list<string>}|null bucket keys and reservation ids; null means refuse untested */
    public function reserve(string $ip, string $username): ?array
    {
        $now = time();
        $buckets = $this->buckets($ip, $username);
        $handle = null;
        $this->atomic(function () use ($buckets, $now, &$handle): void {
            $this->pdo->prepare('DELETE FROM '.self::TABLE.' WHERE expires_at <= ?')->execute([$now]);
            $touch = $this->pdo->prepare($this->upsertSql(false));
            $read = $this->pdo->prepare('SELECT hits FROM '.self::TABLE.' WHERE bucket = ?');
            $lapse = $this->pdo->prepare('DELETE FROM '.self::RESERVATIONS.' WHERE bucket = ? AND expires_at <= ?');
            $count = $this->pdo->prepare('SELECT COUNT(*) FROM '.self::RESERVATIONS.' WHERE bucket = ?');
            foreach ($buckets as $bucket => [$limit, $cap]) {
                $touch->execute([$bucket, $now + self::WINDOW, $now, $now]);
                $read->execute([$bucket]);
                $hits = (int) $read->fetchColumn();
                $read->closeCursor();
                $lapse->execute([$bucket, $now]);
                $count->execute([$bucket]);
                $inFlight = (int) $count->fetchColumn();
                $count->closeCursor();
                if ($hits >= $limit || $inFlight >= $cap) {
                    return;
                }
            }
            $insert = $this->pdo->prepare('INSERT INTO '.self::RESERVATIONS.' (id, bucket, expires_at) VALUES (?, ?, ?)');
            $handle = [array_keys($buckets), []];
            foreach (array_keys($buckets) as $bucket) {
                $id = bin2hex(random_bytes(16));
                $insert->execute([$id, $bucket, $now + self::RESERVATION_TTL]);
                $handle[1][] = $id;
            }
        });
        return $handle;
    }

    /** A bad token: commit the failure and end the reservation together. */
    public function fail(array $handle): void
    {
        $now = time();
        $this->atomic(function () use ($handle, $now): void {
            $increment = $this->pdo->prepare($this->upsertSql(true));
            foreach ($handle[0] as $bucket) {
                $increment->execute([$bucket, $now + self::WINDOW, $now, $now]);
            }
            $this->end($handle[1]);
        });
    }

    /** A valid token: end the reservation without counting a failure. */
    public function release(array $handle): void
    {
        $this->end($handle[1]);
    }

    private function end(array $ids): void
    {
        $delete = $this->pdo->prepare('DELETE FROM '.self::RESERVATIONS.' WHERE id = ?');
        foreach ($ids as $id) {
            $delete->execute([$id]);
        }
    }

    /** Creates or locks a bucket row, resetting a lapsed window; $count adds one failure. */
    private function upsertSql(bool $count): string
    {
        $t = self::TABLE;
        $first = $count ? 1 : 0;
        $next = $count ? 'hits + 1' : 'hits';
        $sql = "INSERT INTO $t (bucket, expires_at, hits) VALUES (?, ?, $first) ";
        return $sql.($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
            ? "ON DUPLICATE KEY UPDATE
                hits = CASE WHEN expires_at <= ? THEN $first ELSE $next END,
                expires_at = CASE WHEN expires_at <= ? THEN VALUES(expires_at) ELSE expires_at END"
            : "ON CONFLICT (bucket) DO UPDATE SET
                hits = CASE WHEN $t.expires_at <= ? THEN $first ELSE $t.$next END,
                expires_at = CASE WHEN $t.expires_at <= ? THEN excluded.expires_at ELSE $t.expires_at END");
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

    /** @return array<string, array{int, int}> hashed bucket => [failure limit, in-flight cap] */
    private function buckets(string $ip, string $username): array
    {
        return [
            hash('sha256', "ip\0".$ip) => [self::IP_LIMIT, self::IP_IN_FLIGHT],
            hash('sha256', "ip-user\0".$ip."\0".self::usernameKey($username)) => [self::IP_USER_LIMIT, self::IP_USER_IN_FLIGHT],
        ];
    }

    /**
     * One key per name however it is spelled, derived from the input alone so it never depends on whether an
     * account exists: accents stripped (NFKD minus combining marks, the way an accent-insensitive MySQL collation
     * matches), then NFKC and case folding. Names that are not usable credentials key on their bytes.
     */
    private static function usernameKey(string $username): string
    {
        if (!self::usable($username)) {
            return 'hex:'.bin2hex($username);
        }
        if (!class_exists(\Normalizer::class)) {
            return mb_strtolower($username, 'UTF-8');
        }
        $name = \Normalizer::normalize($username, \Normalizer::FORM_KD) ?: $username;
        $name = (string) preg_replace('/\p{Mn}+/u', '', $name);
        $name = \Normalizer::normalize($name, \Normalizer::FORM_KC) ?: $name;
        $name = mb_convert_case($name, MB_CASE_FOLD, 'UTF-8');
        return \Normalizer::normalize($name, \Normalizer::FORM_KC) ?: $name;
    }

    /** A credential the database can take: UTF-8 without NUL (Postgres rejects either in a text parameter). */
    public static function usable(string $credential): bool
    {
        return mb_check_encoding($credential, 'UTF-8') && !str_contains($credential, "\0");
    }
}
