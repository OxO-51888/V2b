<?php

namespace App\Http\Controllers\V1\User;

use App\Http\Controllers\Controller;
use App\Http\Requests\User\TicketSave;
use App\Http\Requests\User\TicketWithdraw;
use App\Models\User;
use App\Models\Order;
use App\Services\TicketService;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Utils\Dict;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TicketController extends Controller
{
    public function fetch(Request $request)
    {
        $userId = $request->user['id'];
        $ticketId = $request->input('id');

        if ($ticketId) {
            $ticket = Ticket::where('id', $ticketId)
                ->where('user_id', $userId)
                ->firstOrFail();

            $ticket['message'] = (new \App\Modules\Support\TicketMessageService())->present($ticket, (int)$userId, false);

            return response(['data' => $ticket]);

        }
        $query = Ticket::where('user_id', $userId)->orderBy('created_at', 'DESC');
        $summary = $request->query('summary') === '1';
        if (!$summary && $request->query('revision') !== '1') {
            return response(['data' => $query->get()]);
        }

        // Use the same snapshot for the revision and the response. Polls skip
        // model hydration, ticket text and message queries, even for long histories.
        $rows = $summary
            ? $query->toBase()->get(['id', 'status', 'reply_status', 'updated_at', 'created_at'])
            : $query->get();
        $versions = [];
        $open = [];
        foreach ($rows as $item) {
            $id = (int)$item->id;
            $status = (int)$item->status;
            $reply = (int)$item->reply_status;
            $updated = (int)$item->updated_at;
            $created = (int)$item->created_at;
            $versions[$id] = [$status, $reply, $updated, $created];
            if ($summary && $status === 0) {
                $open[] = ['id' => $id, 'status' => $status, 'reply_status' => $reply,
                    'updated_at' => $updated, 'created_at' => $created];
            }
        }
        ksort($versions, SORT_NUMERIC);
        $revision = hash('sha256', json_encode($versions, JSON_THROW_ON_ERROR));
        if ($summary) return response(['data' => $open, 'summary' => true, 'revision' => $revision]);
        return response(['data' => $rows, 'revision' => $revision]);
    }

    public function save(TicketSave $request)
    {
        try {
            DB::beginTransaction();
            if ((int)Ticket::where('status', 0)->where('user_id', $request->user['id'])->lockForUpdate()->count()) {
                abort(500, __('There are other unresolved tickets'));
            }

            // 获取工单状态
            $ticketStatus = config('v2board.ticket_status', 0);

            switch ($ticketStatus) {
                case 0:
                    // 完全开放，不禁止任何工单
                    break;
                case 1:
                    // 仅限有付费订单用户
                    $hasOrder = Order::where('user_id', $request->user['id'])
                        ->whereIn('status', [3, 4])
                        ->exists();

                    if (!$hasOrder) {
                        abort(500, __('请先购买套餐'));
                    }
                    break;
                case 2:
                    // 完全禁止所有工单
                    abort(500, __('当前套餐不允许发起工单'));
                    break;
                default:
                    // 处理未知状态
                    abort(500, __('未知的工单状态'));
            }

            $ticketData = $request->only(['subject', 'level']) + ['user_id' => $request->user['id']];
            $ticket = Ticket::create($ticketData);

            TicketMessage::create([
                'user_id' => $request->user['id'],
                'ticket_id' => $ticket->id,
                'message' => $request->input('message')
            ]);

            DB::commit();
            $this->scheduleAiAutoReply($ticket, $request->input('message'), 'new_ticket');
            return response([
                'data' => true
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }
    }

    public function reply(Request $request)
    {
        if (empty($request->input('id'))) {
            abort(500, __('Invalid parameter'));
        }
        $data = (new \App\Modules\Support\TicketMessageService())->input($request);
        $ticket = Ticket::where('id', $request->input('id'))
            ->where('user_id', $request->user['id'])
            ->first();
        if (!$ticket) {
            abort(500, __('Ticket does not exist'));
        }
        $ticketService = new TicketService();
        $message = $ticketService->reply($ticket, $data['message'], $request->user['id'], $data['client_request_id'] ?? null);
        if ($message->wasRecentlyCreated && $data['message'] !== '') $this->scheduleAiAutoReply($ticket, $data['message'], 'user_reply');
        return response([
            'data' => true
        ]);
    }

    private function scheduleAiAutoReply(Ticket $ticket, $message, $source)
    {
        $message = (string)$message;
        app()->terminating(function () use ($ticket, $message, $source) {
            $freshTicket = Ticket::where('id', $ticket->id)->first();
            if (!$freshTicket) {
                return;
            }
            (new TicketService())->autoReplyByAi($freshTicket, $message, $source);
        });
    }


    public function close(Request $request)
    {
        if (empty($request->input('id'))) {
            abort(500, __('Invalid parameter'));
        }
        $ticket = Ticket::where('id', $request->input('id'))
            ->where('user_id', $request->user['id'])
            ->first();
        if (!$ticket) {
            abort(500, __('Ticket does not exist'));
        }
        $ticket->status = 1;
        if (!$ticket->save()) {
            abort(500, __('Close failed'));
        }
        return response([
            'data' => true
        ]);
    }

    private function getLastMessage($ticketId)
    {
        return TicketMessage::where('ticket_id', $ticketId)
            ->orderBy('id', 'DESC')
            ->first();
    }

    public function withdraw(TicketWithdraw $request)
    {
        if ((int)config('v2board.withdraw_close_enable', 0)) {
            abort(500, 'user.ticket.withdraw.not_support_withdraw');
        }
        if (
			!in_array(
				$request->input('withdraw_method'),
				config(
					'v2board.commission_withdraw_method',
					Dict::WITHDRAW_METHOD_WHITELIST_DEFAULT
				)
			)
		) {
            abort(500, __('Unsupported withdrawal method'));
        }
        $user = User::find($request->user['id']);
        $limit = config('v2board.commission_withdraw_limit', 100);
        if ($limit > ($user->commission_balance / 100)) {
            abort(500, __('The current required minimum withdrawal commission is :limit', ['limit' => $limit]));
        }
        DB::beginTransaction();
        $subject = __('[Commission Withdrawal Request] This ticket is opened by the system');
        $ticket = Ticket::create([
            'subject' => $subject,
            'level' => 2,
            'user_id' => $request->user['id']
        ]);
        if (!$ticket) {
            DB::rollback();
            abort(500, __('Failed to open ticket'));
        }
        $message = sprintf(
			"%s\r\n%s",
            __('Withdrawal method') . "：" . $request->input('withdraw_method'),
            __('Withdrawal account') . "：" . $request->input('withdraw_account')
        );
        $ticketMessage = TicketMessage::create([
            'user_id' => $request->user['id'],
            'ticket_id' => $ticket->id,
            'message' => $message
        ]);
        if (!$ticketMessage) {
            DB::rollback();
            abort(500, __('Failed to open ticket'));
        }
        DB::commit();
        return response([
            'data' => true
        ]);
    }

}
