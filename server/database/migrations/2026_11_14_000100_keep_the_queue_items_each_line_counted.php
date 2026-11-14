<?php

/*
 * What a queue that posts each item knows it has told a place without a post of the item's own
 * (docs/design.md QUE-4, SEC-28, SLK-6, AUD-1, D154).
 *
 * queue_items_counted: a working table, written only by App\Services\Queues\CountedQueueItems. One row
 * says one item, by the origin its own post would have, needs no post of its own at one place: either a
 * line that said how many more new items came counted it, named by that line's origin, or it was already
 * waiting when the place began to be posted each item, and the line is null. So a later run knows a
 * counted item by its own row, never by its time or by another item, and hands a line again while the
 * line's message is missing or waiting. A row whose item has left the queue is removed by the next run
 * that posts to its place, since an item that comes back is a new item with an origin of its own.
 *
 * queues.posting_mode gains alertPlace: each item is posted to the alert place the system settings
 * name, the security events queue's starting mode, so that a queue set to post nothing posts nothing.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table and its index, and let a queue's posting mode be the alert place.
     */
    public function up(): void
    {
        Schema::create('queue_items_counted', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->text('queue_key');
            $table->text('transport_id');
            $table->text('place');
            $table->text('item_origin');
            $table->text('line_origin')->nullable();
            $table->timestampTz('created_at', 6);

            $table->unique(['transport_id', 'place', 'item_origin']);
            $table->index(['queue_key', 'transport_id', 'place']);
        });

        DB::statement('ALTER TABLE queues DROP CONSTRAINT queues_posting_mode_known');
        DB::statement("ALTER TABLE queues ADD CONSTRAINT queues_posting_mode_known CHECK (posting_mode IN ('none', 'dailySummary', 'eachItem', 'alertPlace'))");
    }
};
