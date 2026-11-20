<?php

declare(strict_types=1);

namespace Tests\Feature\Courses;

use App\Models\Courses\Course;
use App\Models\Courses\CourseAccessArea;
use App\Models\Courses\CourseAccessTool;
use App\Models\Courses\CourseAgeLine;
use App\Models\Courses\CourseCategoryLink;
use App\Models\Courses\CourseEditableField;
use App\Models\Courses\CoursePicture;
use Illuminate\Support\Facades\DB;
use Tests\Support\Audit\AuditedModelCensus;
use Tests\TestCase;

/**
 * The courses part's records pass the audit census (docs/design.md AUD-9, R51): every column and every
 * reference declared, no column the database fills, no foreign key that acts; and the database holds a
 * price to nothing or more with its currency beside it, a length and seats above nothing, and one line
 * at most for a band of a course.
 */
final class CoursesCensusTest extends TestCase
{
    /** The part's record tables. */
    private const array TABLES = ['courses', 'course_age_lines', 'course_access_areas', 'course_access_tools', 'course_pictures', 'course_editable_fields'];

    /** The part's record models. */
    private const array MODELS = [Course::class, CourseAgeLine::class, CourseCategoryLink::class, CourseAccessArea::class, CourseAccessTool::class, CoursePicture::class, CourseEditableField::class];

    public function test_every_courses_model_declares_every_column_and_reference(): void
    {
        foreach (self::MODELS as $model) {
            $this->assertContains($model, AuditedModelCensus::applicationModels());
        }
        $this->assertSame([], AuditedModelCensus::findings(self::MODELS));
    }

    public function test_no_courses_table_has_a_default_or_a_foreign_key_that_acts(): void
    {
        foreach (self::TABLES as $table) {
            $this->assertContains($table, AuditedModelCensus::recordTables());
        }
        $this->assertSame([], AuditedModelCensus::tableFindings(self::TABLES));
    }

    public function test_no_courses_column_is_json(): void
    {
        $types = DB::table('information_schema.columns')->whereIn('table_name', self::TABLES)->where('table_schema', DB::raw('current_schema()'))->pluck('data_type')->all();

        $this->assertNotSame([], $types);
        $this->assertNotContains('json', $types);
        $this->assertNotContains('jsonb', $types);
    }

    public function test_a_price_is_nothing_or_more_with_its_currency_and_a_band_has_one_line_at_most(): void
    {
        $definition = static fn (string $name): string => (string) DB::scalar('select pg_get_constraintdef(oid) from pg_constraint where conname = ?', [$name]);

        $this->assertSame('CHECK ((member_price_amount >= 0))', $definition('courses_member_price_not_below_nothing'));
        $this->assertSame('CHECK (((member_price_amount IS NULL) = (member_price_currency IS NULL)))', $definition('courses_member_price_whole'));
        $this->assertSame('CHECK ((materials_fee_amount >= 0))', $definition('courses_materials_fee_not_below_nothing'));
        $this->assertSame('CHECK ((seats > 0))', $definition('courses_seats_above_nothing'));
        $this->assertSame('CHECK ((length_seconds > 0))', $definition('courses_length_above_nothing'));
        $this->assertSame('UNIQUE (course_id, from_age)', $definition('course_age_lines_course_id_from_age_unique'));
    }
}
