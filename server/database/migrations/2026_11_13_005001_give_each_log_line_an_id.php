<?php

/*
 * An id of its own for each line of the stored log (docs/design.md LOG-4, LOG-5, QUE-3, R107): the id
 * listLogEntries gives a line and takes as a filter, and the id of the line's item in the system faults
 * queue, so that the item leads to the line. log_entries.public_id is a random id, as every id that
 * leaves the server is, written when the line is stored; the lines on file are given theirs here. An
 * index on the level and the moment serves the queue, which reads the errors of the last hours.
 */

declare(strict_types=1);

use App\Support\PublicIdGenerator;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** How many lines are given their ids at a time. */
    private const int CHUNK = 1000;

    /**
     * Add the column, fill it for the lines on file, then hold it to one id a line.
     */
    public function up(): void
    {
        Schema::table('log_entries', function (Blueprint $table): void {
            $table->text('public_id')->nullable();
            $table->index(['level', 'at']);
        });
        $ids = app(PublicIdGenerator::class);
        do {
            $rows = DB::table('log_entries')->whereNull('public_id')->orderBy('id')->limit(self::CHUNK)->pluck('id')->all();
            foreach ($rows as $row) {
                DB::table('log_entries')->where('id', $row)->update(['public_id' => $ids->next()->value]);
            }
        } while (count($rows) === self::CHUNK);
        DB::statement('ALTER TABLE log_entries ALTER COLUMN public_id SET NOT NULL');
        DB::statement('CREATE UNIQUE INDEX log_entries_public_id_unique ON log_entries (public_id)');
    }
};
