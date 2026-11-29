<?php

namespace RealtimeTests;

use Psr\Log\AbstractLogger;

/** Records hub calls; can be told to fail like a dead socket, or to throw. */
final class FakeHub
{
    public array $calls = [];
    public bool $fail = false;
    public bool $throw = false;

    public function post(string $path, array $body, int $timeoutMs): ?array
    {
        $this->calls[] = [$path, $body, $timeoutMs];
        if ($this->throw) {
            throw new \RuntimeException('hub exploded');
        }
        if ($this->fail) {
            return null;
        }
        return $path === '/v1/tickets' ? ['ticket' => 'T1', 'expires_in' => 30] : ['id' => 'e-1'];
    }
}

final class RecordingLogger extends AbstractLogger
{
    public array $records = [];

    public function log($level, $message, array $context = []): void
    {
        $this->records[] = [$level, (string) $message];
    }

    public function errors(): array
    {
        return array_values(array_map(
            static fn ($r) => $r[1],
            array_filter($this->records, static fn ($r) => in_array($r[0], ['error', 'warning'], true))
        ));
    }
}
