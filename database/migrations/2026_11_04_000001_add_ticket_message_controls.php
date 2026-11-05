<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        $columns = Schema::getColumnListing('v2_ticket_message');
        $fields = ['client_request_id', 'request_hash', 'attachments', 'original_message', 'revision', 'edited_at', 'deleted_at'];
        if (count(array_intersect($fields, $columns)) === count($fields)) {
            if (!Schema::hasIndex('v2_ticket_message', 'ticket_message_request_unique')) {
                Schema::table('v2_ticket_message', fn (Blueprint $table) => $table->unique(['ticket_id', 'user_id', 'client_request_id'], 'ticket_message_request_unique'));
            }
            return;
        }
        Schema::table('v2_ticket_message', function (Blueprint $table) {
            $table->string('client_request_id', 64)->nullable();
            $table->string('request_hash', 64)->nullable();
            $table->json('attachments')->nullable();
            $table->text('original_message')->charset('utf8mb4')->nullable();
            $table->unsignedInteger('revision')->default(1);
            $table->unsignedInteger('edited_at')->nullable();
            $table->unsignedInteger('deleted_at')->nullable();
            $table->unique(['ticket_id', 'user_id', 'client_request_id'], 'ticket_message_request_unique');
        });
    }

    public function down(): void
    {
        Schema::table('v2_ticket_message', function (Blueprint $table) {
            $table->dropUnique('ticket_message_request_unique');
            $table->dropColumn(['client_request_id', 'request_hash', 'attachments', 'original_message', 'revision', 'edited_at', 'deleted_at']);
        });
    }
};
