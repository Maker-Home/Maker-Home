<?php

/*
 * Each line of what an import run could not place now says whether it is a record not placed or a
 * difference beside one placed, and names the person here it is about where there is one, by row key,
 * so the list can say who a line is about while their name stays where its visibility class keeps it
 * (docs/design.md MIG-3, MEM-14, SEC-10). It is working state, as the run's person is, so it is a plain
 * key with no foreign key, and a merge moves it to the person kept. Lines written
 * before this were each a record not placed unless their reason says otherwise: the earlier runs wrote
 * a difference only for a household whose payer stays and for a chat account, and those are marked so.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the two columns and mark the lines already written.
     */
    public function up(): void
    {
        Schema::table('import_unplaced_records', function (Blueprint $table): void {
            $table->boolean('not_placed')->nullable();
            $table->bigInteger('person_id')->nullable();
            $table->index('person_id');
        });
        DB::statement("UPDATE import_unplaced_records SET not_placed = NOT ((kind = 'households' AND reason LIKE 'The source names nobody in it any more%') OR (kind = 'people' AND reason LIKE 'Its chat account%'))");
        DB::statement('ALTER TABLE import_unplaced_records ALTER COLUMN not_placed SET NOT NULL');
    }
};
