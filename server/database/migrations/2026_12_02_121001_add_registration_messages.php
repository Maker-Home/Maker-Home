<?php

/*
 * The messages between the people of a registration and the instructors of its class (docs/design.md
 * EVT-46): one row for each message written, by the portal or as a reply through a plugin that receives
 * replies. A row is a record, audited, with a public id, kept as it was written; no column has a default
 * and no foreign key acts by itself (R51). Who wrote it is a person, or an integration key that called
 * alone, never both. What the writer was to the registration when they wrote is kept as a fact, since it
 * cannot be read back once a class or a guardianship changes. Whether a person may write now, and how many
 * messages a registration has, are worked out when asked (P6).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table and its checks.
     */
    public function up(): void
    {
        Schema::create('registration_messages', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('registration_id')->constrained('event_registrations');
            $table->foreignId('written_by_person_id')->nullable()->constrained('people');
            $table->foreignId('written_by_integration_key_id')->nullable()->constrained('integration_keys');
            $table->text('written_as');
            $table->text('arrived_by');
            $table->foreignId('in_reply_to_message_id')->nullable()->constrained('messages');
            $table->text('text');
            $table->integer('attachments_dropped');
            $table->timestampsTz(6);

            $table->index(['registration_id', 'id']);
            $table->index(['written_by_person_id', 'created_at']);
            $table->index(['registration_id', 'created_at']);
        });
        DB::statement("ALTER TABLE registration_messages ADD CONSTRAINT registration_messages_written_as CHECK (written_as IN ('student', 'guardian', 'registrar', 'instructor', 'admin'))");
        DB::statement("ALTER TABLE registration_messages ADD CONSTRAINT registration_messages_arrived_by CHECK (arrived_by IN ('portal', 'reply'))");
        DB::statement('ALTER TABLE registration_messages ADD CONSTRAINT registration_messages_one_writer CHECK ((written_by_person_id IS NULL) <> (written_by_integration_key_id IS NULL))');
        DB::statement('ALTER TABLE registration_messages ADD CONSTRAINT registration_messages_text CHECK (char_length(text) BETWEEN 1 AND 4000 AND attachments_dropped >= 0)');
    }
};
