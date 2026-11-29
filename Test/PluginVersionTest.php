<?php

require_once 'tests/units/Base.php';

use Kanboard\Plugin\Realtime\Plugin;
use KanboardTests\units\Base;

// plugin.json == getPluginVersion(): drift between the two is the most common release defect.
final class PluginVersionTest extends Base
{
    public function testVersionsAgree(): void
    {
        $json = json_decode(file_get_contents(__DIR__.'/../plugin.json'), true);
        $plugin = new Plugin($this->container);
        self::assertSame('0.1.0', $json['version']);
        self::assertSame($json['version'], $plugin->getPluginVersion());
        self::assertSame('Realtime', $json['name']);
        self::assertSame('Realtime', $plugin->getPluginName());
        self::assertSame($json['homepage'], $plugin->getPluginHomepage());
        self::assertSame($json['kanboard_version'], $plugin->getCompatibleVersion());
    }
}
