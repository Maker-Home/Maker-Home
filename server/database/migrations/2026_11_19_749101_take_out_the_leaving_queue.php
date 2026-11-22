<?php

/*
 * The Leaving queue is gone. Its key is no longer a queue, so what was stored for it goes: its queue's
 * row with the roles given it and the shared places it posted to, each take and note left on one of its
 * items, and the rows that count its items as posted. A database with none of these changes nothing, and
 * running it again finds nothing to delete.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The removed queue's key. */
    private const string QUEUE = 'leaving';

    /**
     * Delete what was stored for the removed queue.
     */
    public function up(): void
    {
        $queueKeys = DB::table('queues')->where('queue_key', self::QUEUE)->pluck('id')->all();
        if ($queueKeys !== []) {
            DB::table('queue_roles')->whereIn('queue_id', $queueKeys)->delete();
            DB::table('queue_shared_places')->whereIn('queue_id', $queueKeys)->delete();
            DB::table('queues')->whereIn('id', $queueKeys)->delete();
        }
        foreach (['queue_item_takes', 'queue_item_notes', 'queue_items_counted'] as $table) {
            DB::table($table)->where('queue_key', self::QUEUE)->delete();
        }
    }
};
