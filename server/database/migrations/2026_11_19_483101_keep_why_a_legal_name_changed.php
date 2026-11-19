<?php

/*
 * Why a person's legal name last changed (docs/design.md MEM-13, AUD-1): `people` gains
 * `legal_name_change_reason`, the reason an admin gave with the legal name, written with every change of
 * the legal name so that each change's audit entry holds its own reason, null where none was given. It
 * starts null for every person. It renames nothing and refuses nothing. A check holds it to 500 characters.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the column and its check.
     */
    public function up(): void
    {
        Schema::table('people', function (Blueprint $table): void {
            $table->text('legal_name_change_reason')->nullable();
        });
        DB::statement('ALTER TABLE people ADD CONSTRAINT people_legal_name_change_reason_length CHECK (char_length(legal_name_change_reason) BETWEEN 1 AND 500)');
    }
};
