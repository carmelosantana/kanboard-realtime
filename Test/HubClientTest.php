<?php

require_once 'tests/units/Base.php';
require_once __DIR__.'/Fakes.php';

use Kanboard\Plugin\Realtime\Client\HubClient;
use Kanboard\Plugin\Realtime\Plugin;
use KanboardTests\units\Base;
use RealtimeTests\RecordingLogger;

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

    public function testPlainHttpToARemoteHostNeverSendsTheSecret(): void
    {
        // Mutations: send anyway, drop only the header, or log on every call.
        $log = new RecordingLogger();
        $client = new HubClient('http://192.0.2.10:8080', 'S3CRET-hub-91c', $log);
        $started = microtime(true);
        self::assertNull($client->post('/v1/publish', ['type' => 'x'], 50));
        self::assertNull($client->post('/v1/publish', ['type' => 'x'], 50));
        self::assertLessThan(0.03, microtime(true) - $started, 'refused without trying to connect');
        self::assertCount(1, $log->errors(), 'the refusal is logged once');
        self::assertStringContainsString('192.0.2.10', $log->errors()[0]);
        self::assertStringNotContainsString('S3CRET-hub-91c', json_encode($log->records));
    }

    public function testLoopbackHttpHubsStillGetTheSecret(): void
    {
        foreach (['localhost', '127.0.0.1', '[::1]'] as $host) {
            $server = @stream_socket_server('tcp://'.($host === 'localhost' ? '127.0.0.1' : $host).':0', $errno, $error);
            if ($server === false) {
                continue; // no IPv6 loopback here
            }
            $port = parse_url('tcp://'.stream_socket_get_name($server, false), PHP_URL_PORT);
            $log = new RecordingLogger();
            (new HubClient("http://$host:$port", 's3cret', $log))->post('/v1/publish', ['type' => 'x'], 50);
            $peer = stream_socket_accept($server, 1);
            self::assertNotFalse($peer, $host);
            stream_set_timeout($peer, 1);
            $request = fread($peer, 8192);
            fclose($peer);
            fclose($server);
            self::assertStringContainsString("Authorization: Bearer s3cret\r\n", $request, $host);
            self::assertSame([], $log->records, $host);
        }
    }

    public function testNoSecretMeansPlainHttpIsFineAnywhere(): void
    {
        $log = new RecordingLogger();
        (new HubClient('http://192.0.2.10:8080', '', $log))->post('/v1/publish', ['type' => 'x'], 20);
        self::assertSame([], $log->records);
    }

    public function testTheSecretNeverReachesTheLog(): void
    {
        // A dead hub and a refused hub both log; neither log line carries the secret.
        $log = new RecordingLogger();
        unset($this->container['logger']);
        $this->container['logger'] = $log;
        $this->container['configModel']->save(['agentchat_hub_url' => 'http://192.0.2.10:8080', 'agentchat_hub_secret' => 'S3CRET-hub-91c']);
        $this->container['memoryCache']->flush();
        (new Plugin($this->container))->initialize();
        $this->container['realtimePublisher']->rang('project:1', [2]);
        $this->container['realtimePublisher']->flush();

        unset($this->container['realtimeHub']);
        $this->container['realtimeHub'] = new HubClient('unix:///nonexistent/control.sock', 'S3CRET-hub-91c', $log);
        $this->container['realtimePublisher']->rang('project:1', [2]);
        $this->container['realtimePublisher']->flush();

        self::assertGreaterThanOrEqual(3, count($log->errors()));
        self::assertStringNotContainsString('S3CRET-hub-91c', json_encode($log->records));
    }

    public function testAUrlWithoutAKnownSchemeIsRefusedAndSendsNothing(): void
    {
        // Mutation: hand the URL to curl, which guesses http:// for "host:port".
        foreach (['127.0.0.1:%d', 'ftp://127.0.0.1:%d', 'proxy:8080'] as $pattern) {
            $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
            $port = parse_url('tcp://'.stream_socket_get_name($server, false), PHP_URL_PORT);
            $url = sprintf($pattern, $port);
            $log = new RecordingLogger();
            $client = new HubClient($url, '', $log);
            self::assertNull($client->post('/v1/publish', ['type' => 'x'], 50), $url);
            self::assertNull($client->post('/v1/publish', ['type' => 'x'], 50), $url);
            self::assertFalse(@stream_socket_accept($server, 0.2), "$url: nothing was sent");
            fclose($server);
            self::assertCount(1, $log->errors(), "$url: logged once");
            self::assertStringContainsString('unix://, http:// or https://', $log->errors()[0]);
        }
    }
}
