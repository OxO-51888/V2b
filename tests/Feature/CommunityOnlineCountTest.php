<?php

namespace Tests\Feature;

use App\Services\ClientGateway\OnlineDeviceService;
use App\Services\CommunityService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CommunityOnlineCountTest extends TestCase
{
    private const PATH = '/api/v1/guest/community/console';
    private const BODY = ['action' => 'bootstrap', 'data' => ['scope' => 'online_device']];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'cache.default' => 'array',
            'database.default' => 'fixture',
            'database.connections.fixture' => ['driver' => 'sqlite', 'database' => ':memory:'],
            'community.enabled' => true, 'community_console.enabled' => true,
            'community_console.site' => 'fixture', 'community_console.admin_id' => 1,
            'community_console.secret' => bin2hex(random_bytes(32)),
        ]);
        DB::statement('CREATE TABLE v2_user (id INTEGER PRIMARY KEY, is_admin INTEGER, banned INTEGER)');
        DB::table('v2_user')->insert(['id' => 1, 'is_admin' => 1, 'banned' => 0]);
    }

    private function headers(array $body = self::BODY): array
    {
        $time = (string)time();
        $nonce = bin2hex(random_bytes(32));
        $message = "POST\n".self::PATH."\nfixture\n{$time}\n{$nonce}\n".hash('sha256', json_encode($body));
        return [
            'X-Console-Site' => 'fixture', 'X-Console-Time' => $time, 'X-Console-Nonce' => $nonce,
            'X-Console-Signature' => hash_hmac('sha256', $message, config('community_console.secret')),
        ];
    }

    public function testOnlineOnlyUsesPanelSnapshotWithoutCallingChatOrReturningOtherFields(): void
    {
        $this->mock(CommunityService::class)->shouldNotReceive('call');
        $this->mock(OnlineDeviceService::class)->shouldReceive('snapshot')->times(3)
            ->andReturn(['count' => 12, 'window_seconds' => 420], ['count' => 0], ['count' => null]);
        foreach ([12, 0, null] as $expected) {
            $response = $this->postJson(self::PATH, self::BODY, $this->headers());
            $response->assertOk()->assertExactJson(['data' => ['online_device' => $expected]]);
            $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        }
    }

    public function testOrdinaryChatBootstrapIsUnchanged(): void
    {
        $this->mock(OnlineDeviceService::class)->shouldNotReceive('snapshot');
        $this->mock(CommunityService::class)->shouldReceive('validatedData')->once()->andReturn([])
            ->getMock()->shouldReceive('call')->once()->andReturn(['me' => ['id' => 'admin']]);
        $body = ['action' => 'bootstrap', 'data' => []];
        $this->postJson(self::PATH, $body, $this->headers($body))->assertOk()
            ->assertExactJson(['data' => ['me' => ['id' => 'admin', 'can_view_accounts' => true]]]);
    }

    public function testUnsignedOrRevokedRequestsCannotReadCounts(): void
    {
        $this->mock(OnlineDeviceService::class)->shouldNotReceive('snapshot');
        $this->postJson(self::PATH, self::BODY)->assertUnauthorized();
        DB::table('v2_user')->where('id', 1)->update(['is_admin' => 0]);
        $this->postJson(self::PATH, self::BODY, $this->headers())->assertForbidden();
    }
}
