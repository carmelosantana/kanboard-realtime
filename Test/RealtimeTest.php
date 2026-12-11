<?php

require_once 'tests/units/Base.php';
require_once __DIR__.'/Fakes.php';

use KanboardTests\units\Base;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Http\Response;
use Kanboard\Core\Security\Role;
use Kanboard\Model\ProjectModel;
use Kanboard\Model\ProjectUserRoleModel;
use Kanboard\Model\TaskCreationModel;
use Kanboard\Model\TaskPositionModel;
use Kanboard\Model\UserModel;
use Kanboard\Plugin\Realtime\Controller\TicketController;
use Kanboard\Plugin\Realtime\Plugin;
use RealtimeTests\FakeHub;

/** Board events and browser tickets, ported from the floorboard-proto-events prototype. */
final class RealtimeTest extends Base
{
    private FakeHub $hub;

    protected function setUp(): void
    {
        parent::setUp();
        $this->hub = new FakeHub();
        (new Plugin($this->container))->initialize();
        unset($this->container['realtimeHub']);
        $this->container['realtimeHub'] = $this->hub;
        $_SESSION['user'] = $this->container['userModel']->getById(1);
    }

    private function boardWithTask(): array
    {
        $projectId = (new ProjectModel($this->container))->create(['name' => 'Board']);
        $taskId = (new TaskCreationModel($this->container))->create(['project_id' => $projectId, 'title' => 'T', 'column_id' => 1]);
        return [$projectId, $taskId];
    }

    public function testTaskEventsQueueUntilFlushThenPublishToTheProjectTopic(): void
    {
        // Mutations: publish inside the request (before flush), publish to a
        // user instead of the project topic, or drop the destination column.
        [$projectId, $taskId] = $this->boardWithTask();
        $publisher = $this->container['realtimePublisher'];
        $publisher->flush();
        $this->hub->calls = [];

        (new TaskPositionModel($this->container))->movePosition($projectId, $taskId, 2, 1, 0);
        self::assertSame([], $this->hub->calls, 'nothing is sent during the request');

        $publisher->flush();
        self::assertCount(1, $this->hub->calls);
        [$path, $body, $timeout] = $this->hub->calls[0];
        self::assertSame('/v1/publish', $path);
        self::assertSame('project:'.$projectId, $body['topic']);
        self::assertSame('task.moved', $body['type']);
        self::assertSame($taskId, $body['data']['task_id']);
        self::assertSame(2, (int) $body['data']['column_id']);
        self::assertSame(1, (int) $body['data']['src_column_id']);
        self::assertSame(1, $body['data']['actor']);
        self::assertSame(50, $timeout, 'publishing gives up after 50 ms');
        $publisher->flush();
        self::assertCount(1, $this->hub->calls, 'flush sends each event once');
    }

    public function testCreateUpdateAndCommentArePublished(): void
    {
        [$projectId, $taskId] = $this->boardWithTask();
        $this->container['taskModificationModel']->update(['id' => $taskId, 'title' => 'Renamed']);
        $this->container['commentModel']->create(['task_id' => $taskId, 'user_id' => 1, 'comment' => 'hi']);
        $this->container['realtimePublisher']->flush();
        $types = array_map(static fn ($call) => $call[1]['type'], $this->hub->calls);
        self::assertSame(['task.created', 'task.updated', 'comment.created'], $types);
        foreach ($this->hub->calls as [, $body]) {
            self::assertSame('project:'.$projectId, $body['topic']);
            self::assertArrayNotHasKey('comment', $body['data'], 'payloads carry ids, not content');
        }
    }

    public function testDeadHubNeverBreaksTheRequest(): void
    {
        // Mutation: throw or retry when the hub is unreachable.
        $this->hub->fail = true;
        [$projectId, $taskId] = $this->boardWithTask();
        (new TaskPositionModel($this->container))->movePosition($projectId, $taskId, 2, 1, 0);
        $this->container['realtimePublisher']->flush();
        self::assertCount(2, $this->hub->calls); // created + moved, each tried once
    }

    public function testUnconfiguredHubQueuesNothing(): void
    {
        unset($this->container['realtimeHub']);
        $this->container['realtimeHub'] = null;
        $this->boardWithTask();
        $this->container['realtimePublisher']->flush();
        self::assertSame([], $this->hub->calls);
    }

