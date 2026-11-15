<?php

/*
 * What a plugin was asked to do when it faulted is kept in a column of its own, `action`, as
 * `<capability>.<call>`, and the summary holds the words alone (docs/design.md INT-11, ADM-4, D204). A
 * summary used to begin with the action and a colon, so a screen showed a name of code in a sentence a
 * person reads. Each stored summary's start, up to its first colon and space, is moved into the new
 * column; a summary with none keeps its words and an empty action. No capability's name is rewritten:
 * faults are purged by age. A working table, so the rows are written here directly.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the column, move each summary's start into it, and make it required.
     */
    public function up(): void
    {
        Schema::table('plugin_faults', function (Blueprint $table): void {
            $table->text('action')->nullable();
        });
        DB::update(
            "UPDATE plugin_faults SET action = CASE WHEN strpos(summary, ': ') > 0 THEN left(summary, strpos(summary, ': ') - 1) ELSE '' END,"
            ." summary = CASE WHEN strpos(summary, ': ') > 0 THEN substr(summary, strpos(summary, ': ') + 2) ELSE summary END",
        );
        DB::statement('ALTER TABLE plugin_faults ALTER COLUMN action SET NOT NULL');
    }
};
