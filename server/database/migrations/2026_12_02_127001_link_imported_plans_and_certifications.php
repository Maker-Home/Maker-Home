<?php

/*
 * An import makes a plan for a source's plan and a certification for a source's group that no map names
 * (docs/design.md MIG-2, CERT-12): a link from a source's record can name a plan, in `import_links.plan_id`,
 * and a certification, in `import_links.certification_id`, each a reference that acts on nothing by itself,
 * indexed, with no action on delete, and the checks of a link's type and of its one local record take
 * `plan` and `certification`.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the two columns, and let the checks of a link take plans and certifications.
     */
    public function up(): void
    {
        Schema::table('import_links', static function (Blueprint $table): void {
            $table->foreignId('certification_id')->nullable()->constrained('certifications');
            $table->index('certification_id');
            $table->foreignId('plan_id')->nullable()->constrained('plans');
            $table->index('plan_id');
        });
        DB::statement('ALTER TABLE import_links DROP CONSTRAINT IF EXISTS import_links_type_known');
        DB::statement("ALTER TABLE import_links ADD CONSTRAINT import_links_type_known CHECK (type IN ('person', 'household', 'membership', 'event', 'registration', 'certification', 'plan'))");
        DB::statement('ALTER TABLE import_links DROP CONSTRAINT IF EXISTS import_links_one_local_record');
        DB::statement("ALTER TABLE import_links ADD CONSTRAINT import_links_one_local_record CHECK ((type = 'person') = (person_id IS NOT NULL) AND (type = 'household') = (household_id IS NOT NULL) AND (type = 'membership') = (membership_id IS NOT NULL) AND (type = 'event') = (event_id IS NOT NULL) AND (type = 'registration') = (event_registration_id IS NOT NULL) AND (type = 'certification') = (certification_id IS NOT NULL) AND (type = 'plan') = (plan_id IS NOT NULL))");
    }
};
