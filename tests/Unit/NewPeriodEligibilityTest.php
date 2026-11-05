<?php

namespace Tests\Unit;

use App\Http\Controllers\V1\User\UserController;
use App\Models\User;
use App\Services\UserService;
use Illuminate\Container\Container;
use Illuminate\Database\Query\Grammars\MySqlGrammar;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\UserReadDatabase;

class NewPeriodEligibilityTest extends TestCase
{
    private $app;
    private $db;
    private int $expiry;

    protected function setUp(): void
    {
        [$this->app, $this->db] = UserReadDatabase::boot();
        $this->db->getSchemaBuilder()->table('v2_plan', function ($table) {
            $table->integer('reset_traffic_method')->nullable();
        });
        $this->app['config']->set('v2board.allow_new_period', 1);
        $this->app['config']->set('v2board.reset_traffic_method', 0);
        $this->expiry = time() + 100 * 86400;
        $this->db->table('v2_plan')->insert(['id' => 1, 'reset_traffic_method' => 0]);
        $this->db->table('v2_user')->insert([
            ['id' => 1, 'email' => 'fixture@example.invalid', 'plan_id' => 1, 'expired_at' => $this->expiry,
             'u' => 0, 'd' => 801, 'transfer_enable' => 1000, 'balance' => 123, 'token' => 'fixture-token'],
            ['id' => 2, 'email' => 'untouched@example.invalid', 'plan_id' => 1, 'expired_at' => $this->expiry,
             'u' => 0, 'd' => 999, 'transfer_enable' => 1000, 'balance' => 456, 'token' => 'other-token'],
        ]);
    }

    protected function tearDown(): void
    {
        self::assertSame(0, $this->db->transactionLevel());
        Bus::assertNothingDispatched();
        User::flushEventListeners();
        $this->db->disconnect();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        Container::setInstance(null);
        \Mockery::close();
    }

    private function call(int $id = 1, array $confirmation = []): array
    {
        $request = new Request(array_merge($confirmation, ['user' => ['id' => $id]]));
        $result = (new UserController())->newPeriod($request);
        return json_decode($result->getContent(), true);
    }

    private function snapshot(): string
    {
        return json_encode($this->db->table('v2_user')->orderBy('id')->get());
    }

    private function rejected(string $message, int $id = 1): void
    {
        $before = $this->snapshot();
        try {
            $this->call($id);
            self::fail('Expected rejection');
        } catch (HttpException $error) {
            self::assertStringContainsString($message, $error->getMessage());
            self::assertDoesNotMatchRegularExpression('/[A-Za-z]/', $error->getMessage());
        }
        self::assertSame($before, $this->snapshot());
    }

    public static function boundaries(): array
    {
        return [
            [1000, 0, false], [1000, 799, false], [1000, 800, false], [1000, 801, true],
            [1000, 999, true], [1000, 1000, true], [1000, 1001, true],
            [1001, 800, false], [1001, 801, true],
            [100 * 1073741824, 85899345920, false], [100 * 1073741824, 85899345921, true],
        ];
    }

    #[DataProvider('boundaries')]
    public function testExactByteThreshold(int $total, int $used, bool $allowed): void
    {
        $this->db->table('v2_user')->where('id', 1)->update(['transfer_enable' => $total, 'u' => intdiv($used, 2), 'd' => $used - intdiv($used, 2)]);
        if (!$allowed) {
            $this->rejected('超过总流量的80%');
            return;
        }
        $other = json_encode($this->db->table('v2_user')->where('id', 2)->first());
        self::assertSame(['data' => true], $this->call());
        $user = User::find(1);
        self::assertEquals($this->expiry - 30 * 86400, $user->expired_at);
        self::assertEquals(0, $user->u + $user->d);
        self::assertEquals($total, $user->transfer_enable);
        self::assertEquals(123, $user->balance);
        self::assertSame('fixture-token', $user->token);
        self::assertSame($other, json_encode($this->db->table('v2_user')->where('id', 2)->first()));
        $this->rejected('超过总流量的80%');
    }

    public function testDisabledAndMissingAccountStayChinese(): void
    {
        $this->app['config']->set('v2board.allow_new_period', 0);
        $this->rejected('暂未开放');
        $this->app['config']->set('v2board.allow_new_period', 1);
        $this->rejected('账号不存在', 999);
    }

