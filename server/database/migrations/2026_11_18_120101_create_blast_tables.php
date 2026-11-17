<?php

/*
 * The blasts part's records and its one working table (docs/design.md MSG-4, MSG-5, MSG-7, MSG-8, D206).
 *
 * A blast (`blasts`) is an admin's message to mailing lists: its name, the long version an email carries
 * (a subject and a body), the short version a text and a post to a shared place carry (a body), which of
 * the three channels it goes by, who made it, and its one send: when it is to start, who ordered it, and
 * when it started, finished or was canceled. Each version may be empty while it is a draft. Its status is
 * worked out from those moments and never kept. The lists it goes to (`blast_lists`) and the shared places
 * a post goes to (`blast_shared_places`, a message transport and its own name for the place) are records
 * of their own.
 *
 * Each message of a blast, a test included, is a row of the record of messages, which names its blast
 * (`messages.blast_id`). An unsubscribe made from a link that a blast's email carried names that blast
 * (`list_unsubscribes.blast_id`).
 *
 * A send's recipients (`blast_recipients`, a working table) are worked out once, when it starts: one row
 * for each channel and each address, number or place, so a person on several lists is one row. A row
 * names the message recorded for it once the run that paces the send reaches it, and the link to manage
 * subscriptions its email carried, so an unsubscribe from that link is told to the blast.
 *
 * Like every record table, the three records have no default but their key and public id, and their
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
     * Make the four tables and name a blast on the two records that point to one.
     */
    public function up(): void
    {
        Schema::create('blasts', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->text('name');
            $table->text('subject')->nullable();
            $table->text('body')->nullable();
            $table->text('short_body')->nullable();
            $table->boolean('by_email');
            $table->boolean('by_text');
            $table->boolean('by_chat_channel');
            $table->foreignId('made_by_person_id')->nullable()->constrained('people');
            $table->timestampTz('send_at', 6)->nullable();
            $table->foreignId('ordered_by_person_id')->nullable()->constrained('people');
            $table->timestampTz('started_at', 6)->nullable();
            $table->timestampTz('finished_at', 6)->nullable();
            $table->timestampTz('canceled_at', 6)->nullable();
            $table->timestampsTz(6);

            $table->index('made_by_person_id');
            $table->index('ordered_by_person_id');
        });
        DB::statement('ALTER TABLE blasts ADD CONSTRAINT blasts_started_when_ordered CHECK (started_at IS NULL OR send_at IS NOT NULL)');
        DB::statement('ALTER TABLE blasts ADD CONSTRAINT blasts_finished_when_started CHECK (finished_at IS NULL OR started_at IS NOT NULL)');
        DB::statement('ALTER TABLE blasts ADD CONSTRAINT blasts_canceled_when_started CHECK (canceled_at IS NULL OR started_at IS NOT NULL)');
        DB::statement('ALTER TABLE blasts ADD CONSTRAINT blasts_ends_once CHECK (finished_at IS NULL OR canceled_at IS NULL)');
        DB::statement('CREATE INDEX blasts_due ON blasts (send_at) WHERE finished_at IS NULL AND canceled_at IS NULL');

        Schema::create('blast_lists', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('blast_id')->constrained('blasts');
            $table->foreignId('mailing_list_id')->constrained('mailing_lists');
            $table->timestampsTz(6);

            $table->unique(['blast_id', 'mailing_list_id']);
            $table->index('mailing_list_id');
        });

        Schema::create('blast_shared_places', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('blast_id')->constrained('blasts');
            $table->foreignId('plugin_id')->constrained('plugins');
            $table->text('place');
            $table->timestampsTz(6);

            $table->unique(['blast_id', 'plugin_id', 'place']);
            $table->index('plugin_id');
        });

        Schema::table('messages', function (Blueprint $table): void {
            $table->foreignId('blast_id')->nullable()->constrained('blasts');
            $table->index(['blast_id', 'channel', 'state']);
        });

        Schema::table('list_unsubscribes', function (Blueprint $table): void {
            $table->foreignId('blast_id')->nullable()->constrained('blasts');
            $table->index('blast_id');
        });

        Schema::create('blast_recipients', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('blast_id')->constrained('blasts');
            $table->text('channel');
            $table->text('destination');
            $table->foreignId('person_id')->nullable()->constrained('people');
            $table->foreignId('plugin_id')->nullable()->constrained('plugins');
            $table->foreignId('message_id')->nullable()->constrained('messages');
            $table->text('link_id')->nullable();
            $table->timestampTz('created_at', 6);

            $table->unique(['blast_id', 'channel', 'destination']);
            $table->index('person_id');
            $table->index('link_id');
        });
        DB::statement("ALTER TABLE blast_recipients ADD CONSTRAINT blast_recipients_channel_known CHECK (channel IN ('email', 'text', 'chatChannel'))");
        DB::statement('CREATE INDEX blast_recipients_waiting ON blast_recipients (blast_id, channel, id) WHERE message_id IS NULL');
    }
};
