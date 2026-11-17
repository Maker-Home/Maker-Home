<?php

/*
 * Automatic channels (docs/design.md SLK-4, D96, D288): a chat channel that follows a set of people.
 *
 * automatic_channels: a record. One channel at one chat transport, by the transport's own id for it, with
 * its name and whether it is private as the transport last gave them, and the set of people it follows
 * with the plan or role the set names. A channel is automatic once at a transport. Who is in the channel
 * and who qualifies are never kept here: each run asks the transport and the set.
 *
 * automatic_channel_additions: a working table, written only by App\Services\Channels\ChannelMemberMarks.
 * One row says the run found a qualifying person in the channel, or added them, by their account there,
 * so that a person who then leaves by choice is not put back. It is deleted when they stop qualifying.
 *
 * automatic_channel_refusals: a working table, written by the same store. One row says the chat service
 * did not allow a person to be added to the channel or removed from it, so the role is told once, and a
 * removal it refused waits behind the others. It is deleted once that change is no longer wanted or has
 * been made by hand.
 *
 * channel_sync_marks: a working table, written only by App\Services\Channels\ChannelSyncMarks. When each
 * automatic channel's last run finished, and what stopped it, if anything.
 *
 * The working tables refer to an automatic channel and to a person and act on nothing: deleting a channel
 * deletes its rows first, and a merge moves a person's rows. A row that names a person has a random id of
 * its own, as every row that refers to a person has, so a check of a merge names the row it finds.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the record table and the three working tables.
     */
    public function up(): void
    {
        Schema::create('automatic_channels', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('plugin_id')->constrained('plugins');
            $table->text('place');
            $table->text('name');
            $table->boolean('private');
            $table->text('people_set');
            $table->text('people_set_record')->nullable();
            $table->timestampsTz(6);

            $table->unique(['plugin_id', 'place']);
        });

        Schema::create('automatic_channel_additions', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->text('public_id')->unique();
            $table->foreignId('automatic_channel_id')->constrained('automatic_channels');
            $table->foreignId('person_id')->constrained('people');
            $table->text('account');
            $table->timestampTz('added_at', 6);

            $table->unique(['automatic_channel_id', 'person_id']);
            $table->index('person_id');
        });

        Schema::create('automatic_channel_refusals', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->text('public_id')->unique();
            $table->foreignId('automatic_channel_id')->constrained('automatic_channels');
            $table->foreignId('person_id')->constrained('people');
            $table->text('change');
            $table->timestampTz('created_at', 6);

            $table->unique(['automatic_channel_id', 'person_id', 'change']);
            $table->index('person_id');
        });
        DB::statement("ALTER TABLE automatic_channel_refusals ADD CONSTRAINT automatic_channel_refusals_change_known CHECK (change IN ('add', 'remove'))");

        Schema::create('channel_sync_marks', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('automatic_channel_id')->unique()->constrained('automatic_channels');
            $table->timestampTz('synced_at', 6);
            $table->text('problem')->nullable();
        });
    }
};
