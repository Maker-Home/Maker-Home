<?php

/*
 * A role held names who gave it and which certifications its stop day is for, an unmet need says why, a
 * holding gives the words of the permissions it carries, and a certification answers the courses whose
 * instructors hold it (docs/design.md PRM-7, PRM-8, CERT-5, CERT-8, CERT-11), so the answers kept for a
 * repeat of each operation that keeps one of those, which hold the shape of before, are forgotten, and
 * Laravel's cache, which may hold an answer of before, is emptied.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The operations whose kept answers hold the shape of before. */
    private const array KEPT_ANSWERS = [
        'createCertification', 'createPerson', 'grantCertification', 'setCertificationPermissions',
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
