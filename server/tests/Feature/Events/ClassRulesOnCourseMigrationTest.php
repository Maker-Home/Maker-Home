<?php

declare(strict_types=1);

namespace Tests\Feature\Events;

use App\Services\Audit\AuditedConnection;
use App\Services\Audit\MigrationWindow;
use App\Support\PublicIdGenerator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\ApiTestCase;
use Tests\TestCase;

/**
 * The migration that keeps a class's rules on its course (docs/design.md EVT-1, R570, D234): the tables are
 * put back as they were, inside a transaction that is rolled back, and the migration is run on them. A
 * course with classes takes its categories, who it is for and the waiver from its most recent class; a
 * course with none, or whose most recent class was private, is for members where it has no nonmember's
 * price and for everyone otherwise, and a course with none asks the waiver and has no category. Each class
 * loses its copies of its course's facts, an event that was private stays private, a private general event
 * is given who it is for by the same rule, and a general event keeps what it had. Each write goes through
 * the audit path, as the migration's doing.
 */
final class ClassRulesOnCourseMigrationTest extends TestCase
{
    public function test_each_course_takes_its_rules_from_its_latest_class_or_its_prices_and_each_class_loses_its_copies(): void
    {
        $ids = $this->app->make(PublicIdGenerator::class);
        $window = $this->app->make(MigrationWindow::class);
        $now = CarbonImmutable::now();
        $made = [];
        $marked = [];

        DB::beginTransaction();
        try {
            $window->during(static function () use ($ids, $now, &$made, &$marked): void {
                foreach (['events_rules_of_a_general_event_alone', 'events_private_never_published', 'events_audience_known'] as $constraint) {
                    DB::statement("ALTER TABLE events DROP CONSTRAINT {$constraint}");
                }
                DB::statement('ALTER TABLE courses DROP CONSTRAINT courses_audience_known');
                DB::statement('DROP TABLE course_category_links');
                DB::statement('ALTER TABLE courses DROP COLUMN audience, DROP COLUMN waiver_asked');
                DB::statement('ALTER TABLE events DROP COLUMN private, DROP COLUMN note');
                DB::statement("ALTER TABLE events ADD CONSTRAINT events_audience_known CHECK (audience IN ('everyone', 'members', 'private'))");
                DB::statement("ALTER TABLE events ADD CONSTRAINT events_private_never_published CHECK (audience <> 'private' OR published_at IS NULL)");
                $categories = [];
                foreach ([901, 902, 903, 904, 905, 906] as $mark) {
                    $categories[$mark] = (int) DB::table('event_categories')->insertGetId(['public_id' => $ids->next()->value, 'name' => 'Category '.$mark, 'created_at' => $now, 'updated_at' => $now]);
                }
                $marked = $categories;
                // Columns a later migration added, which the rows need.
                $access = ['access_starts_before_seconds' => 900, 'access_ends_after_seconds' => 900, 'instructor_first_at_outside_doors' => true];
                $course = static function (?int $nonmember) use ($ids, $now, $access): int {
                    return (int) DB::table('courses')->insertGetId(['public_id' => $ids->next()->value, 'name' => 'Course '.$ids->next()->value, 'description' => 'Text.', 'member_price_amount' => 0, 'member_price_currency' => 'USD',
                        'nonmember_price_amount' => $nonmember, 'nonmember_price_currency' => $nonmember === null ? null : 'USD', ...$access, 'roster_type' => 'standard', 'roster_scope' => 'registered', 'created_at' => $now, 'updated_at' => $now]);
                };
                $event = static function (?int $course, string $audience, bool $waiver, array $marks, int $minutesAgo, ?int $nonmember = null) use ($ids, $now, $categories, $access): int {
                    $at = $now->subMinutes($minutesAgo);
                    $key = (int) DB::table('events')->insertGetId(['public_id' => $ids->next()->value, 'title' => 'Event '.$ids->next()->value, 'description' => 'Its text.', 'course_id' => $course, 'audience' => $audience,
                        'registration' => 'here', 'waiver_asked' => $waiver, 'nonmember_price_amount' => $nonmember, 'nonmember_price_currency' => $nonmember === null ? null : 'USD', 'guest_limit' => 0, ...$access, 'created_at' => $at, 'updated_at' => $at]);
                    foreach ($marks as $mark) {
                        DB::table('event_category_links')->insert(['public_id' => $ids->next()->value, 'event_id' => $key, 'event_category_id' => $categories[$mark], 'created_at' => $at, 'updated_at' => $at]);
                    }
                    DB::table('event_age_lines')->insert(['public_id' => $ids->next()->value, 'event_id' => $key, 'from_age' => 0, 'line' => 'notAtAll', 'created_at' => $at, 'updated_at' => $at]);

                    return $key;
                };
                $made['withClasses'] = $course(3500);
                $made['olderClass'] = $event($made['withClasses'], 'everyone', false, [901], 20);
                $made['latestClass'] = $event($made['withClasses'], 'members', true, [902, 903], 10);
                $made['noClassNoNonmember'] = $course(null);
                $made['noClassNonmember'] = $course(4000);
                $made['privateLatest'] = $course(null);
                $made['privateClass'] = $event($made['privateLatest'], 'private', false, [904], 5);
                $made['privateGeneral'] = $event(null, 'private', true, [905], 5);
                $made['general'] = $event(null, 'everyone', false, [906], 5, 1000);
                (require database_path('migrations/2026_11_15_600101_keep_a_class_rules_on_its_course.php'))->up();
            });

            $course = static fn (string $key): array => (array) DB::table('courses')->where('id', $made[$key])->first(['audience', 'waiver_asked']);
            $categories = static fn (string $key): array => DB::table('course_category_links')->where('course_id', $made[$key])->orderBy('id')->pluck('event_category_id')->map(static fn (mixed $id): int => (int) $id)->all();
            $this->assertSame(['audience' => 'members', 'waiver_asked' => true], ApiTestCase::withoutTags($course('withClasses')), 'From the latest class.');
            $this->assertSame([$marked[902] ?? 0, $marked[903] ?? 0], $categories('withClasses'));
            $this->assertSame(['audience' => 'members', 'waiver_asked' => true], ApiTestCase::withoutTags($course('noClassNoNonmember')));
            $this->assertSame([], $categories('noClassNoNonmember'));
            $this->assertSame(['audience' => 'everyone', 'waiver_asked' => true], ApiTestCase::withoutTags($course('noClassNonmember')));
            $this->assertSame(['audience' => 'members', 'waiver_asked' => false], ApiTestCase::withoutTags($course('privateLatest')), 'A private class gives no audience; the prices do.');
            $this->assertSame([$marked[904] ?? 0], $categories('privateLatest'));

            $event = static fn (string $key): array => (array) DB::table('events')->where('id', $made[$key])->first(['title', 'description', 'audience', 'waiver_asked', 'private']);
            foreach (['olderClass', 'latestClass', 'privateClass'] as $class) {
                $this->assertSame(['title' => null, 'description' => null, 'audience' => null, 'waiver_asked' => null, 'private' => $class === 'privateClass'], ApiTestCase::withoutTags($event($class)), $class);
                $this->assertSame(0, DB::table('event_category_links')->where('event_id', $made[$class])->count(), $class);
                $this->assertSame(0, DB::table('event_age_lines')->where('event_id', $made[$class])->count(), $class);
            }
            $this->assertSame(['members', true, true], array_values(array_intersect_key($event('privateGeneral'), array_flip(['audience', 'waiver_asked', 'private']))));
            $general = $event('general');
            $this->assertSame(['everyone', false, false], [$general['audience'], $general['waiver_asked'], $general['private']]);
            $this->assertSame(1, DB::table('event_category_links')->where('event_id', $made['general'])->count());
            $this->assertSame(1, DB::table('event_age_lines')->where('event_id', $made['general'])->count());

            $connection = DB::connection();
            $this->assertInstanceOf(AuditedConnection::class, $connection);
            $types = [];
            foreach ($connection->heldAuditEntries() as $entry) {
                if ($entry->actor->cause === 'migration:classRulesOnCourse') {
                    $types[$entry->recordType][$entry->action->value] = true;
                }
            }
            $this->assertArrayHasKey('updated', $types['course'] ?? []);
            $this->assertArrayHasKey('created', $types['courseCategoryLink'] ?? []);
            $this->assertArrayHasKey('updated', $types['event'] ?? []);
            $this->assertArrayHasKey('deleted', $types['eventCategoryLink'] ?? []);
            $this->assertArrayHasKey('deleted', $types['eventAgeLine'] ?? []);
        } finally {
            DB::rollBack();
        }
        $this->assertTrue(Schema::hasColumn('events', 'private'));
    }
}
