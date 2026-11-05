<?php

namespace Tests\Unit;

use App\Console\Commands\ResetTraffic;
use App\Modules\Core\UserService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class NextPeriodResetDateTest extends TestCase
{
    public static function calendars(): array
    {
        return [
            [1, '2026-11-05 15:00:00', '2027-07-05 12:00:00', '2026-12-05'],
            [1, '2026-11-05 00:00:00', '2027-07-05 12:00:00', '2026-12-05'],
            [1, '2026-11-05 15:00:00', '2027-07-12 12:00:00', '2026-11-12'],
            [1, '2027-01-31 15:00:00', '2027-10-31 12:00:00', '2027-02-28'],
            [1, '2028-01-31 15:00:00', '2028-10-31 12:00:00', '2028-02-29'],
            [1, '2027-02-28 15:00:00', '2027-10-31 12:00:00', '2027-03-31'],
            [1, '2026-12-31 15:00:00', '2027-10-31 12:00:00', '2027-01-31'],
            [1, '2026-11-05 15:00:00', '2026-12-05 12:00:00', null],
            [1, '2026-11-05 15:00:00', '2026-11-30 00:00:00', null],
            [0, '2026-11-05 15:00:00', '2027-07-05 12:00:00', '2026-12-01'],
            [0, '2026-11-01 00:00:00', '2027-07-05 12:00:00', '2026-12-01'],
            [0, '2026-12-31 15:00:00', '2027-07-05 12:00:00', '2027-01-01'],
            [0, '2026-11-05 15:00:00', '2026-11-10 12:00:00', null],
            [0, '2026-11-05 15:00:00', '2026-12-01 00:00:00', null],
            [0, '2026-11-05 15:00:00', '2026-12-01 12:00:00', '2026-12-01'],
            [3, '2026-11-05 15:00:00', '2028-07-05 12:00:00', '2027-01-01'],
            [3, '2027-01-01 15:00:00', '2028-07-05 12:00:00', '2028-01-01'],
            [4, '2026-11-05 15:00:00', '2028-11-05 12:00:00', '2027-11-05'],
            [4, '2026-11-05 15:00:00', '2028-12-05 12:00:00', '2026-12-05'],
            [4, '2029-03-01 15:00:00', '2036-02-29 12:00:00', '2032-02-29'],
            [4, '2096-03-01 15:00:00', '2108-02-29 12:00:00', '2104-02-29'],
            [2, '2026-11-05 15:00:00', '2027-07-05 12:00:00', null],
            [99, '2026-11-05 15:00:00', '2027-07-05 12:00:00', null],
        ];
    }

    #[DataProvider('calendars')]
    public function testNextDateMatchesTheUnmodifiedScheduler(int $method, string $now, string $expiry, ?string $expected): void
    {
        $timezone = date_default_timezone_get();
        date_default_timezone_set('Asia/Shanghai');
        try {
            $now = strtotime($now);
            $expires = strtotime($expiry);
            $preview = new \ReflectionMethod(UserService::class, 'nextResetDate');
            self::assertSame($expected, $preview->invoke(new UserService(), $method, $expires, $now));
            $due = new \ReflectionMethod(ResetTraffic::class, 'due');
            $scheduler = new ResetTraffic();
            $firstScheduledDate = null;
            for ($day = strtotime('tomorrow', $now); $day < $expires; $day = strtotime('+1 day', $day)) {
                if ($due->invoke($scheduler, $method, $expires, $day)) {
                    $firstScheduledDate = date('Y-m-d', $day);
                    break;
                }
            }
            self::assertSame($firstScheduledDate, $expected);
        } finally {
            date_default_timezone_set($timezone);
        }
    }
}
