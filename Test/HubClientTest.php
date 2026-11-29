<?php

require_once 'tests/units/Base.php';

use Kanboard\Plugin\Realtime\Client\HubClient;
use Kanboard\Plugin\Realtime\Plugin;
use KanboardTests\units\Base;

/** The hub comes from agentchat_hub_url / agentchat_hub_secret; unset means no hub. */
final class HubClientTest extends Base
{
    public function testSettingsBuildTheHubAndAnEmptyUrlMeansNone(): void
    {
        (new Plugin($this->container))->initialize();
        self::assertNull($this->container['realtimeHub']);

        $this->container['configModel']->save(['agentchat_hub_url' => 'unix:///run/joist-events/control.sock', 'agentchat_hub_secret' => 's']);
        $this->container['memoryCache']->flush();
        unset($this->container['realtimeHub']);
        (new Plugin($this->container))->initialize();
        self::assertInstanceOf(HubClient::class, $this->container['realtimeHub']);
    }

    public function testHttpHubGetsTheSecretAsABearerToken(): void
    {
        // The request is buffered by the kernel even though nobody answers; read it after the timeout.
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        self::assertNotFalse($server, $error);
        $client = new HubClient('http://'.stream_socket_get_name($server, false).'/', 's3cret');
        self::assertNull($client->post('/v1/publish', ['user' => 'kb:1', 'type' => 'rang', 'data' => []], 50));

        $peer = stream_socket_accept($server, 1);
        self::assertNotFalse($peer);
        stream_set_timeout($peer, 1);
        $request = fread($peer, 8192);
        fclose($peer);
        fclose($server);
        self::assertStringStartsWith('POST /v1/publish HTTP/', $request);
        self::assertStringContainsString("Authorization: Bearer s3cret\r\n", $request);
        self::assertStringContainsString('"user":"kb:1"', $request);
    }

    public function testNoSecretSendsNoAuthorization(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        $client = new HubClient('http://'.stream_socket_get_name($server, false), '');
        $client->post('/v1/publish', ['type' => 'x'], 50);
        $peer = stream_socket_accept($server, 1);
        stream_set_timeout($peer, 1);
        $request = fread($peer, 8192);
        fclose($peer);
        fclose($server);
        self::assertStringNotContainsString('Authorization', $request);
    }
}
