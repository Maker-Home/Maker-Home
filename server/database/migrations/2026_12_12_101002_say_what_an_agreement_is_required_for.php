<?php

/*
 * An agreement says what it is required for (docs/design.md AGR-4, CNT-7): membership, classes and events, and
 * entering the building and using tools. Membership is the day it holds memberships from,
 * `documents.signing_holds_memberships_from`; the other two are the switches `documents.signing_required_for_events`
 * and `documents.signing_required_for_access`, false on every row, with no default. A course says nothing of the
 * agreements of its place (EVT-1): `courses.agreements_asked` is dropped, and every class asks them.
 *
 * A document and a course answer the shape after it, so the answers kept for a repeat of making either are forgotten.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The operations whose kept answers hold the shape of before. */
    private const array KEPT_ANSWERS = ['createDocument', 'createCourse'];

    /**
     * Add the two switches, drop the course's on/off and forget the kept answers of the shape of before.
     */
    public function up(): void
    {
        foreach (['signing_required_for_events', 'signing_required_for_access'] as $column) {
            DB::statement("ALTER TABLE documents ADD COLUMN {$column} boolean NOT NULL DEFAULT false");
            DB::statement("ALTER TABLE documents ALTER COLUMN {$column} DROP DEFAULT");
        }
        Schema::table('courses', static function (Blueprint $table): void {
            $table->dropColumn('agreements_asked');
        });
        DB::table('idempotency_keys')->whereIn('operation_id', self::KEPT_ANSWERS)->delete();
    }
};
