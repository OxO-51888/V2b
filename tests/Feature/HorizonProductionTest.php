<?php

namespace Tests\Feature;

use App\Http\Middleware\Admin;
use App\Modules\System\RuntimeMonitorService;
use App\Utils\CacheKey;
use Firebase\JWT\JWT;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Laravel\Horizon\Contracts\HorizonCommandQueue;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Laravel\Horizon\Contracts\SupervisorRepository;
use Laravel\Horizon\Contracts\WorkloadRepository;
use Laravel\Horizon\Events\MasterSupervisorDeployed;
use Laravel\Horizon\Horizon;
use Laravel\Horizon\Http\Middleware\Authenticate;
use Laravel\Horizon\ProvisioningPlan;
use Mockery;
use Tests\TestCase;

class HorizonProductionTest extends TestCase
{
    private const QUEUES = ['order_handle', 'traffic_fetch', 'stat', 'send_email', 'send_email_mass'];

    protected function setUp(): void
    {
        parent::setUp();
        if ($this->app->environment('testing')) {
            $this->app['env'] = 'production';
            config(['app.env' => 'production']);
        }
        config([
            'app.key' => str_repeat('k', 32),
            'cache.default' => 'array',
            'database.default' => 'horizon_fixture',
            'database.connections.horizon_fixture' => ['driver' => 'sqlite', 'database' => ':memory:'],
        ]);
        DB::statement('CREATE TABLE v2_user (id INTEGER PRIMARY KEY, email TEXT, is_admin INTEGER, is_staff INTEGER, banned INTEGER)');
        $this->mock(MasterSupervisorRepository::class)->shouldReceive('all')->andReturn([
            (object) ['name' => 'fixture', 'status' => 'running', 'environment' => app()->environment()],
        ]);
        $this->mock(SupervisorRepository::class)->shouldReceive('all')->andReturn([]);
    }

    private function panelSession(int $id, int $admin, int $staff = 0, int $banned = 0): string
    {
        DB::table('v2_user')->insert([
            'id' => $id, 'email' => "$id@example.invalid", 'is_admin' => $admin, 'is_staff' => $staff, 'banned' => $banned,
        ]);
        Cache::put(CacheKey::get('USER_SESSIONS', $id), ['fixture' => []]);
        return JWT::encode(['id' => $id, 'session' => 'fixture'], config('app.key'), 'HS256');
    }

    public function testBothEnvironmentsProvisionTheSameWorkers(): void
    {
        Event::fake([MasterSupervisorDeployed::class]);
        $plan = ProvisioningPlan::get('fixture');
        $this->assertSame($plan->plan['local'], $plan->plan['production']);
        $this->assertSame(self::QUEUES, $plan->plan['production']['V2board']['queue']);
        $this->assertSame(['default'], $plan->plan['production']['supervisor-1']['queue']);
        $commands = [];
        $this->mock(HorizonCommandQueue::class)->shouldReceive('push')->times(4)
            ->andReturnUsing(function ($name, $command, $options) use (&$commands) {
                $commands[] = [$name, $command, $options];
            });
        $plan->deploy('local');
        $plan->deploy('production');
        $this->assertCount(4, $commands);
        $this->assertSame(array_slice($commands, 0, 2), array_slice($commands, 2));
    }

    public function testEveryMonitorRouteRequiresAdminBeforeHorizon(): void
    {
        $this->app->make(\Illuminate\Contracts\Http\Kernel::class);
        $count = 0;
        foreach (app('router')->getRoutes() as $route) {
            if (!$route->named('horizon.*')) continue;
            $stack = app('router')->gatherRouteMiddleware($route);
            $this->assertContains(Admin::class, $stack);
            $this->assertContains(Authenticate::class, $stack);
            $this->assertTrue(array_search(Admin::class, $stack, true) < array_search(Authenticate::class, $stack, true));
            $count++;
        }
        $this->assertGreaterThan(10, $count);
        $request = Request::create('/monitor', 'GET', ['user' => ['is_admin' => 1], Admin::class => true]);
        $this->assertFalse(Horizon::check($request));
    }

    public function testOnlyCurrentAdminsCanReadMonitorUsingEitherPanelLoginMethod(): void
    {
        $admin = $this->panelSession(1, 1);
        $path = '/monitor/api/masters';
        $this->getJson($path)->assertForbidden();
        foreach (['invalid', $this->panelSession(2, 0), $this->panelSession(3, 0, 1), $this->panelSession(4, 1, 0, 1)] as $denied) {
            $this->getJson($path.'?user[is_admin]=1', ['Authorization' => $denied])->assertForbidden();
            $this->get('/monitor?auth_data='.$denied)->assertForbidden();
        }
        $this->get('/monitor?auth_data='.$admin)->assertOk();
        $this->getJson($path, ['Authorization' => $admin])->assertOk()->assertJsonCount(2, 'fixture.supervisors');
        $this->getJson($path.'?auth_data='.$admin)->assertOk();
        DB::table('v2_user')->where('id', 1)->update(['is_admin' => 0]);
        $this->getJson($path, ['Authorization' => $admin])->assertForbidden();
        DB::table('v2_user')->where('id', 1)->update(['is_admin' => 1]);
        Cache::forget(CacheKey::get('USER_SESSIONS', 1));
        $this->getJson($path, ['Authorization' => $admin])->assertForbidden();
    }

    public function testRuntimeMonitorStillListsEveryQueue(): void
    {
        $names = [...self::QUEUES, 'default'];
        $workload = Mockery::mock(WorkloadRepository::class);
        $workload->shouldReceive('get')->andReturn(array_map(fn ($name) => ['name' => $name, 'processes' => 1], $names));
        $queue = Mockery::mock();
        $queue->shouldReceive('pendingSize', 'delayedSize', 'reservedSize')->andReturn(0);
        Queue::shouldReceive('connection')->with('redis')->times(6)->andReturn($queue);
        $rows = (new RuntimeMonitorService())->workload($workload);
        $this->assertEqualsCanonicalizing($names, array_column($rows, 'name'));
        $this->assertSame(['ok'], array_unique(array_column($rows, 'status')));
    }
}
