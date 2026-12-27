<?php

use App\Http\Controllers\V1\Client\ClientController;
use App\Protocols\General;
use App\Protocols\Loon;
use App\Protocols\Singbox\SingboxOld;
use App\Protocols\Stash;
use App\Protocols\Surge;
use App\Protocols\V2rayNG;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use PHPUnit\Framework\TestCase;

final class SubscriptionClientCompatibilityTest extends TestCase
{
    private $previous;

    protected function setUp(): void
    {
        $this->previous = Container::getInstance();
        $container = new Illuminate\Foundation\Application(dirname(__DIR__, 2));
        $container->instance('config', new Repository(['v2board' => []]));
        Container::setInstance($container);
    }

    protected function tearDown(): void
    {
        Container::setInstance($this->previous);
        parent::tearDown();
    }

    private function server(string $ports): array
    {
        return ['type' => 'v2node', 'protocol' => 'hysteria2', 'version' => 2,
            'name' => 'fixture', 'host' => 'node.example.test', 'port' => $ports, 'mport' => $ports,
            'tls_settings' => ['server_name' => 'node.example.test', 'allow_insecure' => 0],
            'server_name' => 'node.example.test', 'insecure' => 0, 'up_mbps' => 100,
            'obfs' => 'salamander', 'obfs_password' => 'fixture-obfs'];
    }

    public function testClientDetectionDoesNotConfuseAppAndCoreVersions(): void
    {
        $method = new ReflectionMethod(ClientController::class, 'normalizeClientFlag');
        $cases = [
            'Hiddify/2.5.7' => 'hiddify 2.5.7', 'HiddifyNext/4.1.0' => 'hiddify 4.1.0',
            'Hiddify/5.4.0' => 'hiddify 5.4.0', 'Hiddify' => 'hiddify',
            'Hiddify/5.4.0 sing-box/1.14.4' => 'sing-box 1.14.4',
            'Hiddify/2.5.7 sing-box/1.11.15' => 'sing-box 1.11.15',
            'v2rayG/1.0' => 'v2rayng-colon-ports',
            'v2rayNG/2.3.14' => 'v2rayng', 'v2rayN/7.25.6' => 'v2rayn',
            'v2rayNG/1.9 sing-box/1.11.15' => 'v2rayng-colon-ports',
            'Shadowrocket/2.2.76' => 'shadowrocket', 'Stash/2.6.4' => 'stash',
            'Surge/5' => 'surge', 'Loon/3' => 'loon', 'Surfboard/2.35.2' => 'surfboard',
            'Mihomo/1.19.33' => 'meta', 'Clash/1.18' => 'clash', 'FlClash/0.8.98' => 'meta',
            'Clash Party/1.8' => 'meta', 'Clash-Party/1.8' => 'meta', 'ClashParty/1.8' => 'meta',
            'Clash PartyTools/1.0' => 'clash',
            'sing-box/1.10.7' => 'sing-box 1.10.7', 'SFA/1.12.0' => 'sing-box 1.12.0',
            'SFI/1.14.4' => 'sing-box 1.14.4',
        ];
        foreach ($cases as $ua => $expected) {
            $this->assertSame($expected, $method->invoke(new ClientController(), 'clash', $ua), $ua);
        }
    }

    public function testSingbox111KeepsEveryPortAndOlderVersionsRemainCompatible(): void
    {
        foreach (['55001-60000' => ['55001:60000'], '55001,55003' => ['55001:55001', '55003:55003'],
            '55001-55003,55100,55200-55203' => ['55001:55003', '55100:55100', '55200:55203']] as $ports => $ranges) {
            foreach (['buildHysteria', 'buildHysteria2'] as $builder) {
                $method = new ReflectionMethod(SingboxOld::class, $builder);
                foreach ([null, '1.8.14', '1.10.7', '1.11.0', '1.11.15'] as $version) {
                    $proxy = $method->invoke(new SingboxOld([], [], ['client_version' => $version]), 'secret', $this->server($ports), []);
                    if ($version !== null && version_compare($version, '1.11.0', '>=')) {
                        $this->assertSame($ranges, $proxy['server_ports']);
                        $this->assertArrayNotHasKey('server_port', $proxy);
                    } else {
                        $this->assertSame(55001, $proxy['server_port']);
                        $this->assertArrayNotHasKey('server_ports', $proxy);
                    }
                    $this->assertSame('secret', $proxy['password']);
                    $this->assertSame('fixture-obfs', $proxy['obfs']['password']);
                    $this->assertFalse($proxy['tls']['insecure']);
                }
                $single = $method->invoke(new SingboxOld([], [], ['client_version' => '1.11.15']), 'secret', $this->server('443'), []);
                $this->assertSame(443, $single['server_port']);
                $this->assertArrayNotHasKey('server_ports', $single);
            }
        }
    }

