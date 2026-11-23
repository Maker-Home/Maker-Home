<?php

/*
 * The on/off for whether an event asks the agreements its place requires is named for what it turns on, not
 * for one agreement (docs/design.md EVT-1, AGR-5): the column `waiver_asked` of `courses` and of `events`
 * becomes `agreements_asked`. A constraint that names the column follows it. No value changes.
 *
 * An event answers `agreementsAsked` and the agreements it asks, a course `agreementsAsked`, and a registrant
 * and a check-in `emailHint` and `guardianOnRecord`, so the answers kept for a repeat of every operation that
 * answers one of them, which hold the shape of before, are forgotten.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The operations whose kept answers hold the shape of before. */
    private const array KEPT_ANSWERS = ['createCourse', 'createEvent', 'scheduleClass', 'cancelEvent', 'publishEvent', 'repeatEvent', 'submitEventAttendance', 'checkInRegistration', 'createEventWalkInCode'];

    /**
     * Rename the two columns and forget the kept answers of the shape of before.
     */
    public function up(): void
    {
        Schema::table('courses', static function (Blueprint $table): void {
            $table->renameColumn('waiver_asked', 'agreements_asked');
        });
        Schema::table('events', static function (Blueprint $table): void {
            $table->renameColumn('waiver_asked', 'agreements_asked');
        });
        DB::table('idempotency_keys')->whereIn('operation_id', self::KEPT_ANSWERS)->delete();
    }
};
