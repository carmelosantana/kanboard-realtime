<?php

namespace Kanboard\Plugin\Realtime\Client;

use Psr\Log\LoggerInterface;

/**
 * Talks to the joist-events control API. The URL is either unix:///path/to/control.sock
 * (the hub's own socket) or http(s)://host[:port][/prefix] (a proxy in front of it, which
 * checks the secret, sent as "Authorization: Bearer <secret>"). Every failure returns null.
 *
 * The secret only travels over https, a unix socket, or plain http to a loopback host; any
 * other http hub is refused (logged once) rather than sent the secret in clear.
 *
 * Timeouts cover connect and transfer. A hostname hub also needs a DNS lookup, which curl's
 * timeout cannot interrupt when PHP's curl uses the synchronous resolver: use a unix socket
 * or an IP literal to keep the per-message budget hard.
 */
final class HubClient
{
    private string $socket = '';
    private string $base = '';
    /** Set when nothing may go to this URL (no known scheme, or the secret over remote http); logged on the first post, then cleared. */
    private ?string $refusal = null;
    private bool $refused = false;

    public function __construct(string $url, private readonly string $secret, private readonly ?LoggerInterface $logger = null)
    {
        if (str_starts_with($url, 'unix://')) {
            $this->socket = substr($url, strlen('unix://'));
            $this->base = 'http://hub';
        } elseif (!preg_match('#^https?://#i', $url)) {
            $this->refused = true;
            $this->refusal = 'Realtime: agentchat_hub_url must start with unix://, http:// or https://; sending nothing';
        } else {
            $this->base = rtrim($url, '/');
            $host = strtolower(trim((string) parse_url($this->base, PHP_URL_HOST), '[]'));
            if ($secret !== '' && str_starts_with(strtolower($this->base), 'http://') && !self::isLoopback($host)) {
                $this->refused = true;
                $this->refusal = "Realtime: not sending the hub secret over plain http to $host; use https, a unix socket or a loopback address";
            }
        }
    }

    private static function isLoopback(string $host): bool
    {
        return $host === 'localhost' || $host === '::1' || str_starts_with($host, '127.') && filter_var($host, FILTER_VALIDATE_IP) !== false;
    }

    public function post(string $path, array $body, int $timeoutMs): ?array
    {
        if ($this->refused) {
            if ($this->refusal !== null) {
                $this->logger?->error($this->refusal);
                $this->refusal = null;
            }
            return null;
        }
        if ($this->socket !== '' && !file_exists($this->socket)) {
            return null;
        }
        $headers = ['Content-Type: application/json'];
        if ($this->secret !== '') {
            $headers[] = 'Authorization: Bearer '.$this->secret;
        }
        $http = curl_init($this->base.$path);
        curl_setopt_array($http, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_SLASHES),
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_PROXY => '',
            CURLOPT_NOSIGNAL => true,
            CURLOPT_CONNECTTIMEOUT_MS => min(100, $timeoutMs),
            CURLOPT_TIMEOUT_MS => $timeoutMs,
        ] + ($this->socket !== '' ? [CURLOPT_UNIX_SOCKET_PATH => $this->socket] : []));
        $response = curl_exec($http);
        $status = curl_getinfo($http, CURLINFO_RESPONSE_CODE);
        if (!is_string($response) || $status < 200 || $status >= 300) {
            return null;
        }
        $data = json_decode($response, true);
        return is_array($data) ? $data : [];
    }
}
