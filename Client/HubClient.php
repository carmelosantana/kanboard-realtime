<?php

namespace Kanboard\Plugin\Realtime\Client;

/**
 * Talks to the joist-events control API. The URL is either unix:///path/to/control.sock
 * (the hub's own socket) or http(s)://host[:port][/prefix] (a proxy in front of it, which
 * checks the secret, sent as "Authorization: Bearer <secret>"). Every failure returns null.
 */
final class HubClient
{
    private string $socket = '';
    private string $base;

    public function __construct(string $url, private readonly string $secret)
    {
        if (str_starts_with($url, 'unix://')) {
            $this->socket = substr($url, strlen('unix://'));
            $this->base = 'http://hub';
        } else {
            $this->base = rtrim($url, '/');
        }
    }

    public function post(string $path, array $body, int $timeoutMs): ?array
    {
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
