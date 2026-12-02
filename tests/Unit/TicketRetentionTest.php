<?php

namespace Tests\Unit;

use App\Modules\Support\TicketRetention;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use Tests\Support\OrderDatabase;

class TicketRetentionTest extends TestCase
{
    private $db;
    private string $directory;
    private const CUTOFF = 1700000000;

    protected function setUp(): void
    {
        $connection = null;
        if (getenv('TICKET_TEST_CONNECTION')) {
            $connection = json_decode(getenv('TICKET_TEST_CONNECTION'), true, flags: JSON_THROW_ON_ERROR);
            if (($connection['database'] ?? '') !== 'ticket_fixture' || ($connection['host'] ?? null) !== ''
                || !preg_match('#^/tmp/ticket-chat-isolated-[a-z0-9_]+/db.sock$#D', $connection['unix_socket'] ?? '')) {
                throw new \RuntimeException('Non-isolated database refused');
            }
        }
        [, $this->db] = OrderDatabase::boot($connection);
        $schema = $this->db->getSchemaBuilder();
        foreach (['v2_ticket_message', 'v2_ticket', 'v2_user', 'v2_order'] as $name) $schema->dropIfExists($name);
        $schema->create('v2_ticket', function ($t) {
            $t->increments('id'); $t->integer('status')->default(1); $t->integer('updated_at')->nullable();
        });
        $schema->create('v2_ticket_message', function ($t) {
            $t->increments('id'); $t->integer('ticket_id')->index();
            foreach (['created_at', 'updated_at', 'edited_at', 'deleted_at'] as $field) $t->integer($field)->nullable();
        });
        foreach (['v2_user', 'v2_order'] as $name) {
            $schema->create($name, function ($t) { $t->increments('id'); $t->string('state'); });
            $this->db->table($name)->insert(['state' => 'must remain unchanged']);
        }
        $this->directory = sys_get_temp_dir() . '/ticket-retention-test-' . bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
    }

    protected function tearDown(): void
    {
        foreach (['v2_user', 'v2_order'] as $name) $this->assertSame('must remain unchanged', $this->db->table($name)->value('state'));
        $this->db->disconnect();
        Facade::clearResolvedInstances();
        $this->removeFixture($this->directory);
    }

    private function removeFixture(string $path): void
    {
        if (is_link($path)) {
            if (PHP_OS_FAMILY === 'Windows' && is_dir($path)) rmdir($path);
            else unlink($path);
            return;
        }
        if (is_file($path)) { unlink($path); return; }
        foreach (new \DirectoryIterator($path) as $item) if (!$item->isDot()) $this->removeFixture($item->getPathname());
        rmdir($path);
    }

    private function service(): TicketRetention
    {
        return new class($this->directory) extends TicketRetention {
            public $afterBatch;
            public int $pauses = 0;
            public bool $failImages = false;
            public function __construct(private string $root) {}
            protected function cutoff(): int { return 1700000000; }
            protected function imageRoot(): string { return $this->root . '/images'; }
            protected function pause(): void { $this->pauses++; if ($this->afterBatch) ($this->afterBatch)(); }
            protected function removeImages(int $id): bool { return $this->failImages ? false : parent::removeImages($id); }
        };
    }

    private function ticket(?int $date = 1, int $status = 1): int
    {
        return $this->db->table('v2_ticket')->insertGetId(['status' => $status, 'updated_at' => $date]);
    }

    private function image(int $id): string
    {
        $dir = $this->directory . '/images/' . $id;
        if (!is_dir($dir)) mkdir($dir, 0700, true);
        $file = $dir . '/' . str_repeat('a', 32);
        file_put_contents($file, 'isolated image fixture');
        return $file;
    }

    public function testThirtyDayPolicyUsesExistingFiveAmSchedule(): void
    {
        $this->assertSame(30, TicketRetention::KEEP_DAYS);
        $this->assertSame(100, TicketRetention::BATCH_SIZE);
        $cutoff = (new \ReflectionMethod(TicketRetention::class, 'cutoff'))->invoke(new TicketRetention());
        $this->assertEqualsWithDelta(time() - 30 * 86400, $cutoff, 1);
        $root = dirname(__DIR__, 2);
        $this->assertStringContainsString("command('reset:log')->dailyAt('05:00')->timezone('Asia/Shanghai')", file_get_contents($root . '/app/Console/Kernel.php'));
        $this->assertStringContainsString('(new TicketRetention())->prune()', file_get_contents($root . '/app/Console/Commands/ResetLog.php'));
    }

    public function testOnlyInactiveClosedTicketsAndTheirMessagesAndImagesAreRemoved(): void
    {
        $old = $this->ticket(); $open = $this->ticket(1, 0); $new = $this->ticket(self::CUTOFF);
        $oldImage = $this->image($old); $openImage = $this->image($open); $newImage = $this->image($new);
        foreach ([$old, $open, $new] as $id) $this->db->table('v2_ticket_message')->insert(['ticket_id' => $id, 'created_at' => 1]);
        $result = $this->service()->prune();
        $this->assertSame(1, $result['tickets']); $this->assertSame(1, $result['messages']);
        $this->assertFileDoesNotExist($oldImage); $this->assertFileExists($openImage); $this->assertFileExists($newImage);
        $this->assertSame([$open, $new], $this->db->table('v2_ticket')->orderBy('id')->pluck('id')->all());
        $this->assertSame(2, $this->db->table('v2_ticket_message')->count());
    }

