<?php

namespace Kanboard\Plugin\Realtime\Publisher;

use Pimple\Container;
use Throwable;

/**
 * Queues hub messages during the request and sends them after the response has gone out
 * (frankenphp_finish_request / fastcgi_finish_request in a shutdown function), each with a
 * 50 ms budget. A slow, dead or broken hub is logged and costs the user nothing.
 *
 * Two kinds: board events to "project:<id>" topics, and rang hints to one user's channel.
 * A rang hint is exactly {type:"rang", user_id, room}: never message text.
 */
final class HubPublisher
{
    public const TIMEOUT_MS = 50;

    private array $queue = [];
    private bool $scheduled = false;

    public function __construct(private readonly Container $container)
    {
    }

    public function queue(string $type, mixed $event): void
    {
        $task = $event['task'] ?? [];
        $projectId = $task['project_id'] ?? ($event['project_id'] ?? null);
        if (!$projectId) {
            return;
        }
        $changes = $event['changes'] ?? [];
        $data = [
            'task_id' => (int) ($task['id'] ?? $event['task_id'] ?? 0),
            'column_id' => (int) ($task['column_id'] ?? 0),
            'swimlane_id' => (int) ($task['swimlane_id'] ?? 0),
            'position' => (int) ($task['position'] ?? 0),
            'actor' => (int) $this->container['userSession']->getId(),
        ];
        if (isset($changes['src_column_id'])) {
            $data['src_column_id'] = (int) $changes['src_column_id'];
        }
        if (isset($event['comment']['id'])) {
            $data['comment_id'] = (int) $event['comment']['id'];
        }
        $this->push(['topic' => 'project:'.$projectId, 'type' => $type, 'data' => $data]);
    }

    /** @param mixed $userIds the rung Kanboard user ids; anything but positive ints is dropped */
    public function rang(mixed $room, mixed $userIds): void
    {
        if (!is_string($room) || !preg_match('/^project:[1-9][0-9]*$/D', $room) || !is_array($userIds)) {
            return;
        }
        $ids = array_unique(array_filter($userIds, static fn ($id) => is_int($id) && $id > 0));
        foreach ($ids as $userId) {
            $this->push([
                'user' => 'kb:'.$userId,
                'type' => 'rang',
                'data' => ['type' => 'rang', 'user_id' => $userId, 'room' => $room],
            ]);
        }
    }

    private function push(array $message): void
    {
        if ($this->container['realtimeHub'] === null) {
            return;
        }
        $this->queue[] = $message;
        if (!$this->scheduled) {
            $this->scheduled = true;
            register_shutdown_function([$this, 'afterResponse']);
        }
    }

    public function afterResponse(): void
    {
        if (function_exists('frankenphp_finish_request')) {
            frankenphp_finish_request();
        } elseif (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }
        $this->flush();
    }

    public function flush(): void
    {
        $queue = $this->queue;
        $this->queue = [];
        $hub = $this->container['realtimeHub'];
        foreach ($queue as $message) {
            $to = $message['topic'] ?? $message['user'];
            try {
                if ($hub?->post('/v1/publish', $message, self::TIMEOUT_MS) === null) {
                    $this->container['logger']->error("Realtime: hub did not accept {$message['type']} for $to");
                }
            } catch (Throwable $error) {
                $this->container['logger']->error("Realtime: publishing {$message['type']} for $to failed: ".$error->getMessage());
            }
        }
    }
}
