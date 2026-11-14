<?php

/*
 * What a person chooses about their notifications, their consent to texts, and the claims of a sequence's
 * steps (docs/design.md NTF-3, NTF-4, MSG-9, D94).
 *
 * A preference (`notification_preferences`) is one person's choice for one notification of the catalogue,
 * by its key: whether they want it, and the channels they want it on in their order, written as the
 * channels' values with a space between. A person with no row for a notification has its own defaults.
 *
 * A consent to texts (`text_consents`) names the person, the number consented at as its digits, the
 * wording shown with its version, where and when it was given, and when and how it was withdrawn. A
 * consent is evidence: a new one is a new row, a withdrawal sets its end and nothing else changes it.
 * Whether a person may be texted now is derived when asked: a consent not withdrawn, at the number that
 * is their own number for messages, confirmed.
 *
 * A step of a sequence (`notification_step_sends`, a working table) is one row for each step of one
 * sequence about one record, made when the step before it was sent, or when the sequence started: the
 * moment it started, the step's number, when a run claimed it, when it was sent, and when the sequence
 * stopped at it because its reason no longer held. The unique key on the sequence, the record and the
 * step makes each step sent once.
 *
 * And the record of messages takes the channel `text`.
 *
 * Like every record table, the two records have no default but their key and public id, and their
 * references act on nothing (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the three tables, and let a message go by text.
     */
    public function up(): void
    {
        Schema::create('notification_preferences', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('person_id')->constrained('people');
            $table->text('notification_key');
            $table->boolean('wanted');
            $table->text('channels');
            $table->timestampsTz(6);

            $table->unique(['person_id', 'notification_key']);
        });
        DB::statement("ALTER TABLE notification_preferences ADD CONSTRAINT notification_preferences_off_has_no_channels CHECK (wanted OR channels = '')");

        Schema::create('text_consents', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('person_id')->constrained('people');
            $table->text('phone');
            $table->text('wording');
            $table->text('wording_version');
            $table->text('place');
            $table->timestampTz('given_at', 6);
            $table->timestampTz('withdrawn_at', 6)->nullable();
            $table->text('ending')->nullable();
            $table->timestampsTz(6);

            $table->index(['person_id', 'given_at']);
            $table->index('phone');
        });
        DB::statement("ALTER TABLE text_consents ADD CONSTRAINT text_consents_place_known CHECK (place IN ('portal', 'handOver'))");
        DB::statement("ALTER TABLE text_consents ADD CONSTRAINT text_consents_ending_known CHECK (ending IS NULL OR ending IN ('withdrawn', 'stopReply'))");
        DB::statement('ALTER TABLE text_consents ADD CONSTRAINT text_consents_ended_whole CHECK ((withdrawn_at IS NULL) = (ending IS NULL))');
        DB::statement('CREATE UNIQUE INDEX text_consents_one_standing ON text_consents (person_id) WHERE withdrawn_at IS NULL');

        Schema::create('notification_step_sends', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->text('sequence_key');
            $table->text('subject_id');
            $table->integer('step');
            $table->timestampTz('started_at', 6);
            $table->timestampTz('claimed_at', 6)->nullable();
            $table->timestampTz('sent_at', 6)->nullable();
            $table->timestampTz('stopped_at', 6)->nullable();

            $table->unique(['sequence_key', 'subject_id', 'step']);
        });
        DB::statement('CREATE INDEX notification_step_sends_waiting ON notification_step_sends (id) WHERE sent_at IS NULL AND stopped_at IS NULL');

        DB::statement('ALTER TABLE messages DROP CONSTRAINT messages_channel_known');
        DB::statement("ALTER TABLE messages ADD CONSTRAINT messages_channel_known CHECK (channel IN ('email', 'chatDirectMessage', 'chatChannel', 'text'))");
    }
};
