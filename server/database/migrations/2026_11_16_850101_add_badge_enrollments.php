<?php

/*
 * The phones enrolled for the member's badge (docs/design.md ACC-5, ACC-26, ACC-28, POR-5): each
 * enrollment, `badge_enrollments`, a record, and when each was last used, `badge_enrollment_uses`, working
 * state.
 *
 * An enrollment is one phone's key for one person: the person, the name it is listed by, the public key
 * the phone made, as 32 raw bytes in base64url, and, once it is revoked, the moment it was. The key is
 * unique among every enrollment ever made, revoked ones included, so a key once enrolled never names
 * another. A revoked enrollment is never brought back. Who made and revoked each is the audit trail's.
 * Like every record table, it has no default but its key and public id, and its reference acts on
 * nothing (R51).
 *
 * The use of an enrollment is stamped at every accepted scan, so it is kept apart, written without audit
 * entries: the moment the last accepted code says it was made, which a later code must pass, and when it
 * was accepted. One row for each enrollment that has been used, made at its first accepted scan.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table of enrollments and the table of their uses.
     */
    public function up(): void
    {
        Schema::create('badge_enrollments', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('person_id')->constrained('people');
            $table->text('name');
            $table->text('public_key')->unique();
            $table->timestampTz('revoked_at', 6)->nullable();
            $table->timestampsTz(6);

            $table->index(['person_id', 'id']);
        });
        DB::statement("ALTER TABLE badge_enrollments ADD CONSTRAINT badge_enrollments_public_key_shape CHECK (public_key ~ '^[A-Za-z0-9_-]{43}$')");
        DB::statement('ALTER TABLE badge_enrollments ADD CONSTRAINT badge_enrollments_name_length CHECK (char_length(name) BETWEEN 1 AND 100)');
        DB::statement('ALTER TABLE badge_enrollments ADD CONSTRAINT badge_enrollments_revoked_after_made CHECK (revoked_at IS NULL OR revoked_at >= created_at)');

        Schema::create('badge_enrollment_uses', function (Blueprint $table): void {
            $table->foreignId('badge_enrollment_id')->primary()->constrained('badge_enrollments');
            $table->timestampTz('last_issued_at', 0);
            $table->timestampTz('last_used_at', 6);
        });
    }
};
