<?php

/*
 * The day by which everyone who signed an earlier version of an agreement must sign a version, where the
 * admin who published it chose to require everyone to sign again (docs/design.md AGR-3). It is written once,
 * when the version is published, and never changed, as nothing of a version is. It has no default, so every
 * version there already is keeps none and nobody's currency changes. Version 1 never has one, since no
 * earlier version was signed.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Add the column, empty on every version there already is.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE agreement_versions ADD COLUMN sign_again_by date NULL');
        DB::statement('ALTER TABLE agreement_versions ADD CONSTRAINT agreement_versions_sign_again_by_after_first CHECK (sign_again_by IS NULL OR number > 1)');
    }
};
