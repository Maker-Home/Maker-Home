<?php

/*
 * An import makes a course from a source's event whose title no course in use has (docs/design.md MIG-2):
 * a link from the title, as it is compared, can name a course, in `import_links.course_id`, a reference that
 * acts on nothing by itself, indexed, with no action on delete, and the checks of a link's type and of its
 * one local record take `course`.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the column, and let the checks of a link take courses.
     */
    public function up(): void
    {
        Schema::table('import_links', static function (Blueprint $table): void {
            $table->foreignId('course_id')->nullable()->constrained('courses');
            $table->index('course_id');
        });
        DB::statement('ALTER TABLE import_links DROP CONSTRAINT IF EXISTS import_links_type_known');
        DB::statement("ALTER TABLE import_links ADD CONSTRAINT import_links_type_known CHECK (type IN ('person', 'household', 'membership', 'event', 'registration', 'certification', 'plan', 'course'))");
        DB::statement('ALTER TABLE import_links DROP CONSTRAINT IF EXISTS import_links_one_local_record');
        DB::statement("ALTER TABLE import_links ADD CONSTRAINT import_links_one_local_record CHECK ((type = 'person') = (person_id IS NOT NULL) AND (type = 'household') = (household_id IS NOT NULL) AND (type = 'membership') = (membership_id IS NOT NULL) AND (type = 'event') = (event_id IS NOT NULL) AND (type = 'registration') = (event_registration_id IS NOT NULL) AND (type = 'certification') = (certification_id IS NOT NULL) AND (type = 'plan') = (plan_id IS NOT NULL) AND (type = 'course') = (course_id IS NOT NULL))");
    }
};
