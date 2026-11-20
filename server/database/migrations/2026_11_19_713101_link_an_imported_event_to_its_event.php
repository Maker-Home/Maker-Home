<?php

/*
 * An import brings a source's events (docs/design.md MIG-3, MIG-6): a link from a source's record can name
 * an event, in `import_links.event_id`, a reference that acts on nothing by itself (R51), indexed, and the
 * checks of a link's type and of its one local record take `event`. What an import keeps of each document
 * it read in full takes events too, so `imported_documents`' check of its types takes `events`. Until this
 * is applied, a run reads no event. Safe to run again.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the column, and let the checks of a link and of a document read take events.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('import_links', 'event_id')) {
            Schema::table('import_links', static function (Blueprint $table): void {
                $table->foreignId('event_id')->nullable()->constrained('events');
                $table->index('event_id');
            });
        }
        DB::statement('ALTER TABLE import_links DROP CONSTRAINT IF EXISTS import_links_type_known');
        DB::statement("ALTER TABLE import_links ADD CONSTRAINT import_links_type_known CHECK (type IN ('person', 'household', 'membership', 'event'))");
        DB::statement('ALTER TABLE import_links DROP CONSTRAINT IF EXISTS import_links_one_local_record');
        DB::statement("ALTER TABLE import_links ADD CONSTRAINT import_links_one_local_record CHECK ((type = 'person') = (person_id IS NOT NULL) AND (type = 'household') = (household_id IS NOT NULL) AND (type = 'membership') = (membership_id IS NOT NULL) AND (type = 'event') = (event_id IS NOT NULL))");
        DB::statement('ALTER TABLE imported_documents DROP CONSTRAINT IF EXISTS imported_documents_type_known');
        DB::statement("ALTER TABLE imported_documents ADD CONSTRAINT imported_documents_type_known CHECK (type IN ('invoices', 'payments', 'events'))");
    }
};
