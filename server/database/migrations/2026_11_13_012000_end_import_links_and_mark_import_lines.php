<?php

/*
 * A link from a source's record can end without being removed, and each line of what a run could not
 * place says what an admin can do with it (docs/design.md MIG-3, R90, R117, R251, R253).
 *
 * A link ends three ways, each audited, and an ended link leads nowhere: the record matches nobody and
 * places nothing through it, and the source is no longer in charge of what it led to. A link made by
 * mistake is undone by hand, and its record then waits to be linked again by hand; a member's link to a
 * household's membership ends when they leave the household; and a record the source no longer gives is
 * settled by an admin. A record given again after it was settled is placed as a new record would be,
 * and its row is used again, since a source's record is linked once per source and kind.
 *
 * A line says whether its record could be read, so a link by hand is offered only for a person's record
 * that was read and matched nobody, and whether it is a record the source no longer gives, so an admin
 * can settle it. Lines written before this say neither: a record not placed of a person reads as one
 * that can be linked, as it was offered before.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the end of a link, and the two marks of a line.
     */
    public function up(): void
    {
        Schema::table('import_links', function (Blueprint $table): void {
            $table->timestampTz('ended_at', 6)->nullable();
            $table->text('end_kind')->nullable();
        });
        DB::statement("ALTER TABLE import_links ADD CONSTRAINT import_links_end_known CHECK ((ended_at IS NULL) = (end_kind IS NULL) AND (end_kind IS NULL OR end_kind IN ('undone', 'leftHousehold', 'settled')))");
        Schema::table('import_unplaced_records', function (Blueprint $table): void {
            $table->boolean('linkable')->nullable();
            $table->boolean('gone')->nullable();
        });
    }
};
