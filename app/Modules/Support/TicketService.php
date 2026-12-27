<?php
namespace App\Modules\Support;

use App\Modules\Support\TicketAiService as AiRiskService;


use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class TicketService {
    public function reply($ticket, $message, $userId, $requestId = null)
    {
        return (new TicketMessageService())->send((int)$ticket->id, (int)$userId, false, (string)$message, $requestId);
    }

    public function replyByAdmin($ticketId, $message, $userId, $requestId = null):void
    {
        (new TicketMessageService())->send((int)$ticketId, (int)$userId, true, (string)$message, $requestId);
    }

    public function autoReplyByAi(Ticket $ticket, $question = '', $source = 'user_ticket')
    {
        if (!(int)config('v2board.ticket_ai_auto_reply_enable', 0)) {
            return false;
        }
        if ((int)$ticket->status !== 0) {
            return false;
        }

        $lastUserMessage = TicketMessage::where('ticket_id', $ticket->id)
            ->where('user_id', $ticket->user_id)
            ->orderBy('id', 'DESC')
            ->first();
        if (!$lastUserMessage || $lastUserMessage->deleted_at || $lastUserMessage->attachments || trim((string)$lastUserMessage->message) === '') {
            return false;
        }
        if (TicketMessage::where('ticket_id', $ticket->id)->where('id', '>', $lastUserMessage->id)->exists()) {
            return false;
        }

        $cacheKey = 'TICKET_AI_AUTO_REPLY_' . $ticket->id . '_' . $lastUserMessage->id;
        if (!Cache::add($cacheKey, 1, 600)) {
            return false;
        }

        $adminId = User::where('is_admin', 1)->orderBy('id')->value('id');
        if (!$adminId) {
            Log::warning('ticket AI auto reply skipped: admin user not found', [
                'ticket_id' => $ticket->id
            ]);
            return false;
        }

        $lastUserMessageId = $lastUserMessage->id;
        $stage = 'context';
        try {
            $context = $this->buildAiTicketContext($ticket, $lastUserMessage->message, $source);
            $aiRiskService = new AiRiskService();
            $skipReason = $aiRiskService->ticketAutoReplySkipReason($context);
            if ($skipReason) {
                Log::info('ticket AI auto reply skipped by policy: ' . $skipReason);
                return false;
            }

            $stage = 'generation';
            $draft = $aiRiskService->generateTicketReplyDraft($context, (array)config('v2board', []));
            $blockReason = $aiRiskService->ticketAutoPublishBlockReason($draft, $context);
            if ($blockReason) {
                Log::warning('ticket AI auto reply blocked by publish gate: ' . $blockReason);
                return false;
            }
            $stage = 'publication';
            $sent = $this->createAiReplyMessage($ticket, $lastUserMessageId, $adminId, $draft, (int)$lastUserMessage->revision);
            if (!$sent) Log::info('ticket AI auto reply skipped: state_changed');
            return $sent;
        } catch (Throwable $exception) {
            Log::warning('ticket AI auto reply failed: ' . $stage . '/' . $this->failureCategory($exception));
            return false;
        }
    }

    // The database logger redacts free-form context. Only emit fixed, non-sensitive labels.
    private function failureCategory(Throwable $error): string
    {
        if ($error instanceof \GuzzleHttp\Exception\ConnectException) return 'connection_or_timeout';
        if ($error instanceof \Illuminate\Database\QueryException) return 'database';
        if (in_array($error->getCode(), [400, 401, 403, 404, 408, 429, 500, 502, 503, 504], true)) {
            return 'http_' . $error->getCode();
        }
        return match ($error->getMessage()) {
            '工单复核格式异常，未自动发送' => 'review_format',
            '工单草稿需要人工复核，未自动发送' => 'review_rejected',
            '工单回复方向未完成复核，未自动发送' => 'direction_not_reviewed',
            'ticket OpenAI response was truncated; not published' => 'truncated',
            'ticket AI returned empty response', 'ticket OpenAI returned empty response' => 'empty',
            'ticket OpenAI API key is empty', 'ticket AI base URL is empty', 'ticket AI model is empty' => 'configuration',
            default => 'other',
        };
    }

    private function createAiReplyMessage(Ticket $ticket, $lastUserMessageId, $adminId, $message, ?int $revision = null): bool
    {
        $created = DB::transaction(function () use ($ticket, $lastUserMessageId, $adminId, $message, $revision) {
            $freshTicket = Ticket::where('id', $ticket->id)->lockForUpdate()->first();
            if (!$freshTicket || (int)$freshTicket->status !== 0 || !(int)config('v2board.ticket_ai_auto_reply_enable', 0)) {
                return null;
            }

            // Serialize AI, user, and staff replies on the same ticket.
            if (TicketMessage::where('ticket_id', $freshTicket->id)->where('id', '>', $lastUserMessageId)->exists()) {
                return null;
            }
            $source = TicketMessage::where('ticket_id', $freshTicket->id)->whereKey($lastUserMessageId)->first();
            if (!$source || $source->deleted_at || ($revision !== null && (int)$source->revision !== $revision)) return null;
            if ($this->ticketRequiresHuman($freshTicket)) {
                return null;
            }
            $ticketMessage = TicketMessage::create([
                'user_id' => $adminId,
                'ticket_id' => $freshTicket->id,
                'message' => $message
            ]);
            $freshTicket->reply_status = 1;
            if (!$ticketMessage || !$freshTicket->save()) {
                throw new \RuntimeException('Ticket reply could not be saved');
            }
            return [$freshTicket, $ticketMessage];
        });

        if (!$created) {
            return false;
        }
        return true;
    }

    private function ticketRequiresHuman(Ticket $ticket): bool
    {
        $service = new AiRiskService();
        if ($service->ticketTextRequestsHuman((string)$ticket->subject)) {
            return true;
        }
        $requested = false;
        // Handoff policy uses all original user messages, not the model's truncated history.
        TicketMessage::where('ticket_id', $ticket->id)
            ->where('user_id', $ticket->user_id)
            ->select(['id', 'message', 'original_message'])
            ->chunkById(100, function ($messages) use ($service, &$requested) {
                foreach ($messages as $message) {
                    if ($service->ticketTextRequestsHuman((string)$message->message)
                        || $service->ticketTextRequestsHuman((string)$message->original_message)) {
                        $requested = true;
                        return false;
                    }
                }
            });
        return $requested;
    }

    public function buildAiTicketContext(Ticket $ticket, $question, $source)
    {
        $user = User::where('id', $ticket->user_id)->first();
        $messages = TicketMessage::where('ticket_id', $ticket->id)
            ->whereNull('deleted_at')
            ->orderBy('id', 'DESC')
            ->limit(120)
            ->get()
            ->reverse()
            ->map(function ($message) use ($ticket) {
                return [
                    'from' => (int)$message->user_id === (int)$ticket->user_id ? 'user' : 'staff',
                    'message' => mb_substr((string)$message->message, 0, 1200),
                    'is_ai' => (int)$message->user_id !== (int)$ticket->user_id && (bool)preg_match('/AI\s*小助手/u', (string)$message->message),
                    'created_at' => $message->created_at
                ];
            })
            ->values()
            ->all();

        if (trim((string)$question) === '') {
            foreach (array_reverse($messages) as $message) {
                if ($message['from'] === 'user') {
                    $question = $message['message'];
                    break;
                }
            }
        }

        return [
            'question' => mb_substr((string)$question, 0, 1200),
            'source' => $source,
            'ticket' => [
                'id' => $ticket->id,
                'subject' => $ticket->subject,
                'level' => $ticket->level,
                'status' => $ticket->status,
                'human_requested' => $this->ticketRequiresHuman($ticket),
                'user_email' => $user ? $user->email : '',
                'messages' => $messages
            ]
        ];
    }

}
