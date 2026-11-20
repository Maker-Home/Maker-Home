<?php

/*
 * An import brings a source's registrations of its events (docs/design.md MIG-2, MIG-3, MIG-6): a link from
 * a source's record can name a registration, in `import_links.event_registration_id`, a reference that acts
 * on nothing by itself (R51), indexed, and the checks of a link's type and of its one local record take
 * `registration`. Until this is applied, a run brings no registration. Safe to run again.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the column, and let the checks of a link take registrations.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('import_links', 'event_registration_id')) {
            Schema::table('import_links', static function (Blueprint $table): void {
                $table->foreignId('event_registration_id')->nullable()->constrained('event_registrations');
                $table->index('event_registration_id');
            });
        }
        DB::statement('ALTER TABLE import_links DROP CONSTRAINT IF EXISTS import_links_type_known');
        DB::statement("ALTER TABLE import_links ADD CONSTRAINT import_links_type_known CHECK (type IN ('person', 'household', 'membership', 'event', 'registration'))");
        DB::statement('ALTER TABLE import_links DROP CONSTRAINT IF EXISTS import_links_one_local_record');
        DB::statement("ALTER TABLE import_links ADD CONSTRAINT import_links_one_local_record CHECK ((type = 'person') = (person_id IS NOT NULL) AND (type = 'household') = (household_id IS NOT NULL) AND (type = 'membership') = (membership_id IS NOT NULL) AND (type = 'event') = (event_id IS NOT NULL) AND (type = 'registration') = (event_registration_id IS NOT NULL))");
    }
};
