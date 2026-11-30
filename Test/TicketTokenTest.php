<?php

require_once 'tests/units/Base.php';
require_once __DIR__.'/Fakes.php';

use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Http\Response;
use Kanboard\Core\Security\Role;
use Kanboard\Core\Plugin\SchemaHandler;
use Kanboard\Model\UserModel;
use Kanboard\Plugin\Realtime\Model\TicketThrottle;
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
        (new SchemaHandler($this->container))->loadSchema('Realtime');
        unset($this->container['realtimeHub']);
        $this->container['realtimeHub'] = $this->hub;
        $_SESSION = [];
        $this->agent = (int) (new UserModel($this->container))->create(['username' => 'agent-a', 'role' => Role::APP_USER]);
        $this->container['db']->table(UserModel::TABLE)->eq('id', $this->agent)->update(['api_access_token' => 'tok-agent-a']);
        $project = (int) $this->container['projectModel']->create(['name' => 'P']);
        $this->container['projectUserRoleModel']->addUser($project, $this->agent, Role::PROJECT_MEMBER);
    }

    private function post(?string $authorization, string $method = 'POST', array $form = [], string $ip = '203.0.113.9', string $forwardedFor = ''): Response
    {
        $server = ['REQUEST_METHOD' => $method, 'REQUEST_URI' => '/realtime/ticket', 'REMOTE_ADDR' => $ip, 'HTTP_X_FORWARDED_FOR' => $forwardedFor];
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

    /** One call's json() arguments. */
    private function answer(?string $authorization, string $ip, string $forwardedFor = ''): array
    {
        $got = [];
        $this->post($authorization, 'POST', [], $ip, $forwardedFor)->method('json')->willReturnCallback(static function (...$args) use (&$got) {
            $got = $args;
        });
        (new TicketController($this->container))->ticket();
        return $got;
    }

    public function testBadTokensNeverTouchTheUsersWebLoginState(): void
    {
        // Mutation: count, lock or captcha-charge a token failure; any of them lets strangers lock a user out.
        $captcha = $this->container['configModel']->getOption('captcha_data', '{}');
        for ($i = 0; $i < 20; ++$i) {
            // One failure per IP, so every attempt reaches the token check.
            self::assertSame([['error' => 'Unauthorized'], 401], $this->answer(self::basic('agent-a', 'wrong'), '198.51.100.'.($i + 1)));
        }
        self::assertSame(0, (int) $this->container['userLockingModel']->getFailedLogin('agent-a'));
        self::assertFalse($this->container['userLockingModel']->isLocked('agent-a'));
        self::assertSame($captcha, $this->container['configModel']->getOption('captcha_data', '{}'));
        self::assertSame([['ticket' => 'T1', 'topics' => []], 200], $this->answer(self::basic('agent-a', 'tok-agent-a'), '203.0.113.9'));
    }

    public function testBruteForceFromOneIpIsThrottledBeforeTheRightToken(): void
    {
        // Mutations: no throttle, a throttle checked after the token, or one keyed on the username alone.
        self::assertLessThan(BRUTEFORCE_LOCKDOWN, TicketThrottle::IP_USER_LIMIT);
        self::assertLessThan(BRUTEFORCE_LOCKDOWN, TicketThrottle::IP_LIMIT);
        for ($i = 0; $i < TicketThrottle::IP_USER_LIMIT; ++$i) {
            self::assertSame(401, $this->answer(self::basic('agent-a', 'guess-'.$i), '203.0.113.9')[1]);
        }
        self::assertSame([['error' => 'Too many attempts'], 429], $this->answer(self::basic('agent-a', 'guess-x'), '203.0.113.9'));
        self::assertSame([['error' => 'Too many attempts'], 429], $this->answer(self::basic('agent-a', 'tok-agent-a'), '203.0.113.9'));
        self::assertSame([], $this->hub->calls, 'the right token from the throttled IP never reaches the hub');

        // Per IP and IP+username, never per username alone: the user still works from elsewhere.
        self::assertSame(200, $this->answer(self::basic('agent-a', 'tok-agent-a'), '203.0.113.10')[1]);
    }

    public function testOneIpIsThrottledAcrossUsernames(): void
    {
        for ($i = 0; $i < TicketThrottle::IP_LIMIT; ++$i) {
            self::assertSame(401, $this->answer(self::basic('user-'.$i, 'wrong'), '203.0.113.9')[1]);
        }
        self::assertSame(429, $this->answer(self::basic('agent-a', 'tok-agent-a'), '203.0.113.9')[1]);
    }

    public function testRotatingForwardedForDoesNotEscapeTheThrottle(): void
    {
        // Mutation: key on Kanboard's getIpAddress, which trusts the left-most X-Forwarded-For.
        for ($i = 0; $i < TicketThrottle::IP_USER_LIMIT; ++$i) {
            self::assertSame(401, $this->answer(self::basic('agent-a', 'guess-'.$i), '203.0.113.9', '198.51.100.'.($i + 1))[1]);
        }
        self::assertSame(429, $this->answer(self::basic('agent-a', 'tok-agent-a'), '203.0.113.9', '198.51.100.99')[1]);
    }

    public function testIpv4MappedAndPlainAddressesShareABucket(): void
    {
        foreach (['::ffff:203.0.113.9', '203.0.113.9', '::ffff:203.0.113.9'] as $i => $ip) {
            self::assertSame(401, $this->answer(self::basic('agent-a', 'guess-'.$i), $ip)[1]);
        }
        self::assertSame(429, $this->answer(self::basic('agent-a', 'tok-agent-a'), '203.0.113.9')[1]);
    }

    private function throttle(): TicketThrottle
    {
        return new TicketThrottle($this->container['db']->getConnection());
    }

    public function testParallelValidCallsAreNeverRefused(): void
    {
        // Six attempts reserved at once, none verified yet: a seventh valid call still gets its ticket.
        // Mutation: count in-flight attempts as failures, which refused the fourth parallel valid call.
        $held = [];
        for ($i = 0; $i < 6; ++$i) {
            $held[] = $this->throttle()->reserve('203.0.113.9', 'agent-a');
        }
        self::assertNotContains(null, $held);
        self::assertSame(200, $this->answer(self::basic('agent-a', 'tok-agent-a'), '203.0.113.9')[1]);
        foreach ($held as $reservation) {
            $this->throttle()->release($reservation);
        }
        for ($i = 0; $i < 6; ++$i) {
            self::assertSame(200, $this->answer(self::basic('agent-a', 'tok-agent-a'), '203.0.113.9')[1]);
        }
    }

    public function testABurstOfBadTokensIsCappedThenRefused(): void
    {
        // Twenty attempts reserved at once: at most limit + in-flight cap reach verification, and once they
        // commit as failures the next attempt is refused. Mutation: check committed failures only.
        $admitted = [];
        for ($i = 0; $i < 20; ++$i) {
            $reservation = $this->throttle()->reserve('203.0.113.9', 'agent-a');
            if ($reservation !== null) {
                $admitted[] = $reservation;
            }
        }
        self::assertLessThanOrEqual(TicketThrottle::IP_USER_LIMIT + TicketThrottle::IP_USER_IN_FLIGHT, count($admitted));
        self::assertGreaterThanOrEqual(TicketThrottle::IP_USER_LIMIT, count($admitted));
        foreach ($admitted as $reservation) {
            $this->throttle()->fail($reservation);
        }
        self::assertSame(429, $this->answer(self::basic('agent-a', 'tok-agent-a'), '203.0.113.9')[1]);
        self::assertSame([], $this->hub->calls);
    }

    public function testCrashedReservationsExpire(): void
    {
        for ($i = 0; $i < TicketThrottle::IP_USER_IN_FLIGHT; ++$i) {
            self::assertNotNull($this->throttle()->reserve('203.0.113.9', 'agent-a'));
        }
        self::assertNull($this->throttle()->reserve('203.0.113.9', 'agent-a'), 'in-flight cap reached');
        $this->container['db']->table('realtime_auth_reservations')->update(['expires_at' => time() - 1]);
        self::assertSame(200, $this->answer(self::basic('agent-a', 'tok-agent-a'), '203.0.113.9')[1]);
    }

    public function testSuccessfulTicketsDoNotUseTheBudget(): void
    {
        for ($i = 0; $i < 10; ++$i) {
            self::assertSame(200, $this->answer(self::basic('agent-a', 'tok-agent-a'), '203.0.113.9')[1]);
        }
        for ($i = 0; $i < TicketThrottle::IP_USER_LIMIT; ++$i) {
            self::assertSame(401, $this->answer(self::basic('agent-a', 'guess-'.$i), '203.0.113.9')[1]);
        }
    }

    public function testAWebLockedUserLooksExactlyLikeAnUnknownOne(): void
    {
        // Mutation: refuse a locked user before charging, so it never reaches 429.
        $this->container['userLockingModel']->lock('agent-a', 15);
        for ($i = 0; $i <= TicketThrottle::IP_USER_LIMIT; ++$i) {
            self::assertSame(
                $this->answer(self::basic('ghost', 'tok-agent-a'), '203.0.113.10'),
                $this->answer(self::basic('agent-a', 'tok-agent-a'), '203.0.113.9'),
                "attempt $i"
            );
        }
        self::assertSame([], $this->hub->calls);
        self::assertSame(0, (int) $this->container['userLockingModel']->getFailedLogin('agent-a'));
    }

    public function testUnicodeVariantsOfAUsernameShareOneBucket(): void
    {
        // Mutation: key on strtolower bytes, so each variant gets fresh guesses.
        $real = (int) (new UserModel($this->container))->create(['username' => "jos\u{e9}", 'role' => Role::APP_USER]);
        $this->container['db']->table(UserModel::TABLE)->eq('id', $real)->update(['api_access_token' => 'tok-jose']);
        $series = [
            ['203.0.113.9', ["JOS\u{c9}", "jose\u{301}", "\u{ff4a}os\u{e9}"], self::basic("jos\u{e9}", 'tok-jose')],
            ['203.0.113.10', ["GH\u{d6}ST", "gho\u{308}st", "\u{ff47}h\u{f6}st"], self::basic("gh\u{f6}st", 'x')],
        ];
        $answers = [];
        foreach ($series as [$ip, $variants, $last]) {
            $statuses = [];
            foreach ($variants as $variant) {
                $statuses[] = $this->answer(self::basic($variant, 'wrong'), $ip)[1];
            }
            $statuses[] = $this->answer($last, $ip)[1];
            $answers[] = $statuses;
        }
        self::assertSame([[401, 401, 401, 429], [401, 401, 401, 429]], $answers, 'same answers whether the user exists or not');
    }

    public function testUsernamesAndTokensThatAreNotUtf8AreUnknownUsers(): void
    {
        // Postgres rejects invalid UTF-8 in a query parameter, so such a name must never reach the database: it
        // answers exactly like any unknown user (401 until the limit, then 429) and a bad-UTF-8 token is a bad token.
        for ($i = 0; $i <= TicketThrottle::IP_USER_LIMIT; ++$i) {
            $invalid = $this->answer(self::basic("agent-a\xff\xfe", 'wrong'), '203.0.113.9');
            self::assertSame($this->answer(self::basic('ghost', 'wrong'), '203.0.113.10'), $invalid, "attempt $i");
            self::assertSame($i < TicketThrottle::IP_USER_LIMIT ? 401 : 429, $invalid[1]);
        }
        self::assertSame(401, $this->answer(self::basic('agent-a', "\xff\xfe"), '203.0.113.11')[1]);
        self::assertSame(200, $this->answer(self::basic('agent-a', 'tok-agent-a'), '203.0.113.11')[1]);
        self::assertSame([['/v1/tickets', ['user' => 'kb:'.$this->agent, 'role' => 'app-user', 'topics' => []], 1000]], $this->hub->calls);
    }

    public function testNulInCredentialsIsAnUnknownUserAndNeverReachesTheDatabase(): void
    {
        // Postgres rejects NUL in text parameters; mb_check_encoding accepts it. Mutation: check only the encoding.
        for ($i = 0; $i <= TicketThrottle::IP_USER_LIMIT; ++$i) {
            $nul = $this->answer(self::basic("agent-a\0x", 'wrong'), '203.0.113.9');
            self::assertSame($this->answer(self::basic('ghost', 'wrong'), '203.0.113.10'), $nul, "attempt $i");
            self::assertSame($i < TicketThrottle::IP_USER_LIMIT ? 401 : 429, $nul[1]);
        }
        $queries = $this->queriesDuring(fn () => self::assertSame(401, $this->answer(self::basic('agent-a', "tok\0en"), '203.0.113.11')[1]));
        self::assertSame([], array_values(array_filter($queries, static fn (string $sql) => str_contains($sql, 'api_access_token'))));
        self::assertSame(0, $this->container['db']->table('realtime_auth_reservations')->count(), 'the reservation was committed, not left to lapse');
    }

    public function testAccentVariantsShareABucketWhetherOrNotTheUserExists(): void
    {
        // A MySQL accent-insensitive collation matches "jose" to an account "josé". The key strips accents for
        // every name and never looks at users. Mutation: substitute the stored username when a lookup finds one.
        self::assertTrue((new ReflectionMethod(TicketThrottle::class, 'usernameKey'))->isStatic(), 'the key cannot query users');
        $real = (int) (new UserModel($this->container))->create(['username' => "jos\u{e9}", 'role' => Role::APP_USER]);
        $this->container['db']->table(UserModel::TABLE)->eq('id', $real)->update(['api_access_token' => 'tok-jose']);
        $answers = [];
        foreach ([['203.0.113.9', 'jose', self::basic("jos\u{e9}", 'tok-jose')], ['203.0.113.10', 'ghost', self::basic("gh\u{f6}st", 'x')]] as [$ip, $plain, $last]) {
            $statuses = [];
            for ($i = 0; $i < TicketThrottle::IP_USER_LIMIT; ++$i) {
                $statuses[] = $this->answer(self::basic($plain, 'wrong'), $ip)[1];
            }
            $statuses[] = $this->answer($last, $ip)[1];
            $answers[] = $statuses;
        }
        self::assertSame([[401, 401, 401, 429], [401, 401, 401, 429]], $answers);
    }

    public function testLockedUserStillRunsTheTokenLookup(): void
    {
        // Locked, unknown and wrong-token callers do the same database work. Mutation: check isLocked first.
        $this->container['userLockingModel']->lock('agent-a', 15);
        $queries = $this->queriesDuring(fn () => self::assertSame(401, $this->answer(self::basic('agent-a', 'tok-agent-a'), '203.0.113.9')[1]));
        self::assertNotEmpty(array_filter($queries, static fn (string $sql) => str_contains($sql, 'api_access_token')));
    }

    /** @return list<string> the PicoDb SQL run while $run ran */
    private function queriesDuring(callable $run): array
    {
        $db = $this->container['db'];
        $db->getStatementHandler()->withLogging();
        $before = count($db->getLogMessages());
        $log = tempnam(sys_get_temp_dir(), 'realtime-auth-log');
        $previous = ini_set('error_log', $log);
        try {
            $run();
            return array_map('strval', array_slice($db->getLogMessages(), $before));
        } finally {
            ini_set('error_log', (string) $previous);
            unlink($log);
        }
    }

    public function testUnknownUserLooksExactlyLikeABadToken(): void
    {
        for ($i = 0; $i <= TicketThrottle::IP_USER_LIMIT; ++$i) {
            self::assertSame(
                $this->answer(self::basic('agent-a', 'wrong'), '203.0.113.9'),
                $this->answer(self::basic('ghost', 'wrong'), '203.0.113.10'),
                "attempt $i"
            );
        }
    }

    public function testFailureLogLinesCarryNoLineBreaksOrBidiControls(): void
    {
        // Mutation: strip only ASCII controls, or log invalid UTF-8 raw.
        $log = tempnam(sys_get_temp_dir(), 'realtime-auth-log');
        $previous = ini_set('error_log', $log);
        try {
            // A Basic username ends at the first colon, so the forged text carries none.
            foreach (["\n", "\r\x7f", "\u{2028}", "\u{2029}", "\u{0085}", "\u{202E}"] as $i => $control) {
                $this->post(self::basic("agent-a{$control}Kanboard user admin failed from 198.51.100.7", 'bad'), 'POST', [], '198.51.100.'.($i + 1));
                (new TicketController($this->container))->ticket();
            }
            $this->post(self::basic("agent-a\xff\xfe", 'bad'), 'POST', [], '198.51.100.99');
            (new TicketController($this->container))->ticket();
            $lines = preg_replace('/^\[[^\]]*\] /', '', file($log, FILE_IGNORE_NEW_LINES));
        } finally {
            ini_set('error_log', (string) $previous);
            unlink($log);
        }
        self::assertCount(7, $lines, implode("\n", $lines));
        foreach (array_slice($lines, 0, 6) as $line) {
            self::assertStringStartsWith('Kanboard: user agent-aKanboard user admin failed from 198.51.100.7 authentication failure', $line);
            self::assertDoesNotMatchRegularExpression('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u', $line);
        }
        self::assertStringStartsWith('Kanboard: user hex:'.bin2hex("agent-a\xff\xfe").' authentication failure', $lines[6]);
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
