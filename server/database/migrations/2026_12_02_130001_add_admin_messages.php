<?php

/*
 * The messages an admin writes to one person from the person's page (docs/design.md ADM-2, MSG-8): one row
 * for each message written. A row is a record, audited, with a public id, kept as it was written; no column
 * has a default and no foreign key acts by itself (R51). Who wrote it is a person or an integration key,
 * always exactly one. Whether the person was reached, and how each channel stands, are the messages of the row's
 * origin (P6), and nothing here keeps them.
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
        Schema::create('admin_messages', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('person_id')->constrained('people')->restrictOnDelete();
            $table->foreignId('written_by_person_id')->nullable()->constrained('people');
            $table->foreignId('written_by_integration_key_id')->nullable()->index()->constrained('integration_keys');
            $table->text('text');
            $table->timestampsTz(6);

            $table->index(['person_id', 'id']);
            $table->index('written_by_person_id');
        });
        DB::statement('ALTER TABLE admin_messages ADD CONSTRAINT admin_messages_one_writer CHECK ((written_by_person_id IS NULL) <> (written_by_integration_key_id IS NULL))');
        DB::statement('ALTER TABLE admin_messages ADD CONSTRAINT admin_messages_text CHECK (char_length(text) BETWEEN 1 AND 4000)');
    }
};
