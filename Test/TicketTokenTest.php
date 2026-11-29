<?php

require_once 'tests/units/Base.php';
require_once __DIR__.'/Fakes.php';

use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Http\Response;
use Kanboard\Core\Security\Role;
use Kanboard\Model\UserModel;
use Kanboard\Plugin\Realtime\Controller\TicketController;
use Kanboard\Plugin\Realtime\Plugin;
use KanboardTests\units\Base;
use RealtimeTests\FakeHub;

/** POST /realtime/ticket with a personal token: a ticket for that user's own channel, no topics. */
final class TicketTokenTest extends Base
{
    private FakeHub $hub;
    private int $agent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->hub = new FakeHub();
        (new Plugin($this->container))->initialize();
        unset($this->container['realtimeHub']);
        $this->container['realtimeHub'] = $this->hub;
        $_SESSION = [];
        $this->agent = (int) (new UserModel($this->container))->create(['username' => 'agent-a', 'role' => Role::APP_USER]);
        $this->container['db']->table(UserModel::TABLE)->eq('id', $this->agent)->update(['api_access_token' => 'tok-agent-a']);
        $project = (int) $this->container['projectModel']->create(['name' => 'P']);
        $this->container['projectUserRoleModel']->addUser($project, $this->agent, Role::PROJECT_MEMBER);
    }

    private function post(?string $authorization, string $method = 'POST'): Response
    {
        $server = ['REQUEST_METHOD' => $method, 'REQUEST_URI' => '/realtime/ticket'];
        if ($authorization !== null) {
            $server['HTTP_AUTHORIZATION'] = $authorization;
        }
        unset($this->container['request'], $this->container['response']);
        $this->container['request'] = new Request($this->container, $server, [], []);
        $this->container['response'] = $this->createMock(Response::class);
        $this->container['response']->method('withHeader')->willReturnSelf();
        return $this->container['response'];
    }

    private static function basic(string $user, string $token): string
    {
        return 'Basic '.base64_encode("$user:$token");
    }

    public function testPersonalTokenMintsATicketForTheUsersChannelOnly(): void
    {
        // Mutations: grant the user's projects, mint for the username, or demand a CSRF token.
        $this->post(self::basic('agent-a', 'tok-agent-a'))
            ->expects(self::once())->method('json')->with(['ticket' => 'T1', 'topics' => []], 200);
        (new TicketController($this->container))->ticket();
        self::assertSame([['/v1/tickets', ['user' => 'kb:'.$this->agent, 'role' => 'app-user', 'topics' => []], 1000]], $this->hub->calls);
    }

    public function testWrongOrMissingTokenGets401AndNoTicket(): void
    {
        foreach ([
            self::basic('agent-a', 'wrong'),
            self::basic('agent-a', ''),
            self::basic('nobody', 'tok-agent-a'),
            'Basic not-base64!',
            'Bearer tok-agent-a',
        ] as $authorization) {
            $this->post($authorization)->expects(self::once())->method('json')->with(['error' => 'Unauthorized'], 401);
            (new TicketController($this->container))->ticket();
        }
        self::assertSame([], $this->hub->calls);
    }

    public function testInactiveOrLockedUserGetsNoTicket(): void
    {
        $this->container['db']->table(UserModel::TABLE)->eq('id', $this->agent)->update(['is_active' => 0]);
        $this->post(self::basic('agent-a', 'tok-agent-a'))->expects(self::once())->method('json')->with(['error' => 'Unauthorized'], 401);
        (new TicketController($this->container))->ticket();

        $this->container['db']->table(UserModel::TABLE)->eq('id', $this->agent)->update(['is_active' => 1]);
        $this->container['userLockingModel']->lock('agent-a', 15);
        $this->post(self::basic('agent-a', 'tok-agent-a'))->expects(self::once())->method('json')->with(['error' => 'Unauthorized'], 401);
        (new TicketController($this->container))->ticket();
        self::assertSame([], $this->hub->calls);
    }

    public function testFailedTokensCountTowardsTheLockout(): void
    {
        $this->post(self::basic('agent-a', 'wrong'));
        (new TicketController($this->container))->ticket();
        self::assertSame(1, (int) $this->container['userLockingModel']->getFailedLogin('agent-a'));
    }

    public function testGetIsRefused(): void
    {
        $this->post(self::basic('agent-a', 'tok-agent-a'), 'GET')->expects(self::never())->method('json');
        $this->expectException(AccessForbiddenException::class);
        (new TicketController($this->container))->ticket();
    }

    public function testHubDownIsA503(): void
    {
        $this->hub->fail = true;
        $this->post(self::basic('agent-a', 'tok-agent-a'))
            ->expects(self::once())->method('json')->with(['error' => 'Realtime hub unavailable'], 503);
        (new TicketController($this->container))->ticket();
    }
}
