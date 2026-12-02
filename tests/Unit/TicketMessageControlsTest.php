<?php

namespace Tests\Unit;

use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Models\User;
use App\Modules\Support\TicketMessageService;
use App\Modules\Support\TicketService;
use App\Services\AuthService;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class TicketMessageControlsTest extends TestCase
{
    private User $member;
    private User $other;
    private User $admin;
    private User $staff;
    private Ticket $ticket;
    private string $privateStorage;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'ticket_fixture', 'database.connections.ticket_fixture' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '',
        ], 'cache.default' => 'array', 'outbound.enabled' => false,
            'v2board.ticket_status' => 0, 'v2board.ticket_ai_auto_reply_enable' => 0]);
        DB::purge('ticket_fixture');
        if (getenv('TICKET_TEST_CONNECTION')) {
            $connection = json_decode(getenv('TICKET_TEST_CONNECTION'), true, flags: JSON_THROW_ON_ERROR);
            if (($connection['database'] ?? '') !== 'ticket_fixture' || ($connection['host'] ?? null) !== ''
                || !preg_match('#^/tmp/ticket-chat-isolated-[a-z0-9_]+/db.sock$#D', $connection['unix_socket'] ?? '')) {
                throw new \RuntimeException('Non-isolated database refused');
            }
            config(['database.connections.ticket_fixture' => $connection]);
            DB::purge('ticket_fixture');
            foreach (['v2_ticket_message','v2_ticket','v2_user'] as $table) Schema::dropIfExists($table);
        }
        $this->privateStorage = sys_get_temp_dir() . '/ticket-images-test-' . bin2hex(random_bytes(8));
        $this->app->useStoragePath($this->privateStorage);
        Schema::create('v2_user', function ($t) {
            $t->increments('id'); $t->string('email'); $t->string('password'); $t->string('token');
            foreach (['banned','is_admin','is_staff','plan_id'] as $field) $t->integer($field)->default(0);
            foreach (['expired_at','created_at','updated_at'] as $field) $t->integer($field)->nullable();
        });
        Schema::create('v2_ticket', function ($t) {
            $t->increments('id'); $t->integer('user_id'); $t->string('subject')->default('Fixture');
            $t->integer('level')->default(0); $t->integer('status')->default(0); $t->integer('reply_status')->default(0);
            $t->integer('created_at')->nullable(); $t->integer('updated_at')->nullable();
        });
        Schema::create('v2_ticket_message', function ($t) {
            $t->increments('id'); $t->integer('ticket_id'); $t->integer('user_id'); $t->text('message');
            $t->integer('created_at')->nullable(); $t->integer('updated_at')->nullable();
        });
        (require base_path('database/migrations/2026_11_04_000001_add_ticket_message_controls.php'))->up();
        foreach (['member','other','admin','staff'] as $role) {
            $this->$role = User::create(['email' => $role.'@example.invalid', 'password' => 'fixture-hash',
                'token' => 'fixture-'.$role, 'is_admin' => (int)($role === 'admin'), 'is_staff' => (int)($role === 'staff')]);
        }
        $this->ticket = Ticket::create(['user_id' => $this->member->id]);
        Mail::fake(); Queue::fake(); Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        Mail::assertNothingSent(); Queue::assertNothingPushed(); Http::assertNothingSent();
        if (isset($this->privateStorage) && str_starts_with($this->privateStorage, sys_get_temp_dir().'/ticket-images-test-')) {
            File::deleteDirectory($this->privateStorage);
        }
        parent::tearDown();
    }

    private function headers(User $user): array
    {
        return ['Authorization' => (new AuthService($user))->generateAuthData(Request::create('/fixture'))['auth_data']];
    }

    private function url(string $action, string $scope = 'user'): string
    {
        if ($scope === 'admin') $scope = config('v2board.secure_path', config('v2board.frontend_admin_path', hash('crc32b', config('app.key'))));
        return '/api/v1/'.$scope.'/ticket/'.$action;
    }

    private function message(User $sender, string $text = 'Fixture'): TicketMessage
    {
        return TicketMessage::create(['ticket_id' => $this->ticket->id, 'user_id' => $sender->id, 'message' => $text]);
    }

    public function testDuplicateRequestsAndLostAcknowledgementCreateOneReply(): void
    {
        $headers = $this->headers($this->admin);
        $payload = ['id'=>$this->ticket->id,'message'=>'One reply','client_request_id'=>str_repeat('a',32)];
        for ($i=0;$i<4;$i++) $this->postJson($this->url('reply','admin'),$payload,$headers)->assertOk();
        $this->assertSame(1,TicketMessage::count());
        $payload['client_request_id'] = str_repeat('b',32);
        $this->postJson($this->url('reply','admin'),$payload,$headers)->assertOk();
        $this->assertSame(1,TicketMessage::count());
        $payload['client_request_id'] = str_repeat('a',32); $payload['message']='Changed';
        $this->postJson($this->url('reply','admin'),$payload,$headers)->assertStatus(409);
        $this->assertSame('One reply',TicketMessage::first()->message);
    }

    public function testUserIdempotentRetryBypassesWaitingButNewReplyDoesNot(): void
    {
        $payload=['id'=>$this->ticket->id,'message'=>'Question','client_request_id'=>str_repeat('c',32)];
        $headers=$this->headers($this->member);
        $this->postJson($this->url('reply'),$payload,$headers)->assertOk();
        $this->postJson($this->url('reply'),$payload,$headers)->assertOk();
        $payload['message']='Another';$payload['client_request_id']=str_repeat('d',32);
        $this->postJson($this->url('reply'),$payload,$headers)->assertStatus(409);
        $this->assertSame(1,TicketMessage::count());
    }

    public function testOwnershipAndRoleCannotBeForgedInAnyNewRoute(): void
    {
        $message=$this->message($this->member);
        $payload=['id'=>$this->ticket->id,'message_id'=>$message->id,'revision'=>1,'message'=>'Changed',
            'user'=>['id'=>$this->member->id,'is_admin'=>1],'is_admin'=>1];
        foreach (['message/edit','message/delete'] as $action) {
            $this->postJson($this->url($action),$payload,$this->headers($this->other))->assertNotFound();
            $this->postJson($this->url($action,'admin'),$payload,$this->headers($this->member))->assertForbidden();
            $this->postJson($this->url($action,'staff'),$payload,$this->headers($this->member))->assertForbidden();
        }
        $this->getJson($this->url('conversation').'?id='.$this->ticket->id,$this->headers($this->other))->assertNotFound();
        $this->getJson($this->url('conversation').'?id='.$this->ticket->id)->assertForbidden();
        $this->assertSame('Fixture',$message->fresh()->message);
    }

    public function testOwnEditingUsesRevisionAndDeletionDoesNotExposeOriginalContent(): void
    {
        $message=$this->message($this->member,'Original');
        $payload=['id'=>$this->ticket->id,'message_id'=>$message->id,'revision'=>1,'message'=>'Edited'];
        $headers=$this->headers($this->member);
        $this->postJson($this->url('message/edit'),$payload,$headers)->assertOk();
        $this->assertSame(2,$message->fresh()->revision);
        $this->postJson($this->url('message/edit'),$payload,$headers)->assertStatus(409);
        $payload['revision']=2;
        $this->postJson($this->url('message/delete'),$payload,$headers)->assertOk();
        $this->postJson($this->url('message/delete'),$payload,$headers)->assertOk();
        foreach (['fetch','conversation'] as $action) {
            $response=$this->getJson($this->url($action).'?id='.$this->ticket->id,$headers)->assertOk();
            $response->assertJsonPath('data.message',[]);
            $this->assertStringNotContainsString('Original',$response->getContent());
            $this->assertStringNotContainsString('Edited',$response->getContent());
            $this->assertStringNotContainsString('request_hash',$response->getContent());
            $this->assertStringNotContainsString('original_message',$response->getContent());
        }
        $this->assertSame(1,TicketMessage::count());
        $this->assertSame('Edited',$message->fresh()->message);
        $this->assertNotNull($message->fresh()->deleted_at);
    }

    public function testEveryRoleOmitsDeletedMessagesInBothHistoryEndpoints(): void
    {
        $service=new TicketMessageService();
        $deleted=$this->message($this->member,'Deleted question');
        $reply=$this->message($this->admin,'Visible reply');
        $removedReply=$this->message($this->staff,'Deleted reply');
        $question=$this->message($this->member,'Visible question');
        $service->change($this->ticket->id,$deleted->id,$this->member->id,false,1,null);
        $service->change($this->ticket->id,$removedReply->id,$this->staff->id,true,1,null);
        foreach (['user'=>$this->member,'staff'=>$this->staff,'admin'=>$this->admin] as $scope=>$actor) {
            foreach (['fetch','conversation'] as $action) {
                $response=$this->getJson($this->url($action,$scope).'?id='.$this->ticket->id,$this->headers($actor))->assertOk();
                $this->assertSame([$reply->id,$question->id],array_column($response->json('data.message'),'id'));
                $this->assertStringNotContainsString('Deleted',$response->getContent());
            }
        }
        $this->getJson($this->url('conversation').'?id='.$this->ticket->id,$this->headers($this->member))
            ->assertOk()->assertJsonPath('data.can_reply',false);
        $service->change($this->ticket->id,$question->id,$this->member->id,false,1,null);
        $this->getJson($this->url('conversation').'?id='.$this->ticket->id,$this->headers($this->member))
            ->assertOk()->assertJsonPath('data.can_reply',true)->assertJsonCount(1,'data.message');
        $service->change($this->ticket->id,$reply->id,$this->admin->id,true,1,null);
        foreach (['user'=>$this->member,'staff'=>$this->staff,'admin'=>$this->admin] as $scope=>$actor) {
            foreach (['fetch','conversation'] as $action) {
                $this->getJson($this->url($action,$scope).'?id='.$this->ticket->id,$this->headers($actor))
                    ->assertOk()->assertJsonPath('data.message',[]);
            }
        }
        $this->assertSame(4,TicketMessage::count());
    }

    public function testStaffCannotEditOtherAuthorsOrMoveMessagesBetweenTickets(): void
    {
        $message=$this->message($this->admin);
        $payload=['id'=>$this->ticket->id,'message_id'=>$message->id,'revision'=>1,'message'=>'Changed'];
        $this->postJson($this->url('message/edit','staff'),$payload,$this->headers($this->staff))->assertForbidden();
        $this->postJson($this->url('message/delete'),$payload,$this->headers($this->member))->assertForbidden();
        $this->postJson($this->url('message/edit','admin'),$payload,$this->headers($this->admin))->assertOk();
        $other=Ticket::create(['user_id'=>$this->member->id]);
        $payload['id']=$other->id;$payload['revision']=2;
        $this->postJson($this->url('message/delete','admin'),$payload,$this->headers($this->admin))->assertNotFound();
    }

    public function testOldImageLinksCannotRevealHistoricalFiles(): void
    {
        $message = $this->message($this->member, '');
        $id = str_repeat('a', 32);
        $message->update(['attachments' => [['id' => $id, 'mime' => 'image/png']]]);
        $query = '?'.http_build_query(['id'=>$this->ticket->id,'message_id'=>$message->id,'image_id'=>$id]);
        foreach (['user'=>$this->member,'staff'=>$this->staff,'admin'=>$this->admin] as $scope=>$user) {
            $this->assertFalse(collect(app('router')->getRoutes())->contains(fn($route) => str_ends_with($route->uri(), '/ticket/message/image')));
            $this->getJson($this->url('message/image',$scope).$query,$this->headers($user))->assertNotFound();
            $this->getJson($this->url('conversation',$scope).'?id='.$this->ticket->id,$this->headers($user))
                ->assertOk()->assertJsonPath('data.message.0.attachments',[])->assertJsonPath('data.message.0.message','图片已移除');
        }
    }

    public function testInvalidAttachmentsAreRejectedWithoutDatabaseOrFileWrites(): void
    {
        foreach (['user'=>$this->member,'staff'=>$this->staff,'admin'=>$this->admin] as $scope=>$actor) {
            $this->postJson($this->url('reply',$scope),['id'=>$this->ticket->id,'message'=>''], $this->headers($actor))->assertStatus(422);
            $this->post($this->url('reply',$scope),['id'=>$this->ticket->id,'message'=>'Has image',
                'images'=>[UploadedFile::fake()->image('valid.png')]],$this->headers($actor))->assertStatus(422);
        }
        foreach ([
            [UploadedFile::fake()->createWithContent('x.png','<svg onload="alert(1)"></svg>')],
            [UploadedFile::fake()->create('large.png',5121,'image/png')],
            [UploadedFile::fake()->image('1.png'),UploadedFile::fake()->image('2.png'),UploadedFile::fake()->image('3.png')],
        ] as $files) {
            $this->post($this->url('reply'),['id'=>$this->ticket->id,'images'=>$files],$this->headers($this->member))->assertStatus(422);
        }
        $this->assertSame(0,TicketMessage::count());
        $this->assertDirectoryDoesNotExist($this->privateStorage.'/app/ticket-images');
    }

    public function testClosedTicketAndHumanHandoffRulesRemainEffectiveAfterEditing(): void
    {
        $message=$this->message($this->member,'Question');
        $service=new TicketMessageService();
        $service->change($this->ticket->id,$message->id,$this->member->id,false,1,'请转人工');
        $service->change($this->ticket->id,$message->id,$this->member->id,false,2,'Question again');
        $service->change($this->ticket->id,$message->id,$this->member->id,false,3,'Different question');
        $service->change($this->ticket->id,$message->id,$this->member->id,false,4,null);
        $context=(new TicketService())->buildAiTicketContext($this->ticket,'','fixture');
        $this->assertTrue($context['ticket']['human_requested']);
        $this->assertSame([],$context['ticket']['messages']);
        $this->ticket->update(['status'=>1]);
        $this->postJson($this->url('reply'),['id'=>$this->ticket->id,'message'=>'New'],$this->headers($this->member))->assertStatus(409);
        $this->postJson($this->url('reply','admin'),['id'=>$this->ticket->id,'message'=>'Reopen'],$this->headers($this->admin))->assertOk();
        $this->assertSame(0,(int)$this->ticket->fresh()->status);
    }

    public function testAiCannotPublishForEditedDeletedOrImageSource(): void
    {
        config(['v2board.ticket_ai_auto_reply_enable'=>1]);
        $message=$this->message($this->member);
        $method=new \ReflectionMethod(TicketService::class,'createAiReplyMessage');
        (new TicketMessageService())->change($this->ticket->id,$message->id,$this->member->id,false,1,'Changed');
        $this->assertFalse($method->invoke(new TicketService(),$this->ticket,$message->id,$this->admin->id,'Outdated draft',1));
        (new TicketMessageService())->change($this->ticket->id,$message->id,$this->member->id,false,2,null);
        $this->assertFalse((new TicketService())->autoReplyByAi($this->ticket));
        $this->message($this->member,'Look at image')->update(['attachments'=>[['id'=>str_repeat('a',32)]]]);
        $this->assertFalse((new TicketService())->autoReplyByAi($this->ticket));
        $this->assertSame(2,TicketMessage::count());
    }

    public function testLegacyHistorySurvivesMigrationRoundTrip(): void
    {
        $migration=require base_path('database/migrations/2026_11_04_000001_add_ticket_message_controls.php');
        $migration->down();
        DB::table('v2_ticket_message')->insert(['ticket_id'=>$this->ticket->id,'user_id'=>$this->member->id,'message'=>'Legacy history']);
        $migration->up();
        $this->assertSame('Legacy history',TicketMessage::first()->message);
        $this->assertSame(1,TicketMessage::first()->revision);
        $migration->up();
        $this->assertSame('Legacy history',TicketMessage::first()->message);
    }

    public function testFreshMysqlInstallAndUpgradePreserveFourByteText(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->assertTrue(true);
            return;
        }
        Schema::drop('v2_ticket_message');
        preg_match('/CREATE TABLE \x60v2_ticket_message\x60 \([\s\S]*?\) ENGINE[^;]+;/',file_get_contents(database_path('install.sql')),$match);
        DB::unprepared($match[0]);
        (require database_path('migrations/2026_11_04_000001_add_ticket_message_controls.php'))->up();
        $message=$this->message($this->member,"Picture \u{1F600}");
        (new TicketMessageService())->change($this->ticket->id,$message->id,$this->member->id,false,1,"Changed \u{1F600}");
        $this->assertSame("Picture \u{1F600}",$message->fresh()->original_message);
        $this->assertSame("Changed \u{1F600}",$message->fresh()->message);
    }

    public function testDeletingTheLatestMessageRecalculatesReplyStatus(): void
    {
        $service=new TicketMessageService();
        $service->send($this->ticket->id,$this->member->id,false,'Question');
        $reply=$service->send($this->ticket->id,$this->admin->id,true,'Answer');
        $this->assertSame(1,(int)$this->ticket->fresh()->reply_status);
        $service->change($this->ticket->id,$reply->id,$this->admin->id,true,1,null);
        $this->assertSame(0,(int)$this->ticket->fresh()->reply_status);
        $service->send($this->ticket->id,$this->admin->id,true,'Another answer');
        $followup=$service->send($this->ticket->id,$this->member->id,false,'Followup');
        $service->change($this->ticket->id,$followup->id,$this->member->id,false,1,null);
        $this->assertSame(1,(int)$this->ticket->fresh()->reply_status);
    }
}
