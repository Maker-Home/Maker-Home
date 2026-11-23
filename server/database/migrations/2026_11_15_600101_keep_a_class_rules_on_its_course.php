<?php

/*
 * A class's rules are its course's, and are kept there alone (docs/design.md EVT-1, R570, R392, D234). A
 * course now states its categories, who it is for and whether the waiver is asked, beside its age lines,
 * and every class of it reads them from the course. A class keeps only what is its own. Whether an event is
 * private becomes a fact of its own, apart from who it is for, which has two values. An event may carry a
 * note for that one event.
 *
 * The courses on file are filled once, here. Each takes its categories and whether the waiver is asked from
 * its most recent class, and who it is for from that class unless it was private. A course with no class,
 * or whose most recent class was private, is for members where it has no nonmember's price and for
 * everyone otherwise. A course with no class asks the waiver and has no category. A general event that was
 * private is given who it is for by the same rule from its own nonmember's price. Then each class's own
 * copies of the course's facts are dropped: its title, its text, who it is for, the waiver, its age lines
 * and its categories. An event that was private stays private. Each row is written through its own audit
 * path, as the system's doing. A fresh install has no course and no event when this runs, and changes
 * nothing but the schema.
 *
 * Like every column of a record table, none has a default (R51): the two columns that must not be empty
 * are added empty, filled, and only then made required.
 */

declare(strict_types=1);

use App\Contracts\ActorContext;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Enums\Events\EventAudience;
use App\Models\Courses\Course;
use App\Models\Courses\CourseCategoryLink;
use App\Models\Events\Event;
use App\Models\Events\EventAgeLine;
use App\Models\Events\EventCategoryLink;
use App\Support\Audit\Actor;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** What the trail names as the cause. */
    private const string CAUSE = 'migration:classRulesOnCourse';

    /**
     * Add the course's rules and the event's own facts, fill them from what is on file, drop a class's
     * copies, and hold the new shape with constraints.
     */
    public function up(): void
    {
        Schema::table('courses', function (Blueprint $table): void {
            $table->text('audience')->nullable();
            $table->boolean('waiver_asked')->nullable();
        });
        Schema::create('course_category_links', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('course_id')->constrained('courses');
            $table->foreignId('event_category_id')->constrained('event_categories');
            $table->timestampsTz(6);

            $table->unique(['course_id', 'event_category_id']);
            $table->index('event_category_id');
        });
        DB::statement('ALTER TABLE events DROP CONSTRAINT events_audience_known');
        DB::statement('ALTER TABLE events DROP CONSTRAINT events_private_never_published');
        Schema::table('events', function (Blueprint $table): void {
            $table->boolean('private')->nullable();
            $table->text('note')->nullable();
            $table->text('title')->nullable()->change();
            $table->text('description')->nullable()->change();
            $table->text('audience')->nullable()->change();
            $table->boolean('waiver_asked')->nullable()->change();
        });

        $system = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::CAUSE);
        app(ActorContext::class)->actingAs($system, function (): void {
            $this->fillCourses();
            $this->fillEvents();
        });

        DB::statement('ALTER TABLE courses ALTER COLUMN audience SET NOT NULL');
        DB::statement('ALTER TABLE courses ALTER COLUMN waiver_asked SET NOT NULL');
        DB::statement("ALTER TABLE courses ADD CONSTRAINT courses_audience_known CHECK (audience IN ('everyone', 'members'))");
        DB::statement('ALTER TABLE events ALTER COLUMN private SET NOT NULL');
        DB::statement("ALTER TABLE events ADD CONSTRAINT events_audience_known CHECK (audience IN ('everyone', 'members'))");
        DB::statement('ALTER TABLE events ADD CONSTRAINT events_private_never_published CHECK (NOT private OR published_at IS NULL)');
        DB::statement('ALTER TABLE events ADD CONSTRAINT events_rules_of_a_general_event_alone CHECK ((course_id IS NULL) = (title IS NOT NULL) AND (course_id IS NULL) = (description IS NOT NULL) AND (course_id IS NULL) = (audience IS NOT NULL) AND (course_id IS NULL) = (waiver_asked IS NOT NULL))');
    }

    /**
     * Give each course its categories, who it is for and the waiver, from its most recent class.
     */
    private function fillCourses(): void
    {
        foreach ((new Course)->newQuery()->orderBy('id')->get() as $course) {
            $latest = DB::table('events')->where('course_id', $course->id)->orderByDesc('created_at')->orderByDesc('id')->first();
            $fallback = $course->nonmember_price_amount === null ? EventAudience::Members : EventAudience::Everyone;
            if ($latest === null) {
                $course->audience = $fallback;
                $course->setAttribute('waiver_asked', true);
                $course->save();

                continue;
            }
            /** @var object{id: int, audience: string, waiver_asked: bool} $latest */
            $course->audience = EventAudience::tryFrom((string) $latest->audience) ?? $fallback;
            $course->setAttribute('waiver_asked', (bool) $latest->waiver_asked);
            $course->save();
            foreach (DB::table('event_category_links')->where('event_id', $latest->id)->orderBy('id')->pluck('event_category_id') as $key) {
                (new CourseCategoryLink(['course_id' => $course->id, 'event_category_id' => (int) $key]))->save();
            }
        }
    }

    /**
     * Mark each event private or not, give a private general event who it is for, and drop each class's
     * copies of its course's facts.
     */
    private function fillEvents(): void
    {
        foreach (DB::table('events')->orderBy('id')->get(['id', 'course_id', 'audience', 'nonmember_price_amount']) as $row) {
            /** @var object{id: int, course_id: ?int, audience: string, nonmember_price_amount: ?int} $row */
            $event = (new Event)->newQuery()->whereKey($row->id)->firstOrFail();
            $private = $row->audience === 'private';
            $event->private = $private;
            if ($row->course_id === null) {
                if ($private) {
                    $event->audience = $row->nonmember_price_amount === null ? EventAudience::Members : EventAudience::Everyone;
                }
                $event->save();

                continue;
            }
            $event->fill(['title' => null, 'description' => null, 'audience' => null, 'waiver_asked' => null]);
            $event->save();
            foreach ((new EventAgeLine)->newQuery()->where('event_id', $event->id)->get() as $line) {
                $line->delete();
            }
            foreach ((new EventCategoryLink)->newQuery()->where('event_id', $event->id)->get() as $link) {
                $link->delete();
            }
        }
    }
};
