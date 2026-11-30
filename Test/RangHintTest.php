<?php

require_once 'tests/units/Base.php';
require_once __DIR__.'/Fakes.php';

use ChatParts\Model\Participant;
use ChatParts\Model\Part\TextPart;
use Kanboard\Core\Plugin\SchemaHandler;
use Kanboard\Core\Security\Role;
use Kanboard\Event\GenericEvent;
use Kanboard\Plugin\AgentChat\Model\MessageModel;
use Kanboard\Plugin\AgentChat\Model\RoomModel;
use Kanboard\Plugin\Agents\Model\AgentTable;
use Kanboard\Plugin\Realtime\Client\HubClient;
use Kanboard\Plugin\Realtime\Plugin;
use KanboardTests\units\Base;
use RealtimeTests\FakeHub;
use RealtimeTests\RecordingLogger;

/** Rang hints: {type:"rang", user_id, room} to the rung user's channel, after the response, never the text. */
final class RangHintTest extends Base
{
    private const SENTINEL = 'SENTINEL-body-7f3a91';

    private FakeHub $hub;
    private RecordingLogger $log;

    protected function setUp(): void
    {
        parent::setUp();
        $this->hub = new FakeHub();
        $this->log = new RecordingLogger();
        unset($this->container['logger']);
        $this->container['logger'] = $this->log;
        (new Plugin($this->container))->initialize();
        unset($this->container['realtimeHub']);
        $this->container['realtimeHub'] = $this->hub;
    }

    private function ring(string $room, array $userIds): void
    {
        $this->container['dispatcher']->dispatch(new GenericEvent(['room' => $room, 'user_ids' => $userIds]), Plugin::RANG_EVENT);
    }

    private static function hint(int $userId, string $room): array
    {
        return ['user' => 'kb:'.$userId, 'type' => 'rang', 'data' => ['type' => 'rang', 'user_id' => $userId, 'room' => $room]];
    }

    public function testRingPublishesOneExactHintPerRecipientAfterTheResponse(): void
    {
        // Mutations: publish during the request, add a field (text, body), publish to a topic, send twice.
        $this->ring('project:7', [5]);
        self::assertSame([], $this->hub->calls, 'nothing is sent during the request');

        $this->container['realtimePublisher']->flush();
        self::assertSame([['/v1/publish', self::hint(5, 'project:7'), 50]], $this->hub->calls);

        $this->container['realtimePublisher']->flush();
        self::assertCount(1, $this->hub->calls, 'each hint is sent once');
    }

    public function testOneRingToSeveralAgentsReachesEachChannelOnce(): void
    {
        $this->ring('project:3', [4, 9, 4]);
        $this->container['realtimePublisher']->flush();
        self::assertSame(['kb:4', 'kb:9'], array_map(static fn ($c) => $c[1]['user'], $this->hub->calls));
    }

    public function testUnconfiguredHubQueuesNoRangHint(): void
    {
        // Mutation: queue regardless and let the flush find no hub.
        unset($this->container['realtimeHub']);
        $this->container['realtimeHub'] = null;
        $this->ring('project:7', [5]);
        unset($this->container['realtimeHub']);
        $this->container['realtimeHub'] = $this->hub;
        $this->container['realtimePublisher']->flush();
        self::assertSame([], $this->hub->calls);
    }

    public function testMalformedRingsPublishNothing(): void
    {
        $this->ring('dm:1', [5]);
        $this->ring('project:x', [5]);
        $this->ring('project:2', [0, -1, '5', null]);
        $this->container['dispatcher']->dispatch(new GenericEvent(['room' => 'project:2']), Plugin::RANG_EVENT);
        $this->container['realtimePublisher']->flush();
        self::assertSame([], $this->hub->calls);
    }

    public function testAgentChatRingPublishesTheHintWithoutTheMessageBody(): void
    {
        if (! class_exists(MessageModel::class) || ! class_exists(AgentTable::class)) {
            self::markTestSkipped('AgentChat and Agents are not installed beside Realtime');
        }
        require_once dirname((new ReflectionClass(MessageModel::class))->getFileName(), 2).'/vendor-chatparts/autoload.php';
        (new SchemaHandler($this->container))->loadSchema('AgentChat');
        $id = match (DB_DRIVER) {
            'mysql' => 'INT NOT NULL AUTO_INCREMENT PRIMARY KEY',
            'postgres' => 'SERIAL PRIMARY KEY',
            default => 'INTEGER PRIMARY KEY',
        };
        $this->container['db']->getConnection()->exec("CREATE TABLE IF NOT EXISTS agents (id $id, owner_user_id INTEGER NOT NULL, agent_user_id INTEGER NOT NULL UNIQUE, kind VARCHAR(20) NOT NULL, created_at INTEGER NOT NULL)");

        $project = (int) $this->container['projectModel']->create(['name' => 'Chat']);
        $member = function (string $name) use ($project): int {
            $userId = (int) $this->container['userModel']->create(['username' => $name]);
            $this->container['projectUserRoleModel']->addUser($project, $userId, Role::PROJECT_MEMBER);
            return $userId;
        };
        $human = $member('human');
        $agent = $member('agent');
        (new AgentTable($this->container))->adopt($human, $agent, 'codex');
        $room = (int) (new RoomModel($this->container))->forProject($project)['id'];

        $saved = (new MessageModel($this->container))->createWithRings(
            $room, new Participant('human', (string) $human, 'human'), [new TextPart('t', '@agent '.self::SENTINEL)]
        );
        self::assertSame([$agent], $saved['rang']);
        self::assertSame([], $this->hub->calls, 'nothing is sent during the request');

        $this->container['realtimePublisher']->flush();
        self::assertSame([['/v1/publish', self::hint($agent, 'project:'.$project), 50]], $this->hub->calls);
        self::assertStringNotContainsString(self::SENTINEL, json_encode($this->hub->calls));
    }

    public function testThrowingHubIsLoggedAndNeverRaised(): void
    {
        // Mutation: let the exception bubble out of the flush.
        $this->hub->throw = true;
        $this->ring('project:1', [2]);
        $this->container['realtimePublisher']->flush();
        self::assertCount(1, $this->hub->calls);
        self::assertCount(1, $this->log->errors());
        self::assertStringContainsString('hub exploded', $this->log->errors()[0]);
    }

    public function testUnreachableHubGivesUpWithinItsBudgetAndLogs(): void
    {
        // A listener that accepts connections but never answers: only the 50 ms timeout ends the call.
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        self::assertNotFalse($server, $error);
        $address = stream_socket_get_name($server, false);
        unset($this->container['realtimeHub']);
        $this->container['realtimeHub'] = new HubClient('http://'.$address, '');

        $this->ring('project:1', [2]);
        $this->ring('project:1', [3]);
        $started = microtime(true);
        $this->container['realtimePublisher']->flush();
        $elapsed = microtime(true) - $started;
        fclose($server);

        self::assertLessThan(0.4, $elapsed, 'two hints, each capped at 50 ms');
        self::assertCount(2, $this->log->errors());
        self::assertStringContainsString('kb:2', $this->log->errors()[0]);
    }

    public function testMissingSocketIsLoggedNotRaised(): void
    {
        unset($this->container['realtimeHub']);
        $this->container['realtimeHub'] = new HubClient('unix:///nonexistent/joist-events/control.sock', '');
        $this->ring('project:1', [2]);
        $this->container['realtimePublisher']->flush();
        self::assertCount(1, $this->log->errors());
    }
}
