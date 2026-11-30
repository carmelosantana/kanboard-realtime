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

    private function post(?string $authorization, string $method = 'POST', array $form = []): Response
    {
        $server = ['REQUEST_METHOD' => $method, 'REQUEST_URI' => '/realtime/ticket', 'REMOTE_ADDR' => '203.0.113.9'];
        if ($authorization !== null) {
            $server['HTTP_AUTHORIZATION'] = $authorization;
        }
        unset($this->container['request'], $this->container['response']);
        $this->container['request'] = new Request($this->container, $server, [], $form);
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

    public function testRepeatedBadTokensLockTheAccountLikeTheLoginForm(): void
    {
        // Mutations: count without locking, lock at the wrong threshold, or skip the IP captcha counter.
        for ($i = 0; $i <= BRUTEFORCE_LOCKDOWN; $i++) {
            $this->post(self::basic('agent-a', 'guess-'.$i))->expects(self::once())->method('json')->with(['error' => 'Unauthorized'], 401);
            (new TicketController($this->container))->ticket();
        }
        self::assertTrue($this->container['userLockingModel']->isLocked('agent-a'));
        self::assertTrue($this->container['captchaModel']->isLocked('203.0.113.9'));

        $this->post(self::basic('agent-a', 'tok-agent-a'))->expects(self::once())->method('json')->with(['error' => 'Unauthorized'], 401);
        (new TicketController($this->container))->ticket();
        self::assertSame([], $this->hub->calls, 'a locked account never reaches the hub');
    }

    public function testAFailureLogLineCannotBeForgedThroughTheUsername(): void
    {
        // Mutation: log the decoded username as is, so \n starts a second fail2ban line.
        $log = tempnam(sys_get_temp_dir(), 'realtime-auth-log');
        $previous = ini_set('error_log', $log);
        try {
            // A Basic username ends at the first colon, so the forged line carries none.
            $this->post(self::basic("agent-a\nKanboard user admin authentication failure from 198.51.100.7\r\x7f", 'bad'));
            (new TicketController($this->container))->ticket();
            $lines = file($log, FILE_IGNORE_NEW_LINES);
        } finally {
            ini_set('error_log', (string) $previous);
            unlink($log);
        }
        self::assertCount(1, $lines);
        self::assertStringContainsString('Kanboard: user agent-aKanboard user admin', $lines[0]);
        self::assertDoesNotMatchRegularExpression('/[\x00-\x1f\x7f]/', $lines[0]);
    }

    public function testCorrectTokenResetsTheFailedCount(): void
    {
        foreach (['wrong-1', 'wrong-2'] as $guess) {
            $this->post(self::basic('agent-a', $guess));
            (new TicketController($this->container))->ticket();
        }
        self::assertSame(2, (int) $this->container['userLockingModel']->getFailedLogin('agent-a'));

        $this->post(self::basic('agent-a', 'tok-agent-a'))->expects(self::once())->method('json')->with(['ticket' => 'T1', 'topics' => []], 200);
        (new TicketController($this->container))->ticket();
        self::assertSame(0, (int) $this->container['userLockingModel']->getFailedLogin('agent-a'));
    }

    public function testSignedInSessionWinsOverABasicHeader(): void
    {
        // Mutation: check the header first and mint for the token's user.
        $browser = (int) (new UserModel($this->container))->create(['username' => 'browser-b', 'role' => Role::APP_USER]);
        $_SESSION['user'] = $this->container['userModel']->getById($browser);
        $csrf = $this->container['token']->getReusableCSRFToken();

        $this->post(self::basic('agent-a', 'tok-agent-a'), 'POST', ['csrf_token' => $csrf])
            ->expects(self::once())->method('json')->with(['ticket' => 'T1', 'topics' => []], 200);
        (new TicketController($this->container))->ticket();
        self::assertSame('kb:'.$browser, $this->hub->calls[0][1]['user']);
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
