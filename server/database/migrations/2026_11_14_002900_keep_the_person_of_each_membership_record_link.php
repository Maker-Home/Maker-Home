<?php

/*
 * The link of a source's membership record keeps the source's id for the person whose record it is
 * (docs/design.md MIG-3, R251, R253), so what a membership record placed follows its person: an undone
 * link of a person ends the links of that person's membership records with it, a person who leaves a
 * household ends their own records' links to its membership whether or not those records come in the
 * same run, and a membership is ended for a move to another plan only by a record of the same person.
 * Null on a link of another kind, and on a membership's link no run has placed since this change.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the column.
     */
    public function up(): void
    {
        Schema::table('import_links', function (Blueprint $table): void {
            $table->text('person_reference')->nullable();
        });
    }
};
