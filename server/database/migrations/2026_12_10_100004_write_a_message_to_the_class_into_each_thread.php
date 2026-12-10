<?php

/*
 * Message the class is written into each registration's thread (docs/design.md EVT-11, EVT-46): a message of a
 * thread may have arrived as the instructor's message to everyone registered, `classMessage`, beside `portal`
 * and `reply`. No row changes.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Make the check of how a message arrived again, with the message to the class.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE registration_messages DROP CONSTRAINT registration_messages_arrived_by');
        DB::statement("ALTER TABLE registration_messages ADD CONSTRAINT registration_messages_arrived_by CHECK (arrived_by IN ('portal', 'reply', 'classMessage'))");
    }
};