    public function testUnconfiguredHubRendersNoClientConfigSoThePageAsksForNoTicket(): void
    {
        // Mutation: render the config element whatever the hub setting (every board page then
        // posts /realtime/ticket and logs a 503 in the console).
        $html = fn (): string => $this->container['template']->hook->render('template:layout:bottom');
        self::assertStringContainsString('id="realtime-config"', $html());

        unset($this->container['realtimeHub']);
        $this->container['realtimeHub'] = null;
        self::assertStringNotContainsString('realtime-config', $html());
    }

    private function request(string $method, array $form): void
    {
        unset($this->container['request'], $this->container['response']);
        $this->container['request'] = new Request($this->container, ['REQUEST_METHOD' => $method, 'REQUEST_URI' => '/'], [], $form);
        $this->container['response'] = $this->createMock(Response::class);
    }

    public function testTicketGrantsOnlyTheUsersProjects(): void
    {
        // Mutations: mint on GET, skip CSRF, grant every project, or mint for
        // the session's username instead of a stable id.
        $projects = new ProjectModel($this->container);
        $mine = $projects->create(['name' => 'Mine']);
        $other = $projects->create(['name' => 'Other']);
        $userId = (new UserModel($this->container))->create(['username' => 'bob', 'password' => 'secret1234']);
        (new ProjectUserRoleModel($this->container))->addUser($mine, $userId, Role::PROJECT_MEMBER);
        $_SESSION['user'] = $this->container['userModel']->getById($userId);
        $csrf = $this->container['token']->getReusableCSRFToken();

        foreach ([['GET', ['csrf_token' => $csrf]], ['POST', []]] as [$method, $form]) {
            $this->request($method, $form);
            $this->container['response']->expects(self::never())->method('json');
            try {
                (new TicketController($this->container))->ticket();
                self::fail('expected 403');
            } catch (AccessForbiddenException) {
            }
        }
        self::assertSame([], $this->hub->calls);

        $this->request('POST', ['csrf_token' => $csrf]);
        $this->container['response']->method('withHeader')->willReturnSelf();
        $this->container['response']->expects(self::once())->method('json')
            ->with(['ticket' => 'T1', 'topics' => ['project:'.$mine]], 200);
        (new TicketController($this->container))->ticket();
        self::assertSame([['/v1/tickets', ['user' => 'kb:'.$userId, 'role' => 'app-user', 'topics' => ['project:'.$mine]], 1000]], $this->hub->calls);
        self::assertNotContains('project:'.$other, $this->hub->calls[0][1]['topics']);
    }

    public function testAnonymousBrowserGetsNoTicket(): void
    {
        // The route is public so tokens can reach it; a session-less browser must not mint.
        $_SESSION = [];
        $this->request('POST', ['csrf_token' => 'x']);
        $this->container['response']->expects(self::once())->method('json')->with(['error' => 'Unauthorized'], 401);
        (new TicketController($this->container))->ticket();
        self::assertSame([], $this->hub->calls);
    }

    public function testTicketFailureIsA503NotAnException(): void
    {
        $this->hub->fail = true;
        $this->request('POST', ['csrf_token' => $this->container['token']->getReusableCSRFToken()]);
        $this->container['response']->method('withHeader')->willReturnSelf();
        $this->container['response']->expects(self::once())->method('json')->with(['error' => 'Realtime hub unavailable'], 503);
        (new TicketController($this->container))->ticket();
    }

    public function testTicketRouteIsRealtimeTicket(): void
    {
        $this->container['route']->enable();
        (new Plugin($this->container))->initialize();
        self::assertSame(
            'realtime/ticket',
            $this->container['route']->findUrl('TicketController', 'ticket', [], 'Realtime')
        );
    }

    public function testClientTest(): void
    {
        exec('command -v node', $found, $missing);
        if ($missing !== 0) {
            self::markTestSkipped('node is not on PATH: Assets/realtime.js tests need Node.js');
        }
        exec('node '.escapeshellarg(__DIR__.'/realtime.test.js').' 2>&1', $output, $status);
        self::assertSame(0, $status, implode("\n", $output));
    }
}
