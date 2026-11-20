<?php

declare(strict_types=1);

namespace Tests\Feature\Events;

use App\Services\Audit\AuditedConnection;
use App\Services\Audit\MigrationWindow;
use App\Support\PublicIdGenerator;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Tests\ApiTestCase;
use Tests\Support\MemoryLogger;
use Tests\TestCase;

/**
 * The migration that keeps a class's prices, materials fee, length and seats on its course (docs/design.md
 * EVT-1, EVT-2, EVT-6, P6): the rows are put back as they were before it, inside a transaction that is
 * rolled back, and the migration is run on them. Of the three shapes, a class and its course that state
 * different values keep the course's; a value the course states and the class does not is the course's; a
 * value only classes state is given to the course from its most recent class not canceled that states one,
 * a price or the seats from a class registered for here, the length from any. Each class that differed is
 * logged with both values, and a class nobody registers for here or one for members is no difference. Every
 * class is then emptied of the eight columns, a general event keeps its own, a constraint holds a class to
 * none, and each write goes through the audit path as the migration's doing.
 */
final class ClassPricesAndSeatsOnCourseMigrationTest extends TestCase
{
    public function test_each_of_the_three_shapes_ends_on_the_course_each_difference_is_logged_and_a_class_is_held_to_none(): void
    {
        $ids = $this->app->make(PublicIdGenerator::class);
        $window = $this->app->make(MigrationWindow::class);
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $now = CarbonImmutable::now();
        $made = [];

        DB::beginTransaction();
        try {
            $window->during(static function () use ($ids, $now, &$made): void {
                DB::statement('ALTER TABLE events DROP CONSTRAINT events_prices_and_seats_of_a_general_event_alone');
                $usd = static fn (?int $amount): ?string => $amount === null ? null : 'USD';
                $access = ['access_starts_before_seconds' => 900, 'access_ends_after_seconds' => 900, 'instructor_first_at_outside_doors' => true];
                $course = static function (?int $member, ?int $nonmember, ?int $length, ?int $seats, string $audience = 'everyone') use ($ids, $now, $access, $usd): int {
                    return (int) DB::table('courses')->insertGetId(['public_id' => $ids->next()->value, 'name' => 'Course '.$ids->next()->value, 'description' => 'Text.', 'audience' => $audience, 'waiver_asked' => true,
                        'member_price_amount' => $member, 'member_price_currency' => $usd($member), 'nonmember_price_amount' => $nonmember, 'nonmember_price_currency' => $usd($nonmember),
                        'length_seconds' => $length, 'seats' => $seats, ...$access, 'roster_type' => 'standard', 'roster_scope' => 'registered', 'created_at' => $now, 'updated_at' => $now]);
                };
                $event = static function (?int $course, array $values, int $minutesAgo, string $registration = 'here', bool $canceled = false) use ($ids, $now, $access, $usd): int {
                    $at = $now->subMinutes($minutesAgo);
                    $general = $course === null;
                    $member = $values['member'] ?? null;
                    $nonmember = $values['nonmember'] ?? null;
                    $fee = $values['fee'] ?? null;

                    return (int) DB::table('events')->insertGetId(['public_id' => $ids->next()->value, 'course_id' => $course, 'title' => $general ? 'General '.$ids->next()->value : null, 'description' => $general ? 'Its text.' : null,
                        'audience' => $general ? 'everyone' : null, 'waiver_asked' => $general ? true : null, 'private' => false, 'registration' => $registration, 'guest_limit' => 0,
                        'member_price_amount' => $member, 'member_price_currency' => $usd($member), 'nonmember_price_amount' => $nonmember, 'nonmember_price_currency' => $usd($nonmember),
                        'materials_fee_amount' => $fee, 'materials_fee_currency' => $usd($fee), 'length_seconds' => $values['length'] ?? null, 'seat_limit' => $values['seats'] ?? null,
                        'canceled_at' => $canceled ? $at : null, 'cancel_reason' => $canceled ? 'Called off.' : null, ...$access, 'created_at' => $at, 'updated_at' => $at]);
                };
                // Shape one: both state a value and they differ; the course's stands.
                $made['bothCourse'] = $course(2500, 4000, 7200, 8);
                $made['bothClass'] = $event($made['bothCourse'], ['member' => 3000, 'nonmember' => 4000, 'length' => 7200, 'seats' => 8], 10);
                // Shape two: the course states one and the class none; the course's stands.
                $made['courseOnlyClass'] = $event($made['bothCourse'], ['member' => 2500, 'nonmember' => 4000, 'length' => 7200], 9);
                // Shape three: the classes state one and the course none; the most recent class not canceled gives it.
                $made['classOnlyCourse'] = $course(null, null, null, null);
                $made['olderClass'] = $event($made['classOnlyCourse'], ['member' => 1000, 'nonmember' => 2000, 'fee' => 300, 'length' => 3600, 'seats' => 4], 30);
                $made['latestClass'] = $event($made['classOnlyCourse'], ['member' => 1500, 'nonmember' => 2500, 'seats' => 5], 20);
                $made['latestCanceled'] = $event($made['classOnlyCourse'], ['member' => 9999, 'nonmember' => 9999, 'fee' => 9999, 'length' => 9999, 'seats' => 99], 5, canceled: true);
                $made['nobodyRegisters'] = $event($made['classOnlyCourse'], ['member' => 0, 'nonmember' => 0, 'length' => 3600], 1, 'none');
                // No difference: zeros of a class nobody registers for here, and no nonmember's price at a class for members.
                $made['quietCourse'] = $course(2500, 4000, 7200, 6, 'members');
                $made['quietClass'] = $event($made['quietCourse'], ['member' => 2500, 'length' => 7200, 'seats' => 6], 8);
                $made['quietNone'] = $event($made['quietCourse'], ['member' => 0, 'length' => 7200], 7, 'none');
                $made['general'] = $event(null, ['member' => 700, 'nonmember' => 900, 'length' => 5400, 'seats' => 20], 3);
                (require database_path('migrations/2026_11_18_050101_keep_a_class_prices_and_seats_on_its_course.php'))->up();
            });

            $course = static fn (string $key): array => (array) DB::table('courses')->where('id', $made[$key])->first(['member_price_amount', 'nonmember_price_amount', 'materials_fee_amount', 'materials_fee_currency', 'length_seconds', 'seats']);
            $this->assertSame([2500, 4000, null, null, 7200, 8], array_values($course('bothCourse')), 'The course\'s values stand.');
            $this->assertSame([1500, 2500, 300, 'USD', 3600, 5], array_values($course('classOnlyCourse')), 'From the most recent class not canceled that states each, the length from any class.');
            foreach (['bothClass', 'courseOnlyClass', 'olderClass', 'latestClass', 'latestCanceled', 'nobodyRegisters', 'quietClass', 'quietNone'] as $class) {
                $row = (array) DB::table('events')->where('id', $made[$class])->first(['seat_limit', 'member_price_amount', 'member_price_currency', 'nonmember_price_amount', 'nonmember_price_currency', 'materials_fee_amount', 'materials_fee_currency', 'length_seconds']);
                $this->assertSame(array_fill(0, 8, null), array_values($row), $class);
            }
            $general = (array) DB::table('events')->where('id', $made['general'])->first(['member_price_amount', 'nonmember_price_amount', 'length_seconds', 'seat_limit']);
            $this->assertSame([700, 900, 5400, 20], array_values($general), 'A general event keeps its own.');

            $logged = [];
            foreach ($log->entries() as $entry) {
                if (isset($entry['context']['differences'], $entry['context']['eventId'])) {
                    $logged[(string) $entry['context']['eventId']] = $entry['context']['differences'];
                }
            }
            $publicId = static fn (string $key): string => (string) DB::table('events')->where('id', $made[$key])->value('public_id');
            $this->assertSame(['memberPrice' => ['class' => 3000, 'course' => 2500]], ApiTestCase::withoutTags($logged[$publicId('bothClass')] ?? null));
            $this->assertSame(['seats' => ['class' => null, 'course' => 8]], ApiTestCase::withoutTags($logged[$publicId('courseOnlyClass')] ?? null));
            $this->assertSame(['memberPrice' => ['class' => 1000, 'course' => 1500], 'nonmemberPrice' => ['class' => 2000, 'course' => 2500], 'seats' => ['class' => 4, 'course' => 5]], ApiTestCase::withoutTags($logged[$publicId('olderClass')] ?? null));
            $this->assertSame(['materialsFee' => ['class' => null, 'course' => 300], 'lengthSeconds' => ['class' => null, 'course' => 3600]], ApiTestCase::withoutTags($logged[$publicId('latestClass')] ?? null));
            foreach (['latestCanceled', 'nobodyRegisters', 'quietClass', 'quietNone'] as $quiet) {
                $this->assertArrayNotHasKey($publicId($quiet), $logged, $quiet.' is no difference.');
            }
            // The run's database holds other tests' classes too: the count is of every class that differed.
            $counted = array_values(array_filter($log->entries(), static fn (array $entry): bool => $entry['message'] === 'Classes now read their prices, materials fee, length and seats from their course'));
            $this->assertSame([['level' => 'info', 'message' => $counted[0]['message'] ?? '', 'context' => ['classesThatDiffered' => count($logged)]]], ApiTestCase::withoutTags($counted));
            $this->assertGreaterThanOrEqual(4, count($logged));

            $connection = DB::connection();
            $this->assertInstanceOf(AuditedConnection::class, $connection);
            $types = [];
            foreach ($connection->heldAuditEntries() as $entry) {
                if ($entry->actor->cause === 'migration:classPricesAndSeatsOnCourse') {
                    $types[$entry->recordType][$entry->action->value] = true;
                }
            }
            $this->assertArrayHasKey('updated', $types['course'] ?? []);
            $this->assertArrayHasKey('updated', $types['event'] ?? []);

            $refused = false;
            $window->during(static function () use ($made, &$refused): void {
                DB::statement('SAVEPOINT held_to_none');
                try {
                    DB::table('events')->where('id', $made['bothClass'])->update(['seat_limit' => 3]);
                } catch (QueryException $failure) {
                    $refused = str_contains($failure->getMessage(), 'events_prices_and_seats_of_a_general_event_alone');
                }
                DB::statement('ROLLBACK TO SAVEPOINT held_to_none');
            });
            $this->assertTrue($refused, 'The constraint holds a class to none of the eight.');
        } finally {
            DB::rollBack();
        }
    }
}
