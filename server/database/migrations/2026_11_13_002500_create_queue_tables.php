<?php

/*
 * The queues' own records (docs/design.md QUE-1 to QUE-4, D155): what a person sets on a queue and what
 * people leave on its items. No item is stored: an item is in a queue because of a fact its part
 * records, worked out when asked (QUE-2, P6).
 *
 * queues: one row per declared queue, with whether it posts to an admin channel and what. queue_roles:
 * the roles a queue is given to, which is data on the queue and nothing on the role (D155).
 * queue_shared_places: the admin channels a queue posts to, each at a message transport.
 * queue_item_takes: who took an item so that two people do not work the same one, one row an item at
 * most, held by an index; a take counts only while its item is in the queue and was taken since the
 * item's fact began. queue_item_notes: what people wrote on an item. Takes and notes are kept by the
 * queue, the kind of record the fact is about and that record's public id, since the record lives in
 * whichever part owns it.
 *
 * Every table is a record, audited, with a public id; no column has a default and no foreign key acts
 * by itself (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the tables and the indexes and checks that hold their rules.
     */
    public function up(): void
    {
        Schema::create('queues', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->text('queue_key')->unique();
            $table->text('posting_mode');
            $table->timestampsTz(6);
        });
        DB::statement("ALTER TABLE queues ADD CONSTRAINT queues_posting_mode_known CHECK (posting_mode IN ('none', 'dailySummary', 'eachItem'))");

        Schema::create('queue_roles', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('queue_id')->constrained('queues');
            $table->foreignId('role_id')->constrained('roles');
            $table->timestampsTz(6);

            $table->unique(['queue_id', 'role_id']);
            $table->index('role_id');
        });

        Schema::create('queue_shared_places', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('queue_id')->constrained('queues');
            $table->foreignId('provider_id')->constrained('providers');
            $table->text('place');
            $table->timestampsTz(6);

            $table->index('queue_id');
            $table->index('provider_id');
        });

        Schema::create('queue_item_takes', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->text('queue_key');
            $table->text('record_kind');
            $table->text('record_reference');
            $table->foreignId('person_id')->constrained('people');
            $table->timestampTz('taken_at', 6);
            $table->timestampsTz(6);

            $table->unique(['queue_key', 'record_kind', 'record_reference']);
            $table->index('person_id');
        });

        Schema::create('queue_item_notes', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->text('queue_key');
            $table->text('record_kind');
            $table->text('record_reference');
            $table->foreignId('person_id')->constrained('people');
            $table->text('text');
            $table->timestampsTz(6);

            $table->index(['queue_key', 'record_kind', 'record_reference']);
            $table->index('person_id');
        });
    }
};
