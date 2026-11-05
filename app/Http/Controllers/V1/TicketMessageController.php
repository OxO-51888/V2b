<?php

namespace App\Http\Controllers\V1;

use App\Http\Controllers\Controller;
use App\Models\TicketMessage;
use App\Modules\Support\TicketMessageService;
use Illuminate\Http\Request;

class TicketMessageController extends Controller
{
    protected bool $staff = false;

    public function conversation(Request $request)
    {
        $data = $request->validate(['id' => ['required', 'integer', 'min:1']]);
        $actor = (int)$request->user['id'];
        $service = new TicketMessageService();
        $ticket = $service->ticket((int)$data['id'], $actor, $this->staff);
        $last = TicketMessage::where('ticket_id', $ticket->id)->whereNull('deleted_at')->orderByDesc('id')->first();
        return response()->json(['data' => ['id' => $ticket->id, 'subject' => $ticket->subject, 'status' => (int)$ticket->status,
            'reply_status' => (int)$ticket->reply_status, 'can_reply' => $this->staff || (!(int)$ticket->status && (!$last || (int)$last->user_id !== $actor)),
            'message' => $service->present($ticket, $actor, $this->staff)]])->header('Cache-Control', 'private, no-store');
    }

    public function edit(Request $request)
    {
        $data = $request->validate(['id' => ['required', 'integer', 'min:1'], 'message_id' => ['required', 'integer', 'min:1'],
            'revision' => ['required', 'integer', 'min:1'], 'message' => ['present', 'nullable', 'string', 'max:2000']]);
        (new TicketMessageService())->change((int)$data['id'], (int)$data['message_id'], (int)$request->user['id'],
            $this->staff, (int)$data['revision'], (string)($data['message'] ?? ''));
        return response()->json(['data' => true]);
    }

    public function remove(Request $request)
    {
        $data = $request->validate(['id' => ['required', 'integer', 'min:1'], 'message_id' => ['required', 'integer', 'min:1'],
            'revision' => ['required', 'integer', 'min:1']]);
        (new TicketMessageService())->change((int)$data['id'], (int)$data['message_id'], (int)$request->user['id'],
            $this->staff, (int)$data['revision'], null);
        return response()->json(['data' => true]);
    }

    public function image(Request $request)
    {
        $data = $request->validate(['id' => ['required', 'integer', 'min:1'], 'message_id' => ['required', 'integer', 'min:1'],
            'image_id' => ['required', 'string', 'regex:/\A[a-f0-9]{32}\z/D']]);
        return (new TicketMessageService())->image((int)$data['id'], (int)$data['message_id'], $data['image_id'],
            (int)$request->user['id'], $this->staff);
    }
}
