<?php

namespace Kanboard\Plugin\Realtime\Model;

use Kanboard\Core\Http\Request;

/**
 * The client address the ticket throttle and fail2ban lines key on (McpServer carries the same helper). It is REMOTE_ADDR, unless REMOTE_ADDR
 * is inside TRUSTED_PROXY_CIDRS (a config.php constant or environment variable: comma-separated CIDRs, default
 * empty). Then X-Forwarded-For is read right to left, trusted hops skipped, and the first untrusted address used.
 * Kanboard's own getIpAddress trusts the left-most forwarded address, which any client can set.
 */
final class ClientIp
{
    public const CONFIG = 'TRUSTED_PROXY_CIDRS';

    public static function fromRequest(Request $request): ?string
    {
        $trusted = defined(self::CONFIG) ? (string) constant(self::CONFIG) : (string) getenv(self::CONFIG);
        return self::resolve(
            (string) $request->getServerVariable('REMOTE_ADDR'),
            (string) $request->getHeader('X-Forwarded-For'),
            $trusted,
        );
    }

    public static function resolve(string $remoteAddr, string $forwardedFor, string $trustedProxies): ?string
    {
        $remote = self::canonical($remoteAddr);
        if ($remote === null) {
            return null;
        }
        $networks = self::networks($trustedProxies);
        if (!self::trusted($remote, $networks)) {
            return $remote;
        }
        foreach (array_reverse(explode(',', $forwardedFor)) as $hop) {
            $address = self::canonical($hop);
            // Invalid entries are ignored; a client could have written them.
            if ($address !== null && !self::trusted($address, $networks)) {
                return $address;
            }
        }
        return $remote;
    }

    /** One spelling per address: IPv4-mapped IPv6 becomes IPv4, IPv6 is lower-case and zero-compressed. */
    public static function canonical(string $address): ?string
    {
        $binary = @inet_pton(trim($address));
        if ($binary === false) {
            return null;
        }
        if (strlen($binary) === 16 && str_starts_with($binary, str_repeat("\0", 10) . "\xff\xff")) {
            $binary = substr($binary, 12);
        }
        return inet_ntop($binary) ?: null;
    }

    /** @return list<array{string, int}> network bytes and prefix length */
    private static function networks(string $list): array
    {
        $networks = [];
        foreach (explode(',', $list) as $cidr) {
            $parts = explode('/', trim($cidr), 2);
            $address = self::canonical($parts[0]);
            if ($address === null) {
                continue;
            }
            $binary = inet_pton($address);
            $max = strlen($binary) * 8;
            $bits = $parts[1] ?? (string) $max;
            if (!ctype_digit($bits) || (int) $bits > $max) {
                continue;
            }
            $networks[] = [$binary, (int) $bits];
        }
        return $networks;
    }

    private static function trusted(string $address, array $networks): bool
    {
        $binary = inet_pton($address);
        foreach ($networks as [$network, $bits]) {
            if (strlen($network) !== strlen($binary)) {
                continue;
            }
            $bytes = intdiv($bits, 8);
            $rest = $bits % 8;
            if (substr($binary, 0, $bytes) !== substr($network, 0, $bytes)) {
                continue;
            }
            $mask = $rest === 0 ? 0 : (0xff << (8 - $rest)) & 0xff;
            if ($rest === 0 || ((ord($binary[$bytes]) ^ ord($network[$bytes])) & $mask) === 0) {
                return true;
            }
        }
        return false;
    }
}
