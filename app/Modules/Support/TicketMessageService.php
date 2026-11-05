<?php

namespace App\Modules\Support;

use App\Models\Ticket;
use App\Models\TicketMessage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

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
        $data = $request->validate([
            'id' => ['required', 'integer', 'min:1'],
            'message' => ['nullable', 'string', 'max:2000'],
            'client_request_id' => ['nullable', 'string', 'regex:/\A[a-zA-Z0-9_-]{16,64}\z/D'],
            'images' => ['sometimes', 'array', 'max:2'],
            'images.*' => ['file', 'max:5120'],
        ]);
        $data['message'] = trim(str_replace(["\r\n", "\r"], "\n", $data['message'] ?? ''));
        $data['images'] = $request->file('images', []);
        return $data;
    }

    public function send(int $ticketId, int $actor, bool $staff, string $text, ?string $requestId = null, array $files = []): TicketMessage
    {
        $this->ticket($ticketId, $actor, $staff);
        $text = trim(str_replace(["\r\n", "\r"], "\n", $text));
        abort_if(mb_strlen($text) > 2000 || ($text === '' && !$files), 422, '请输入内容或添加图片');
        abort_if($requestId !== null && !preg_match('/\A[a-zA-Z0-9_-]{16,64}\z/D', $requestId), 422, '请求编号无效');
        abort_if(count($files) > 2, 422, '每条消息最多两张图片');
        foreach ($files as $file) {
            abort_unless($file instanceof \Illuminate\Http\UploadedFile && $file->isValid() && $file->getSize() <= 5242880, 422, '图片不能超过 5 MB');
        }
        $hash = hash('sha256', json_encode([$text, array_map(fn($file) => hash_file('sha256', $file->getRealPath()), $files)], JSON_THROW_ON_ERROR));
        $imageService = new TicketImageService();
        $stored = [];
        try {
            return DB::transaction(function () use ($ticketId, $actor, $staff, $text, $requestId, $hash, $files, $imageService, &$stored) {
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
                if ($files) {
                    $key = 'ticket-images:' . $actor;
                    abort_if(RateLimiter::tooManyAttempts($key, 10), 429, '图片发送过于频繁，请稍后再试');
                    RateLimiter::hit($key, 60);
                    $stored = $imageService->store($ticketId, $imageService->prepare($files));
                }
                $message = TicketMessage::create(['ticket_id' => $ticketId, 'user_id' => $actor, 'message' => $text,
                    'client_request_id' => $requestId, 'request_hash' => $hash, 'attachments' => $stored ?: null]);
                if ($staff) $ticket->status = 0;
                $ticket->reply_status = (int)$ticket->user_id === $actor ? 0 : 1;
                $ticket->touch();
                return $message;
            }, 1);
        } catch (\Throwable $error) {
            $imageService->remove($ticketId, $stored);
            throw $error;
        }
    }

    public function present(Ticket $ticket, int $actor, bool $staff): array
    {
        return TicketMessage::where('ticket_id', $ticket->id)->orderBy('id')->get()->map(function ($message) use ($ticket, $actor, $staff) {
            $deleted = (bool)$message->deleted_at;
            $mine = (int)$message->user_id === $actor;
            return ['id' => $message->id, 'ticket_id' => $ticket->id,
                'is_me' => $staff ? (int)$message->user_id !== (int)$ticket->user_id : $mine,
                'can_edit' => $mine && !$deleted && ($staff || !(int)$ticket->status),
                'message' => $deleted ? '' : $message->message,
                'created_at' => $message->created_at, 'edited_at' => $message->edited_at,
                'deleted_at' => $message->deleted_at, 'revision' => (int)$message->revision,
                'attachments' => $deleted ? [] : array_map(fn($image) => array_intersect_key($image,
                    array_flip(['id', 'mime', 'width', 'height', 'bytes'])), $message->attachments ?? [])];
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
                abort_if(mb_strlen($text) > 2000 || ($text === '' && !$message->attachments), 422, '消息内容不能为空');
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

    public function image(int $ticketId, int $messageId, string $imageId, int $actor, bool $staff)
    {
        $this->ticket($ticketId, $actor, $staff);
        $message = TicketMessage::where('ticket_id', $ticketId)->whereKey($messageId)->whereNull('deleted_at')->firstOrFail();
        $image = collect($message->attachments ?? [])->firstWhere('id', $imageId);
        abort_unless($image, 404);
        $path = (new TicketImageService())->path($ticketId, $imageId);
        abort_unless(is_file($path) && filesize($path) <= 3145728, 404);
        return response(file_get_contents($path), 200, ['Content-Type' => $image['mime'], 'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'; sandbox"]);
    }
}
