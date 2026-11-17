<?php

/*
 * The identity checks made at orientation (docs/design.md MEM-18): `identity_checks`, a record, one row
 * for each time a person's identity document was looked at in person.
 *
 * A check is the person whose document it was, the type of document, who checked it and when. Nothing
 * the document says of the person is kept. A check is kept as it was written: never changed and never
 * removed, but for a merge moving the people it names. Whether an image is kept beside it is a setting,
 * and an image is a file of the file store that names the check, so the table holds no column for one.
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
     * Make the table of identity checks.
     */
    public function up(): void
    {
        Schema::create('identity_checks', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('person_id')->constrained('people');
            $table->text('document_type');
            $table->foreignId('checked_by_person_id')->constrained('people');
            $table->timestampTz('checked_at', 6);
            $table->timestampsTz(6);

            $table->index(['person_id', 'id']);
            $table->index('checked_by_person_id');
        });
        DB::statement("ALTER TABLE identity_checks ADD CONSTRAINT identity_checks_document_type CHECK (document_type IN ('drivingLicense', 'idCard', 'passport', 'proofOfAddress'))");
    }
};
