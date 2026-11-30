<?php

require_once 'tests/units/Base.php';

use Kanboard\Core\Http\Request;
use Kanboard\Core\Http\Response;
use Kanboard\Core\Plugin\SchemaHandler;
use Kanboard\Core\Security\Role;
use Kanboard\Event\GenericEvent;
use Kanboard\Model\UserModel;
use Kanboard\Plugin\Realtime\Client\HubClient;
use Kanboard\Plugin\Realtime\Controller\TicketController;
use Kanboard\Plugin\Realtime\Plugin;
use KanboardTests\units\Base;

/**
 * Against a real joist-events hub (scripts/live-hub-check.sh starts one and sets the env):
 * a token-minted ticket opens the user's stream once, a rang hint arrives on it, and the
 * hub refuses the same ticket a second time. Skipped when no hub is given.
 */
final class LiveHubTicketTest extends Base
{
    private string $control;
    private string $stream;

    protected function setUp(): void
    {
        parent::setUp();
        $this->control = (string) getenv('REALTIME_LIVE_CONTROL');
        $this->stream = (string) getenv('REALTIME_LIVE_STREAM');
        if ($this->control === '' || $this->stream === '') {
            self::markTestSkipped('No live hub: run scripts/live-hub-check.sh');
        }
        $this->container['configModel']->save(['agentchat_hub_url' => 'unix://'.$this->control]);
        $this->container['memoryCache']->flush();
        (new Plugin($this->container))->initialize();
        (new SchemaHandler($this->container))->loadSchema('Realtime');
        $_SESSION = [];
    }

    private function mint(string $user, string $token): array
    {
        unset($this->container['request'], $this->container['response']);
        $this->container['request'] = new Request($this->container, [
            'REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/realtime/ticket',
            'HTTP_AUTHORIZATION' => 'Basic '.base64_encode("$user:$token"),
        ], [], []);
        $sent = [];
        $response = $this->createMock(Response::class);
        $response->method('withHeader')->willReturnSelf();
        $response->method('json')->willReturnCallback(function (array $data, int $status) use (&$sent): void {
            $sent = [$status, $data];
        });
        $this->container['response'] = $response;
        (new TicketController($this->container))->ticket();
        return $sent;
    }

    private function open(string $ticket): CurlHandle
    {
        $http = curl_init('http://hub/v1/events?ticket='.rawurlencode($ticket));
        curl_setopt_array($http, [
            CURLOPT_UNIX_SOCKET_PATH => $this->stream,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_PROXY => '',
            CURLOPT_TIMEOUT_MS => 1500,
        ]);
        return $http;
    }

    public function testTokenTicketIsSingleUseAndCarriesRangHints(): void
    {
        $userId = (int) (new UserModel($this->container))->create(['username' => 'live-agent', 'role' => Role::APP_USER]);
        $this->container['db']->table(UserModel::TABLE)->eq('id', $userId)->update(['api_access_token' => 'live-token']);

        [$status, $body] = $this->mint('live-agent', 'live-token');
        self::assertSame(200, $status, json_encode($body));
        self::assertSame([], $body['topics']);
        $ticket = $body['ticket'];
        fwrite(STDERR, "\n[live-hub] minted ticket ".substr($ticket, 0, 8)."… for kb:$userId\n");

        // First use: the stream opens; publish a hint while it is held and read it back.
        $first = $this->open($ticket);
        $multi = curl_multi_init();
        curl_multi_add_handle($multi, $first);
        $deadline = microtime(true) + 0.3;
        do {
            curl_multi_exec($multi, $running);
            curl_multi_select($multi, 0.05);
        } while (microtime(true) < $deadline);

        $this->container['dispatcher']->dispatch(new GenericEvent(['room' => 'project:42', 'user_ids' => [$userId]]), Plugin::RANG_EVENT);
        $this->container['realtimePublisher']->flush();

        do {
            curl_multi_exec($multi, $running);
            curl_multi_select($multi, 0.05);
        } while ($running);
        $stream = (string) curl_multi_getcontent($first);
        $firstStatus = curl_getinfo($first, CURLINFO_RESPONSE_CODE);
        curl_multi_remove_handle($multi, $first);
        curl_multi_close($multi);
        fwrite(STDERR, "[live-hub] first use: HTTP $firstStatus\n");

        self::assertSame(200, $firstStatus);
        self::assertMatchesRegularExpression('/^event: rang$/m', $stream);
        preg_match('/^event: rang\ndata: (.+)$/m', $stream, $match);
        $event = json_decode($match[1], true);
        self::assertSame(['type' => 'rang', 'user_id' => $userId, 'room' => 'project:42'], $event['data']);
        fwrite(STDERR, '[live-hub] hint on stream: '.json_encode($event['data'])."\n");

        // Second use: refused.
        $second = $this->open($ticket);
        $reply = (string) curl_exec($second);
        $secondStatus = curl_getinfo($second, CURLINFO_RESPONSE_CODE);
        fwrite(STDERR, "[live-hub] second use: HTTP $secondStatus $reply");
        self::assertSame(401, $secondStatus);
        self::assertStringContainsString('invalid or expired stream ticket', $reply);
    }
}
