<?php

require getenv('TICKET_TEST_BOOTSTRAP');
$app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$connection = json_decode(getenv('TICKET_TEST_CONNECTION') ?: '', true);
if (($connection['database'] ?? '') !== 'ticket_fixture' || ($connection['host'] ?? null) !== ''
    || !preg_match('#^/tmp/ticket-chat-isolated-[a-z0-9_]+/db.sock$#D', $connection['unix_socket'] ?? '')) {
    throw new RuntimeException('Non-isolated database refused');
}
config(['database.default'=>'fixture','database.connections.fixture'=>$connection,'cache.default'=>'array',
    'outbound.enabled'=>false,'v2board.ticket_ai_auto_reply_enable'=>0]);
$mode=$argv[1];
$service=new App\Modules\Support\TicketMessageService();
if ($mode==='init') {
    Illuminate\Support\Facades\DB::table('v2_ticket_message')->delete();
    App\Models\Ticket::create(['id'=>99,'user_id'=>1,'subject'=>'concurrency']);
    // Model guards the id; get the actual fixture id for the worker processes.
    echo App\Models\Ticket::max('id');
} elseif ($mode==='send') {
    $message=$service->send((int)$argv[2],3,true,'Concurrent reply',str_repeat('a',32));
    echo $message->id;
} elseif ($mode==='edit') {
    try {$service->change((int)$argv[2],(int)$argv[3],3,true,1,'Concurrent edit '.$argv[4]);echo 'saved';}
    catch (Symfony\Component\HttpKernel\Exception\HttpException $e) {if($e->getStatusCode()!==409)throw $e;echo 'conflict';}
} else {
    $rows=App\Models\TicketMessage::where('ticket_id',(int)$argv[2])->get();
    if($rows->count()!==1)throw new RuntimeException('Duplicate message persisted');
    echo json_encode(['count'=>$rows->count(),'id'=>$rows[0]->id,'revision'=>$rows[0]->revision]);
}
