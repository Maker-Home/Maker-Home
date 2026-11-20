<?php

/*
 * A course and a certification answer the documents they carry, a class its course's, a holding its
 * certification's, and a document the courses and certifications it goes with (docs/design.md CNT-7), so the
 * answers kept for a repeat of each operation that keeps one of those, which hold the shape of before, are
 * forgotten, and Laravel's cache, which may hold an answer of before, is emptied.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The operations whose kept answers hold the shape of before. */
    private const array KEPT_ANSWERS = [
        'cancelEvent', 'cancelEventRegistration', 'createCertification', 'createCourse', 'createDocument', 'createEvent',
        'createEventWalkInCode', 'createPerson', 'grantCertification', 'publishDocumentVersion', 'publishEvent',
        'registerForEvent', 'registerPersonForEvent', 'reissueRegistrationPass', 'repeatEvent', 'scheduleClass',
        'setCertificationPermissions', 'submitEventAttendance',
    ];

    /**
     * Forget the kept answers of the shape of before, and empty the cache.
     */
    public function up(): void
    {
        DB::table('idempotency_keys')->whereIn('operation_id', self::KEPT_ANSWERS)->delete();
        DB::statement('DELETE FROM cache');
    }
};
