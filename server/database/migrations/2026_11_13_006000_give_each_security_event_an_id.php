<?php

/*
 * An id of its own for each count of security events (docs/design.md SEC-28, SEC-64, QUE-2): the id the
 * security events queue names the count's item by, which a take or a note of the item holds. It was made
 * from the row key under a key derived from the master key, so replacing the master key gave every item a
 * new id and left its takes and notes behind. security_events.public_id is a random id, as every id that
 * leaves the server is, written when the count's row is first made; the rows on file are given theirs here.
 */

declare(strict_types=1);

use App\Support\PublicIdGenerator;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** How many rows are given their ids at a time. */
    private const int CHUNK = 1000;

    /**
     * Add the column, fill it for the rows on file, then hold it to one id a row.
     */
    public function up(): void
    {
        Schema::table('security_events', function (Blueprint $table): void {
            $table->text('public_id')->nullable();
        });
        $ids = app(PublicIdGenerator::class);
        do {
            $rows = DB::table('security_events')->whereNull('public_id')->orderBy('id')->limit(self::CHUNK)->pluck('id')->all();
            foreach ($rows as $row) {
                DB::table('security_events')->where('id', $row)->update(['public_id' => $ids->next()->value]);
            }
        } while (count($rows) === self::CHUNK);
        DB::statement('ALTER TABLE security_events ALTER COLUMN public_id SET NOT NULL');
        DB::statement('CREATE UNIQUE INDEX security_events_public_id_unique ON security_events (public_id)');
    }
};
