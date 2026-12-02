<?php

use App\Protocols\Shadowrocket;
use App\Utils\Helper;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Routing\ResponseFactory as ResponseFactoryContract;
use Illuminate\Http\Response;
use PHPUnit\Framework\TestCase;

final class ShadowrocketSubscriptionTitleTest extends TestCase
{
    private $previous;

    protected function setUp(): void
    {
        $this->previous = Container::getInstance();
        $container = new Illuminate\Foundation\Application(dirname(__DIR__, 2));
        $container->instance('config', new Repository(['v2board' => []]));
        $factory = $this->createStub(ResponseFactoryContract::class);
        $factory->method('make')->willReturnCallback(static fn ($body, $status, $headers) => new Response($body, $status, $headers));
        $container->instance(ResponseFactoryContract::class, $factory);
        Container::setInstance($container);
    }

    protected function tearDown(): void
    {
        Container::setInstance($this->previous);
        parent::tearDown();
    }

    private function user(): array
    {
        return ['uuid' => '11111111-2222-4333-8444-555555555555', 'u' => 1073741824,
            'd' => 2147483648, 'transfer_enable' => 107374182400, 'expired_at' => 2000000000];
    }

    public function testNamesAreEncodedWithoutChangingTheSubscriptionBody(): void
    {
        $user = $this->user();
        $nodes = [
            ['type' => 'v2node', 'protocol' => 'hysteria2', 'version' => 2, 'name' => 'fixture',
                'host' => 'node.example.test', 'port' => '55001-60000', 'mport' => '55001-60000',
                'tls_settings' => ['server_name' => 'node.example.test', 'allow_insecure' => 0],
                'server_name' => 'node.example.test', 'insecure' => 0, 'up_mbps' => 100,
                'obfs' => 'salamander', 'obfs_password' => 'fixture-obfs'],
            ['type' => 'vmess', 'name' => 'vmess-fixture', 'host' => 'vmess.example.test', 'port' => 443,
                'tls' => 1, 'tls_settings' => ['server_name' => 'vmess.example.test'],
                'network' => 'ws', 'network_settings' => ['path' => '/fixture']],
        ];
        $original = "STATUS=\u{1F680}\u{2191}:1GB,\u{2193}:2GB,TOT:100GB\u{1F4A1}Expires:" . date('Y-m-d', $user['expired_at']) . "\r\n";
        $original .= Helper::buildUri($user['uuid'], $nodes[0]);
        $original .= Shadowrocket::buildVmess($user['uuid'], $nodes[1]);
        foreach (["\u{4FBF}\u{5B9C}\u{673A}\u{573A}", 'OvO', 'Clash', "\u{4E00}\u{5143}\u{673A}\u{573A}.ws",
            "\u{4E00}\u{5143}\u{673A}\u{573A}.biz", "\u{6309}\u{91CF}\u{7AD9}", 'A & B # 100% "test"'] as $name) {
            config(['v2board.app_name' => $name]);
            $response = (new Shadowrocket($user, $nodes))->handle();
            $this->assertSame(200, $response->getStatusCode());
            $this->assertSame(base64_encode($original), $response->getContent());
            $this->assertSame('base64:' . base64_encode($name), $response->headers->get('Profile-Title'));
            $this->assertSame('attachment; filename="' . rawurlencode($name) . '"; filename*=UTF-8\'\'' . rawurlencode($name),
                $response->headers->get('Content-Disposition'));
        }
    }

    public function testUnsafeAndEmptyNamesCannotInjectHeaders(): void
    {
        foreach (["\r\n" => 'V2Board', '' => 'V2Board', "A\r\nX-Injected: yes" => 'A  X-Injected: yes'] as $name => $expected) {
            config(['v2board.app_name' => $name]);
            $response = (new Shadowrocket($this->user(), []))->handle();
            $this->assertSame($expected, base64_decode(substr($response->headers->get('Profile-Title'), 7), true));
            $this->assertFalse($response->headers->has('X-Injected'));
            $this->assertDoesNotMatchRegularExpression('/[\r\n]/', $response->headers->get('Content-Disposition'));
        }
    }
}
