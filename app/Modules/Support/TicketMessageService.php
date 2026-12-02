<?php

namespace App\Modules\Support;

use App\Models\Ticket;
use App\Models\TicketMessage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class TicketMessageService
{
    public function ticket(int $id, int $actor, bool $staff, bool $lock = false): Ticket
    {
        $query = Ticket::whereKey($id);
        if (!$staff) $query->where('user_id', $actor);
        if ($lock) $query->lockForUpdate();
        return $query->firstOrFail();
    }

    public function input(Request $request): array
    {
        abort_if($request->allFiles() || $request->has('images'), 422, '工单不支持发送图片');
        $data = $request->validate([
            'id' => ['required', 'integer', 'min:1'],
            'message' => ['nullable', 'string', 'max:2000'],
            'client_request_id' => ['nullable', 'string', 'regex:/\A[a-zA-Z0-9_-]{16,64}\z/D'],
        ]);
        $data['message'] = trim(str_replace(["\r\n", "\r"], "\n", $data['message'] ?? ''));
        return $data;
    }

    public function send(int $ticketId, int $actor, bool $staff, string $text, ?string $requestId = null): TicketMessage
    {
        $this->ticket($ticketId, $actor, $staff);
        $text = trim(str_replace(["\r\n", "\r"], "\n", $text));
        abort_if(mb_strlen($text) > 2000 || $text === '', 422, '请输入回复内容');
        abort_if($requestId !== null && !preg_match('/\A[a-zA-Z0-9_-]{16,64}\z/D', $requestId), 422, '请求编号无效');
        // Keep the original hash format for retries of pre-upgrade text messages.
        $hash = hash('sha256', json_encode([$text, []], JSON_THROW_ON_ERROR));
        return DB::transaction(function () use ($ticketId, $actor, $staff, $text, $requestId, $hash) {
            $ticket = $this->ticket($ticketId, $actor, $staff, true);
            if ($requestId) {
                $previous = TicketMessage::where('ticket_id', $ticketId)->where('user_id', $actor)->where('client_request_id', $requestId)->first();
                if ($previous) {
                    abort_unless(hash_equals((string)$previous->request_hash, $hash), 409, '发送内容已变化，请重新发送');
                    $previous->wasRecentlyCreated = false;
                    return $previous;
                }
            }
            $latest = TicketMessage::where('ticket_id', $ticketId)->orderByDesc('id')->first();
            if ($latest && !$latest->deleted_at && (int)$latest->user_id === $actor
                && $latest->created_at >= time() - 30 && $latest->request_hash === $hash) {
                $latest->wasRecentlyCreated = false;
                return $latest;
            }
            if (!$staff) {
                abort_if((int)$ticket->status !== 0, 409, '此工单已关闭');
                $lastActive = TicketMessage::where('ticket_id', $ticketId)->whereNull('deleted_at')->orderByDesc('id')->first();
                abort_if($lastActive && (int)$lastActive->user_id === $actor, 409, '请等待客服回复');
            }
            $message = TicketMessage::create(['ticket_id' => $ticketId, 'user_id' => $actor, 'message' => $text,
                'client_request_id' => $requestId, 'request_hash' => $hash]);
            if ($staff) $ticket->status = 0;
            $ticket->reply_status = (int)$ticket->user_id === $actor ? 0 : 1;
            $ticket->touch();
            return $message;
        }, 1);
    }

    public function present(Ticket $ticket, int $actor, bool $staff): array
    {
        return TicketMessage::where('ticket_id', $ticket->id)->whereNull('deleted_at')->orderBy('id')->get()->map(function ($message) use ($ticket, $actor, $staff) {
            $deleted = (bool)$message->deleted_at;
            $mine = (int)$message->user_id === $actor;
            return ['id' => $message->id, 'ticket_id' => $ticket->id,
                'is_me' => $staff ? (int)$message->user_id !== (int)$ticket->user_id : $mine,
                'can_edit' => $mine && !$deleted && ($staff || !(int)$ticket->status),
                'message' => $deleted ? '' : ($message->message === '' && $message->attachments ? '图片已移除' : $message->message),
                'created_at' => $message->created_at, 'edited_at' => $message->edited_at,
                'deleted_at' => $message->deleted_at, 'revision' => (int)$message->revision,
                'attachments' => []];
        })->all();
    }

    public function change(int $ticketId, int $messageId, int $actor, bool $staff, int $revision, ?string $text): void
    {
        DB::transaction(function () use ($ticketId, $messageId, $actor, $staff, $revision, $text) {
            $ticket = $this->ticket($ticketId, $actor, $staff, true);
            abort_if(!$staff && (int)$ticket->status !== 0, 409, '此工单已关闭');
            $message = TicketMessage::where('ticket_id', $ticketId)->whereKey($messageId)->lockForUpdate()->firstOrFail();
            abort_unless((int)$message->user_id === $actor, 403, '只能修改或删除自己发送的消息');
            if ($text === null && $message->deleted_at) return;
            abort_if($message->deleted_at || (int)$message->revision !== $revision, 409, '消息已变化，请刷新后再试');
            if ($text !== null) {
                $text = trim(str_replace(["\r\n", "\r"], "\n", $text));
                abort_if(mb_strlen($text) > 2000 || $text === '', 422, '消息内容不能为空');
                if ($text === $message->message) return;
                // Preserve explicit human-handoff requests even after a user edits their text.
                $policy = new TicketAiService();
                if ($message->original_message === null
                    || $policy->ticketTextRequestsHuman((string)$message->message)) {
                    $message->original_message = $message->message;
                }
                $message->message = $text;
                $message->edited_at = time();
            } else {
                $message->deleted_at = time();
            }
            $message->revision = (int)$message->revision + 1;
            $message->save();
            if ($text === null) {
                $last = TicketMessage::where('ticket_id', $ticketId)->whereNull('deleted_at')->orderByDesc('id')->first(['user_id']);
                $ticket->reply_status = $last && (int)$last->user_id !== (int)$ticket->user_id ? 1 : 0;
            }
            $ticket->touch();
            Log::info('Ticket message changed', ['ticket_id' => $ticketId, 'message_id' => $messageId,
                'actor_id' => $actor, 'operation' => $text === null ? 'delete' : 'edit']);
        }, 1);
    }

}
