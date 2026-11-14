<?php

/*
 * The access part's record (docs/design.md ACC-13, SEC-8, LOG-3): one row for each access check made
 * with start, only ever added. It holds the key that asked, null where a signed-in admin asked; the
 * person the credential belongs to and its kind, each null where it belongs to nobody on record; whether
 * it was allowed; the reason a reader showed, null when it allowed; and the moment. It never holds what
 * was scanned, nor anything worked out from it.
 *
 * Like every record table, it has no default but its key and public id, and its references act on
 * nothing (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table.
     */
    public function up(): void
    {
        Schema::create('access_records', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('integration_key_id')->nullable()->constrained('integration_keys');
            $table->foreignId('person_id')->nullable()->constrained('people');
            $table->text('credential_kind')->nullable();
            $table->boolean('allowed');
            $table->text('reason')->nullable();
            $table->timestampTz('checked_at', 6);
            $table->timestampsTz(6);

            $table->index('integration_key_id');
            $table->index('person_id');
        });
        DB::statement('ALTER TABLE access_records ADD CONSTRAINT access_records_reason_when_refused CHECK (allowed = (reason IS NULL))');
        DB::statement('ALTER TABLE access_records ADD CONSTRAINT access_records_allowed_names_a_person CHECK (NOT allowed OR (person_id IS NOT NULL AND credential_kind IS NOT NULL))');
        DB::statement('ALTER TABLE access_records ADD CONSTRAINT access_records_kind_with_its_person CHECK ((person_id IS NULL) = (credential_kind IS NULL))');
    }
};