    public static function invalidAccounts(): array
    {
        return [
            [['transfer_enable' => 0], '没有可用流量额度'],
            [['plan_id' => null], '套餐不存在'],
            [['plan_id' => 999], '套餐不存在'],
            [['expired_at' => null], '已到期或不支持周期重置'],
            [['expired_at' => 1], '已到期或不支持周期重置'],
        ];
    }

    #[DataProvider('invalidAccounts')]
    public function testInvalidAccountsDoNotChangeData(array $changes, string $message): void
    {
        $this->db->table('v2_user')->where('id', 1)->update($changes);
        $this->rejected($message);
    }

    public static function resetMethods(): array
    {
        return [[0], [1], [3], [4], [null]];
    }

    #[DataProvider('resetMethods')]
    public function testExistingMonthlyAndYearlyTimeDeductionRemains($method): void
    {
        $this->db->table('v2_plan')->where('id', 1)->update(['reset_traffic_method' => $method]);
        $expiry = time() + 800 * 86400;
        $this->db->table('v2_user')->where('id', 1)->update(['expired_at' => $expiry]);
        $user = User::find(1);
        $service = new UserService();
        $days = $service->getResetDay($user);
        unset($user->plan);
        $period = $service->getResetPeriod($user);
        $days = $period === 1 ? 30 : ($period === 12 ? 365 : ($days > 0 ? $days : $period));
        $fresh = User::find(1);
        $attributes = $fresh->getAttributes();
        $before = $this->snapshot();
        $impact = $service->getNewPeriodImpact($fresh);
        self::assertSame($before, $this->snapshot());
        self::assertSame($attributes, $fresh->getAttributes());
        self::assertSame($days, $impact['deduct_days']);
        self::assertEquals($expiry - $days * 86400, $impact['new_expired_at']);
        self::assertSame(['data' => true], $this->call(1, [
            'expected_deduct_days' => $impact['deduct_days'],
            'expected_expired_at' => $impact['current_expired_at'],
        ]));
        self::assertEquals($expiry - $days * 86400, User::find(1)->expired_at);
    }

    public function testUnsupportedCycleAndInsufficientValidityAreUnchanged(): void
    {
        $this->db->table('v2_plan')->where('id', 1)->update(['reset_traffic_method' => 2]);
        $this->rejected('已到期或不支持周期重置');
        $this->db->table('v2_plan')->where('id', 1)->update(['reset_traffic_method' => 99]);
        $this->rejected('已到期或不支持周期重置');
        $this->db->table('v2_plan')->where('id', 1)->update(['reset_traffic_method' => 0]);
        $this->db->table('v2_user')->where('id', 1)->update(['expired_at' => time() + 31 * 86400]);
        $this->rejected('剩余有效期不足');
    }

    public function testFailedSaveRollsBack(): void
    {
        User::saving(fn () => false);
        $this->rejected('开启周期失败');
    }

    public static function staleConfirmations(): array
    {
        return [
            [['expected_deduct_days' => 29]], [['expected_deduct_days' => []]],
            [['expected_deduct_days' => '30x']], [['expected_expired_at' => 1]],
            [['expected_expired_at' => []]],
        ];
    }

    #[DataProvider('staleConfirmations')]
    public function testChangedOrMalformedConfirmationCannotDeductTime(array $confirmation): void
    {
        $before = $this->snapshot();
        try {
            $this->call(1, $confirmation);
            self::fail('Expected a stale confirmation to be rejected');
        } catch (HttpException $error) {
            self::assertStringContainsString('套餐状态已变化', $error->getMessage());
        }
        self::assertSame($before, $this->snapshot());
    }

    public function testPreviewReportsInsufficientTimeWithoutChangingTheAccount(): void
    {
        $this->db->table('v2_user')->where('id', 1)->update(['expired_at' => time() + 25 * 86400]);
        $before = $this->snapshot();
        self::assertFalse((new UserService())->getNewPeriodImpact(User::find(1))['has_enough_time']);
        self::assertSame($before, $this->snapshot());
    }

    public function testMysqlQueryLocksOnlyTheAuthenticatedUser(): void
    {
        $query = User::where('id', 1)->lockForUpdate()->toBase();
        $grammar = new MySqlGrammar($this->db);
        $sql = $grammar->compileSelect($query);
        self::assertStringContainsString('where ' . $grammar->wrap('id') . ' = ?', $sql);
        self::assertStringEndsWith('for update', $sql);
        self::assertSame([1], $query->getBindings());
    }
}
