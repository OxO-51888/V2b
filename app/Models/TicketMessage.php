<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TicketMessage extends Model
{
    protected $table = 'v2_ticket_message';
    protected $dateFormat = 'U';
    protected $guarded = ['id'];
    protected $hidden = ['request_hash', 'client_request_id', 'original_message', 'attachments'];
    protected $casts = [
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
        'attachments' => 'array',
        'revision' => 'integer',
        'edited_at' => 'integer',
        'deleted_at' => 'integer'
    ];
}
