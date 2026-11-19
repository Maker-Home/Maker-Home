<?php

/*
 * Who is active for each course (docs/design.md CERT-11): `course_active_instructors`, a row for a course
 * and a person chosen from its list of instructors, the holders of the certification it names for its
 * teachers. A row means active, and a person is active only while they have one and are on the list, so
 * nothing is stored that the holdings already say (P6). One row for a course and a person. Who marked, and
 * when, is the audit trail's.
 *
 * Every holding not revoked of a certification a course names for its teachers, whatever its state, is
 * given a row, as the system's doing through the audit path: everyone on a list is active, as everyone was
 * told before, and a holder whose holding has expired is active again once it is renewed. A fresh install
 * has no holding yet when this runs, and makes no row.
 *
 * Like every record table, it has no default but its key and public id, and its references act on
 * nothing (R51).
 */

declare(strict_types=1);

use App\Contracts\ActorContext;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Models\Courses\CourseActiveInstructor;
use App\Support\Audit\Actor;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** What the trail names as the cause. */
    private const string CAUSE = 'migration:courseActiveInstructors';

    /**
     * Make the table, and a row for each holder of the certification of a course's teachers.
     */
    public function up(): void
    {
        Schema::create('course_active_instructors', static function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('course_id')->constrained('courses');
            $table->foreignId('person_id')->constrained('people');
            $table->timestampsTz(6);

            $table->unique(['course_id', 'person_id']);
            $table->index('person_id');
        });
        $system = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::CAUSE);
        app(ActorContext::class)->actingAs($system, static function (): void {
            $holders = DB::table('courses')
                ->join('certification_holdings', 'certification_holdings.certification_id', '=', 'courses.instructor_certification_id')
                ->whereNull('certification_holdings.revoked_at')
                ->orderBy('courses.id')->orderBy('certification_holdings.id')
                ->get(['courses.id as course_id', 'certification_holdings.person_id as person_id']);
            $made = [];
            foreach ($holders as $holder) {
                $courseKey = (int) $holder->course_id;
                $personKey = (int) $holder->person_id;
                if (isset($made[$courseKey][$personKey])) {
                    continue;
                }
                $made[$courseKey][$personKey] = true;
                (new CourseActiveInstructor(['course_id' => $courseKey, 'person_id' => $personKey]))->save();
            }
        });
    }
};