    public function testSurgeAndLoonUseTheirOwnSyntaxWithoutDroppingObfuscation(): void
    {
        foreach (['443', '55001-60000', '55001,55003', '55001-55003,55100,55200-55203'] as $ports) {
            $server = $this->server($ports);
            $surge = Surge::buildHysteria('secret', $server);
            $loon = Loon::buildHysteria('secret', $server);
            $this->assertStringContainsString(',"secret",', $loon);
            $this->assertStringNotContainsString(',password=secret,', $loon);
            foreach ([$surge, $loon] as $line) {
                $this->assertStringContainsString('salamander-password=fixture-obfs', $line);
                $this->assertStringContainsString('sni=node.example.test', $line);
                $this->assertStringNotContainsString('skip-cert-verify=true', $line);
            }
            if ($ports === '443') {
                $this->assertStringNotContainsString('port-hopping=', $surge);
                $this->assertStringNotContainsString('server-ports=', $loon);
            } else {
                $this->assertStringContainsString('port-hopping="'.str_replace(',', ';', $ports).'"', $surge);
                $this->assertStringContainsString('server-ports="'.str_replace('-', ':', $ports).'"', $loon);
                $this->assertStringContainsString('port-hopping-interval=30', $surge);
                $this->assertStringContainsString('hop-interval=30', $loon);
            }
            unset($server['obfs'], $server['obfs_password']);
            $this->assertStringNotContainsString('salamander-password', Surge::buildHysteria('secret', $server));
            $this->assertStringNotContainsString('salamander-password', Loon::buildHysteria('secret', $server));
        }
    }

    public function testStashUsesAuthForBothNodeModels(): void
    {
        foreach (['443', '55001-60000', '55001,55003', '55001-55003,55100'] as $ports) {
            foreach (['buildHysteria', 'buildHysteria2'] as $builder) {
                $proxy = Stash::$builder('secret', $this->server($ports));
                $this->assertSame('secret', $proxy['auth']);
                $this->assertArrayNotHasKey('password', $proxy);
                $this->assertFalse($proxy['skip-cert-verify']);
                if ($ports !== '443') $this->assertSame($ports, $proxy['ports']);
            }
        }
    }

    public function testHiddifyNodeOutputDoesNotIncludeVersionSpecificDnsOrRouting(): void
    {
        $config = new ReflectionMethod(SingboxOld::class, 'loadConfig');
        $proxies = new ReflectionMethod(SingboxOld::class, 'buildProxies');
        foreach ([false, true] as $hopping) {
            $instance = new SingboxOld(['uuid' => 'secret'], [$this->server('55001-60000')],
                ['outbounds_only' => true, 'port_hopping' => $hopping]);
            $this->assertSame(['outbounds' => []], $config->invoke($instance));
            $nodes = $proxies->invoke($instance);
            $this->assertCount(1, $nodes);
            $this->assertSame('secret', $nodes[0]['password']);
            $this->assertSame($hopping, isset($nodes[0]['server_ports']));
            $this->assertSame(!$hopping, isset($nodes[0]['server_port']));
        }
    }

    public function testUriCompatibilityIsOptInAndDoesNotAlterAuthentication(): void
    {
        $user = ['uuid' => '11111111-2222-4333-8444-555555555555'];
        foreach (['443', '55001-60000', '55001,55003', '55001-55003,55100'] as $ports) {
            foreach (['v2node', 'hysteria'] as $type) {
                $server = array_replace($this->server($ports), ['type' => $type]);
                $normal = (new V2rayNG($user, [$server]))->handle();
                $this->assertSame((new General($user, [$server]))->handle(), $normal);
                $uri = trim(base64_decode((new V2rayNG($user, [$server], ['colon_ports' => true]))->handle(), true));
                parse_str(parse_url($uri, PHP_URL_QUERY), $query);
                $this->assertSame($user['uuid'], parse_url($uri, PHP_URL_USER));
                $this->assertSame('node.example.test', parse_url($uri, PHP_URL_HOST));
                $this->assertSame('fixture-obfs', $query['obfs-password']);
                $this->assertSame('0', $query['insecure']);
                if ($ports !== '443') {
                    $expected = array_map(static function ($port) {
                        $port = str_replace('-', ':', $port);
                        return str_contains($port, ':') ? $port : $port.':'.$port;
                    }, explode(',', $ports));
                    $this->assertSame(implode(',', $expected), $query['mport']);
                }
            }
        }
    }
}
