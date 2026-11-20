<?php

/*
 * What a certification carries as a role does (docs/design.md PRM-3, PRM-5, CERT-2): a level in each of
 * the eight areas, held to the four levels by a check as a role's are, and where its permissions reach,
 * `permissions_within`: null for everywhere, `area` for the area it is managed from, `course` for each
 * course whose instructor certification it is. Every certification made before carries nothing, at no
 * level and everywhere; the level columns then keep no default, since a certification's are set where it
 * is made. The limit is worked out from the area and the courses when asked, and never stored apart (P6).
 *
 * `permissions_within` is added last, which is what the code asks to know whether the migration has run.
 * Safe to run again.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The areas, each a column of its level. */
    private const array AREAS = ['members', 'money', 'events', 'certifications', 'access', 'messages', 'reports', 'system'];

    /**
     * Add the levels and the limit, with the checks that hold their rules.
     */
    public function up(): void
    {
        foreach (self::AREAS as $area) {
            if (! Schema::hasColumn('certifications', "{$area}_level")) {
                Schema::table('certifications', static function (Blueprint $table) use ($area): void {
                    $table->text("{$area}_level")->default('none');
                });
                DB::statement("ALTER TABLE certifications ALTER COLUMN {$area}_level DROP DEFAULT");
                DB::statement("ALTER TABLE certifications ADD CONSTRAINT certifications_{$area}_level_known CHECK ({$area}_level IN ('none', 'view', 'edit', 'manage'))");
            }
        }
        if (! Schema::hasColumn('certifications', 'permissions_within')) {
            Schema::table('certifications', static function (Blueprint $table): void {
                $table->text('permissions_within')->nullable();
            });
            DB::statement("ALTER TABLE certifications ADD CONSTRAINT certifications_permissions_within_known CHECK (permissions_within IS NULL OR permissions_within IN ('area', 'course'))");
        }
    }
};
