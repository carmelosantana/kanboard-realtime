<?php

namespace Kanboard\Plugin\Realtime;

use Kanboard\Core\Plugin\Base;
use Kanboard\Core\Security\Role;
use Kanboard\Model\CommentModel;
use Kanboard\Model\TaskModel;
use Kanboard\Plugin\Realtime\Client\HubClient;
use Kanboard\Plugin\Realtime\Publisher\HubPublisher;

/**
 * Live board updates and agent wake hints through the joist-events hub, using only plugin
 * hooks: listeners queue hub messages that are sent after the response, a controller mints
 * single-use stream tickets, and a script refreshes the open board. No PHP request ever
 * holds a stream open.
 *
 * Settings: agentchat_hub_url (unix:///path/control.sock or http(s)://proxy; empty = off)
 * and agentchat_hub_secret (Bearer token for a proxied control endpoint).
 * REALTIME_STREAM_BASE: the path the reverse proxy sends to the hub's stream socket (default /realtime).
 */
final class Plugin extends Base
{
    public const VERSION = '0.1.0';

    /** AgentChat dispatches this with {room: "project:<id>", user_ids: list<int>} for each post that rings. */
    public const RANG_EVENT = 'agentchat.rang';

    public const EVENTS = [
        TaskModel::EVENT_CREATE => 'task.created',
        TaskModel::EVENT_UPDATE => 'task.updated',
        TaskModel::EVENT_CLOSE => 'task.closed',
        TaskModel::EVENT_OPEN => 'task.opened',
        TaskModel::EVENT_MOVE_COLUMN => 'task.moved',
        TaskModel::EVENT_MOVE_POSITION => 'task.moved',
        TaskModel::EVENT_MOVE_SWIMLANE => 'task.moved',
        CommentModel::EVENT_CREATE => 'comment.created',
        CommentModel::EVENT_UPDATE => 'comment.updated',
    ];

    public function initialize()
    {
        $this->container['realtimeHub'] = static function ($c): ?HubClient {
            $url = (string) $c['configModel']->get('agentchat_hub_url', '');
            return $url === '' ? null : new HubClient($url, (string) $c['configModel']->get('agentchat_hub_secret', ''), $c['logger']);
        };
        $this->container['realtimePublisher'] = static fn ($c) => new HubPublisher($c);

        foreach (self::EVENTS as $event => $type) {
            $this->dispatcher->addListener($event, function ($payload) use ($type) {
                $this->container['realtimePublisher']->queue($type, $payload);
            });
        }
        $this->dispatcher->addListener(self::RANG_EVENT, function ($event) {
            $this->container['realtimePublisher']->rang($event['room'], $event['user_ids']);
        });

        $this->applicationAccessMap->add('TicketController', 'ticket', Role::APP_PUBLIC);
        $this->route->addRoute('/realtime/ticket', 'TicketController', 'ticket', 'Realtime');
        $this->hook->on('template:layout:js', ['template' => 'plugins/Realtime/Assets/realtime.js']);
        // No hub configured: no config element, so the script asks for no ticket (an unconfigured
        // install makes no request and logs nothing in the console).
        $container = $this->container;
        $this->template->hook->attachCallable('template:layout:bottom', 'Realtime:config', static fn () => [
            'enabled' => $container['realtimeHub'] !== null,
            'base' => getenv('REALTIME_STREAM_BASE') ?: '/realtime',
            'mode' => getenv('REALTIME_MODE') === 'sse' ? 'sse' : 'ws',
        ]);
    }

    public function getPluginName()
    {
        return 'Realtime';
    }

    public function getPluginDescription()
    {
        return 'Live board updates and agent wake hints through the joist-events hub, without polling.';
    }

    public function getPluginAuthor()
    {
        return 'Carmelo Santana';
    }

    public function getPluginVersion()
    {
        return self::VERSION;
    }

    public function getPluginLicense()
    {
        return 'MIT';
    }

    public function getPluginHomepage()
    {
        return 'https://github.com/carmelosantana/kanboard-realtime';
    }

    public function getCompatibleVersion()
    {
        return '>=1.2.49';
    }
}