    public function testBoundaryFutureAndUnknownDatesAreRetained(): void
    {
        foreach ([self::CUTOFF - 1, self::CUTOFF, self::CUTOFF + 1, null, 0, -1] as $date) $this->ticket($date);
        $this->assertSame(1, $this->service()->prune()['tickets']);
        $this->assertSame([2,3,4,5,6], $this->db->table('v2_ticket')->orderBy('id')->pluck('id')->all());
    }

    public function testRecentReplyEditAndDeletionProtectStaleTicketTimestamp(): void
    {
        foreach (['created_at', 'updated_at', 'edited_at', 'deleted_at'] as $field) {
            $this->db->table('v2_ticket_message')->insert(['ticket_id' => $this->ticket(), $field => self::CUTOFF]);
        }
        $this->assertSame(0, $this->service()->prune()['tickets']);
        $this->assertSame(4, $this->db->table('v2_ticket_message')->count());
    }

    public function testStatusChangedAfterSelectionIsRecheckedUnderLock(): void
    {
        $id = $this->ticket(); $changed = false;
        $this->db->listen(function ($query) use (&$changed, $id) {
            if (!$changed && str_starts_with($query->sql, 'select') && str_contains($query->sql, 'limit 100')) {
                $changed = true;
                $this->db->table('v2_ticket')->where('id', $id)->update(['status' => 0]);
            }
        });
        $this->assertSame(0, $this->service()->prune()['tickets']);
        $this->assertTrue($changed);
    }

    public function testFreshlyTouchedTicketIsRecheckedUnderLock(): void
    {
        $id = $this->ticket(); $changed = false;
        $this->db->listen(function ($query) use (&$changed, $id) {
            if (!$changed && str_starts_with($query->sql, 'select') && str_contains($query->sql, 'limit 100')) {
                $changed = true;
                $this->db->table('v2_ticket')->where('id', $id)->update(['updated_at' => self::CUTOFF]);
            }
        });
        $this->assertSame(0, $this->service()->prune()['tickets']);
        $this->assertTrue($changed);
    }

    public function testBoundedBatchesHighWaterMarkAndRerun(): void
    {
        for ($i = 0; $i < 201; $i++) $this->ticket($i % 2 ? self::CUTOFF : 1);
        $service = $this->service();
        $service->afterBatch = function () { $this->ticket(); };
        $result = $service->prune();
        $this->assertSame(201, $result['scanned']); $this->assertSame(101, $result['tickets']);
        $this->assertSame(2, $service->pauses);
        $this->assertSame(2, $this->service()->prune()['tickets']);
        $this->assertSame(0, $this->service()->prune()['tickets']);
    }

    public function testDatabaseFailureRollsBackMessagesBeforeTouchingImages(): void
    {
        $id = $this->ticket(); $image = $this->image($id);
        $this->db->table('v2_ticket_message')->insert(['ticket_id' => $id, 'created_at' => 1]);
        $mysql = $this->db->getDriverName() === 'mysql';
        $this->db->unprepared($mysql
            ? "CREATE TRIGGER refuse_ticket_delete BEFORE DELETE ON v2_ticket FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture failure'"
            : "CREATE TRIGGER refuse_ticket_delete BEFORE DELETE ON v2_ticket BEGIN SELECT RAISE(ABORT, 'fixture failure'); END");
        try { $this->service()->prune(); $this->fail('Expected delete failure'); }
        catch (\Illuminate\Database\QueryException $e) {}
        $this->assertSame(1, $this->db->table('v2_ticket')->count());
        $this->assertSame(1, $this->db->table('v2_ticket_message')->count());
        $this->assertFileExists($image);
        $this->db->unprepared('DROP TRIGGER refuse_ticket_delete');
        $this->assertSame(1, $this->service()->prune()['tickets']);
    }

    public function testImageFailureIsRetriedWithoutDeletingActiveTicketFiles(): void
    {
        $image = $this->image($this->ticket());
        $activeImage = $this->image($this->ticket(1, 0));
        $service = $this->service(); $service->failImages = true;
        $this->assertSame(1, $service->prune()['imageErrors']);
        $this->assertFileExists($image);
        $this->assertSame(0, $this->service()->prune()['orphanErrors']);
        $this->assertFileDoesNotExist($image); $this->assertFileExists($activeImage);
    }

    public function testOrphanDirectoryFromInterruptedCleanupIsRemoved(): void
    {
        $image = $this->image(100);
        $this->service()->prune();
        $this->assertFileDoesNotExist($image);
        $this->assertDirectoryDoesNotExist(dirname($image));
    }

    public function testSymlinksNestedFoldersAndUnknownFilesAreNeverFollowed(): void
    {
        $outside = $this->directory . '/outside'; mkdir($outside);
        $target = $outside . '/' . str_repeat('a', 32); file_put_contents($target, 'must remain');
        mkdir($this->directory . '/images');
        symlink($outside, $this->directory . '/images/100');
        mkdir($this->directory . '/images/101');
        symlink($target, $this->directory . '/images/101/' . str_repeat('b', 32));
        mkdir($this->directory . '/images/102');
        file_put_contents($this->directory . '/images/102/unknown.txt', 'keep');
        mkdir($this->directory . '/images/102/nested');
        $this->assertSame(3, $this->service()->prune()['orphanErrors']);
        $this->assertSame('must remain', file_get_contents($target));
        $this->assertFileExists($this->directory . '/images/102/unknown.txt');
    }

    public function testSymlinkedImageRootIsRejected(): void
    {
        mkdir($this->directory . '/outside');
        symlink($this->directory . '/outside', $this->directory . '/images');
        $this->assertSame(1, $this->service()->prune()['orphanErrors']);
    }
}
