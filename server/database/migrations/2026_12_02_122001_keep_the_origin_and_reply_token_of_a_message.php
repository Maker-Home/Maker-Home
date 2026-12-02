<?php

/*
 * What caused a message, and the reply token it carried (docs/design.md MSG-8, EVT-46): `origin` is the
 * origin of the notification it was a message of, as the dedupe key takes it, kept for every notice from
 * now on, so the messages a cause sent are read by it; and `reply_token_fingerprint`, the fingerprint of the
 * token a reply to the message carries back, for a message sent through a transport that receives replies.
 * The token itself is kept nowhere (SEC-32).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the two columns.
     */
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table): void {
            $table->text('origin')->nullable()->index();
            $table->text('reply_token_fingerprint')->nullable()->unique();
        });
    }
};
