<?php

declare(strict_types=1);

namespace Tests\Feature\Events;

use App\Enums\Catalogue\Permission;
use App\Enums\Events\AgeLine;
use App\Enums\Events\EventAudience;
use App\Enums\Events\EventRegistration;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\Events\PricingLevel;
use App\Models\Memberships\Membership;
use App\Services\Courses\Courses;
use App\Support\Courses\NewCourse;
use App\Support\Events\CourseDetails;
use App\Support\Events\PricingLevelInput;
use Database\Fixtures\CourseFixture;
use Database\Fixtures\EventFixture;
use Illuminate\Support\Facades\DB;

/**
 * A class follows its course's prices, materials fee, length and seats (docs/design.md EVT-1, EVT-2,
 * EVT-5, EVT-6, EVT-15, P6): a class is sent none of them, and each sent, null included, is refused with
 * setOnTheCourse; a course's change is read on a published class at once, and none of the five is kept on
 * a class; a meeting sent with no end takes the course's length at that moment; a draft given a course
 * drops its own and one made general takes its course's as its own; an event started from a class and a
 * repeat of one copy none of them; the calendar's `free` filter gives the answer its read gives; a course
 * keeps a price a published class still to come needs; and publishing a class whose course has no price
 * says to set it on the course. A class copies its course's terms for registering and canceling as its own
 * when it is made, and a later change of the course's changes no class (EVT-7).
 */
final class ClassFollowsCourseTest extends EventsTestCase
{
    public function test_a_class_is_refused_each_of_its_courses_prices_and_seats_null_included_and_nothing_is_saved(): void
    {
        [, $as] = $this->admin();
        $course = $this->ground->twoPriceCourse($this->money(1000), $this->money(2000), $this->money(300));
        $currency = $this->money(0)->currency;
        $before = DB::table('events')->count();
        $words = 'This is set on the course, and every class of it follows it. Change it on the course.';

        foreach ([['seats' => 4], ['seats' => null], ['pricingLevels' => [['memberPrice' => ['amount' => 5, 'currency' => $currency]]]], ['pricingLevels' => [['nonmemberPrice' => null]]], ['pricingLevels' => [['materialsFee' => ['amount' => 0, 'currency' => $currency]]]]] as $sent) {
            $field = (string) array_key_first($sent);
            $refused = $this->callOperationFromRead('POST', '/api/v1/events', ['courseId' => $course->id, ...$sent], [...$as, 'Idempotency-Key' => 'event-'.$this->unknownId()->value])
                ->assertStatus(422)->assertJsonPath('error.code', 'setOnTheCourse');
            $this->assertSame([$field => $words], (array) $refused->json('error.fields'));
        }
        $all = $this->callOperationFromRead('POST', '/api/v1/events', ['courseId' => $course->id, 'seats' => 2, 'pricingLevels' => [['memberPrice' => null, 'nonmemberPrice' => null, 'materialsFee' => null]]], [...$as, 'Idempotency-Key' => 'event-'.$this->unknownId()->value])
            ->assertStatus(422)->assertJsonPath('error.code', 'setOnTheCourse');
        $this->assertEqualsCanonicalizing(['seats', 'pricingLevels'], array_keys((array) $all->json('error.fields')));
        $this->assertSame($before, DB::table('events')->count());

        $class = $this->events->event('A class', [$this->ground->category()], self::elsewhere(), $this->at(5), ['courseId' => $course->id], publish: false);
        $this->callOperationFromRead('PATCH', '/api/v1/events/'.$class->public_id, ['seats' => null], $as)->assertStatus(422)->assertJsonPath('error.code', 'setOnTheCourse')->assertJsonPath('error.fields.seats', $words);
        $this->callOperationFromRead('PATCH', '/api/v1/events/'.$class->public_id, ['pricingLevels' => [['memberPrice' => ['amount' => 1, 'currency' => $currency]]]], $as)->assertStatus(422)->assertJsonPath('error.code', 'setOnTheCourse');
        $this->assertSame([null, null], [$this->fresh($class)->seat_limit, $this->ownPrices($class)]);
    }

    public function test_a_change_on_the_course_is_read_on_its_published_class_at_once_and_nothing_of_it_is_kept_on_the_class(): void
    {
        [, $courses] = $this->signedIn([Permission::EventsCourseCreate, Permission::EventsCourseDelete, Permission::EventsCourseEdit, Permission::EventsCourseInstructorCreate, Permission::EventsCourseInstructorDelete, Permission::EventsCourseView]);
        $course = $this->ground->twoPriceCourse($this->money(1000), $this->money(2000), $this->money(300));
        $category = $this->ground->category();
        $class = $this->events->event('A class', [$category], self::elsewhere(), $this->at(5), ['courseId' => $course->id]);
        $this->callOperation('GET', '/api/v1/events/'.$class->public_id)->assertStatus(200)
            ->assertJsonPath('pricingLevels.0.memberPrice.amount', 1000)->assertJsonPath('pricingLevels.0.nonmemberPrice.amount', 2000)->assertJsonPath('pricingLevels.0.materialsFee.amount', 300)->assertJsonPath('seats.limit', 12);
        $hooks = count($this->eventHooks());

        $this->callOperationFromRead('PATCH', '/api/v1/courses/'.$course->id, ['pricingLevels' => [['id' => $course->pricingLevels[0]->id, 'memberPrice' => ['amount' => 1200, 'currency' => $this->money(0)->currency], 'nonmemberPrice' => ['amount' => 0, 'currency' => $this->money(0)->currency], 'materialsFee' => null]], 'seats' => 5], $courses)->assertStatus(200);

        $this->callOperation('GET', '/api/v1/events/'.$class->public_id)->assertStatus(200)
            ->assertJsonPath('pricingLevels.0.memberPrice.amount', 1200)->assertJsonPath('pricingLevels.0.nonmemberPrice.amount', 0)->assertJsonPath('pricingLevels.0.materialsFee', null)
            ->assertJsonPath('seats.limit', 5)->assertJsonPath('seats.left', 5);
        $listed = $this->callOperation('GET', '/api/v1/events?'.$this->span($category->id))->assertStatus(200);
        $this->assertSame([$class->public_id, 1200, 5], [$listed->json('items.0.id'), $listed->json('items.0.pricingLevels.0.memberPrice.amount'), $listed->json('items.0.seats.limit')]);
        $stored = $this->fresh($class);
        $this->assertSame([null, null, null], [$stored->seat_limit, $this->ownPrices($class), $stored->length_seconds]);
        $this->assertCount($hooks, $this->eventHooks(), 'A change on the course is no change of the event.');
    }

    public function test_a_class_copies_its_courses_terms_as_its_own_when_it_is_made_and_a_later_change_of_the_courses_changes_no_class(): void
    {
        [, $courses] = $this->signedIn([Permission::EventsCourseCreate, Permission::EventsCourseDelete, Permission::EventsCourseEdit, Permission::EventsCourseInstructorCreate, Permission::EventsCourseInstructorDelete, Permission::EventsCourseView]);
        $course = $this->ground->twoPriceCourse($this->money(1000), $this->money(2000), $this->money(300));
        $this->callOperationFromRead('PATCH', '/api/v1/courses/'.$course->id, ['cancelHoursBefore' => 72, 'cancellationFeePercent' => 25, 'registrationClosesHoursBefore' => 5], $courses)->assertStatus(200)
            ->assertJsonPath('cancelHoursBefore', 72)->assertJsonPath('cancellationFeePercent', 25)->assertJsonPath('registrationClosesHoursBefore', 5);

        $class = $this->events->event('A class', [$this->ground->category()], self::elsewhere(), $this->at(5), ['courseId' => $course->id]);
        $this->callOperationFromRead('PATCH', '/api/v1/courses/'.$course->id, ['cancelHoursBefore' => 24, 'registrationClosesHoursBefore' => null], $courses)->assertStatus(200)
            ->assertJsonPath('cancelHoursBefore', 24)->assertJsonMissingPath('registrationClosesHoursBefore');

        $this->callOperation('GET', '/api/v1/events/'.$class->public_id)->assertStatus(200)
            ->assertJsonPath('terms.cancelHoursBefore', 72)->assertJsonPath('terms.cancellationFeePercent', 25)->assertJsonPath('terms.registrationClosesHoursBefore', 5)
            ->assertJsonPath('cancelHoursBefore', 72)->assertJsonPath('cancellationFeePercent', 25)->assertJsonPath('registrationClosesHoursBefore', 5);
        $stored = $this->fresh($class);
        $this->assertSame([72, 25, 5], [$stored->cancel_hours_before, $stored->cancellation_fee_percent, $stored->registration_closes_hours_before], 'The class keeps the terms it was made with.');

        [, $as] = $this->admin();
        $this->callOperationFromRead('POST', '/api/v1/events', ['fromEventId' => $class->public_id, 'courseId' => $course->id, 'meetings' => [['startsAt' => self::iso($this->at(12, 10))]]], [...$as, 'Idempotency-Key' => 'event-'.$this->unknownId()->value])
            ->assertStatus(201)->assertJsonPath('terms.cancelHoursBefore', 72)->assertJsonPath('terms.cancellationFeePercent', 25)->assertJsonPath('terms.registrationClosesHoursBefore', 5);
        $this->callOperationFromRead('PATCH', '/api/v1/events/'.$class->public_id, ['cancelHoursBefore' => null, 'cancellationFeePercent' => null, 'registrationClosesHoursBefore' => null], $as)->assertStatus(200);
        $this->callOperation('GET', '/api/v1/events/'.$class->public_id)->assertStatus(200)->assertJsonPath('terms.cancelHoursBefore', 24)
            ->assertJsonMissingPath('cancelHoursBefore')->assertJsonMissingPath('cancellationFeePercent')->assertJsonMissingPath('registrationClosesHoursBefore');
    }

    public function test_a_meeting_sent_with_no_end_takes_the_courses_length_at_that_moment_and_a_later_change_moves_no_meeting(): void
    {
        [, $as] = $this->admin();
        [, $courses] = $this->signedIn([Permission::EventsCourseCreate, Permission::EventsCourseDelete, Permission::EventsCourseEdit, Permission::EventsCourseInstructorCreate, Permission::EventsCourseInstructorDelete, Permission::EventsCourseView]);
        $course = $this->ground->twoPriceCourse($this->money(1000), $this->money(2000), $this->money(0));
        $made = $this->callOperationFromRead('POST', '/api/v1/events', ['courseId' => $course->id, 'meetings' => [['startsAt' => self::iso($this->at(6, 10))]]], [...$as, 'Idempotency-Key' => 'event-'.$this->unknownId()->value])
            ->assertStatus(201)->assertJsonPath('meetings.0.endsAt', self::iso($this->at(6, 13)))->assertJsonPath('lengthSeconds', 10800);
        $id = (string) $made->json('id');
        $meeting = (string) $made->json('meetings.0.id');

        $this->callOperationFromRead('PATCH', '/api/v1/courses/'.$course->id, ['lengthSeconds' => 3600], $courses)->assertStatus(200);

        $this->callOperation('GET', '/api/v1/events/'.$id, headers: $as)->assertStatus(200)->assertJsonPath('lengthSeconds', 3600)->assertJsonPath('meetings.0.endsAt', self::iso($this->at(6, 13)));
        $kept = ['id' => $meeting, 'startsAt' => self::iso($this->at(6, 10)), 'endsAt' => self::iso($this->at(6, 13))];
        $this->callOperationFromRead('PUT', '/api/v1/events/'.$id.'/meetings', ['meetings' => [$kept, ['startsAt' => self::iso($this->at(13, 10))]], 'place' => ['type' => 'elsewhere', 'words' => 'The lot']], $as)
            ->assertStatus(200)->assertJsonPath('meetings.0.endsAt', self::iso($this->at(6, 13)))->assertJsonPath('meetings.1.endsAt', self::iso($this->at(13, 11)));
        $this->callOperationFromRead('PATCH', '/api/v1/courses/'.$course->id, ['lengthSeconds' => null], $courses)->assertStatus(200);
        $this->callOperationFromRead('PUT', '/api/v1/events/'.$id.'/meetings', ['meetings' => [$kept, ['startsAt' => self::iso($this->at(20, 10))]], 'place' => ['type' => 'elsewhere', 'words' => 'The lot']], $as)
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonPath('error.fields', ['meetings.1.endsAt' => 'Give its end: its course has no duration to take it from.']);
        $this->assertSame(2, $this->stored(EventMeeting::class)->where('event_id', $this->stored(Event::class)->where('public_id', $id)->sole()->id)->count());
    }

    public function test_a_draft_given_a_course_drops_its_own_and_a_draft_made_general_takes_its_courses_as_its_own(): void
    {
        [, $as] = $this->admin();
        $course = $this->ground->twoPriceCourse($this->money(1000), $this->money(2000), $this->money(300));
        $category = $this->ground->category();
        $draft = $this->events->event('Own prices', [$category], self::elsewhere(), $this->at(5), ['seats' => 3, 'prices.member' => $this->money(500), 'prices.nonmember' => $this->money(700)], publish: false);
        $this->assertSame([3, [500, 700, null]], [$this->fresh($draft)->seat_limit, $this->ownPrices($draft)]);

        $this->callOperationFromRead('PATCH', '/api/v1/events/'.$draft->public_id, ['courseId' => $course->id], $as)->assertStatus(200)
            ->assertJsonPath('pricingLevels.0.memberPrice.amount', 1000)->assertJsonPath('pricingLevels.0.materialsFee.amount', 300)->assertJsonPath('seats.limit', 12)->assertJsonPath('lengthSeconds', 10800);
        $this->assertSame([null, null, null], [$this->fresh($draft)->seat_limit, $this->ownPrices($draft), $this->fresh($draft)->length_seconds], 'Its own levels are retired, and its course\'s read.');

        $this->callOperationFromRead('PATCH', '/api/v1/events/'.$draft->public_id, ['courseId' => null, 'title' => 'Made general', 'categoryIds' => [$category->id], 'seats' => 8], $as)->assertStatus(200)
            ->assertJsonPath('type', 'generalEvent')->assertJsonPath('pricingLevels.0.memberPrice.amount', 1000)->assertJsonPath('pricingLevels.0.nonmemberPrice.amount', 2000)
            ->assertJsonPath('pricingLevels.0.materialsFee.amount', 300)->assertJsonPath('seats.limit', 8)->assertJsonPath('lengthSeconds', 10800);
        $this->ground->changeCourse($course, 'Other words.', $this->money(9900), 2);
        $general = $this->fresh($draft);
        $this->assertSame([8, [1000, 2000, 300], 10800], [$general->seat_limit, $this->ownPrices($general), $general->length_seconds], 'Its own from now, copies of its course\'s: the course changes none of it.');
    }

    public function test_an_event_started_from_a_class_and_the_repeats_of_a_class_copy_none_of_its_courses_prices_and_seats(): void
    {
        [, $as] = $this->admin();
        $course = $this->ground->twoPriceCourse($this->money(1000), $this->money(2000), $this->money(300));
        $area = $this->ground->area();
        $class = $this->events->event('A class', [$this->ground->category()], EventFixture::area($area), $this->at(5), ['courseId' => $course->id]);

        $started = $this->callOperationFromRead('POST', '/api/v1/events', ['fromEventId' => $class->public_id, 'meetings' => [['startsAt' => self::iso($this->at(40, 10)), 'areas' => [['areaId' => $area->id]]]]], [...$as, 'Idempotency-Key' => 'event-'.$this->unknownId()->value])
            ->assertStatus(201)->assertJsonPath('type', 'class')->assertJsonPath('pricingLevels.0.memberPrice.amount', 1000)->assertJsonPath('meetings.0.endsAt', self::iso($this->at(40, 13)));
        $repeats = (array) $this->callOperationFromRead('POST', '/api/v1/events/'.$class->public_id.'/repeat', ['recurrence' => ['frequency' => 'weekly', 'count' => 3]], [...$as, 'Idempotency-Key' => 'repeat-'.$this->unknownId()->value])
            ->assertStatus(201)->json('items');
        $ids = [(string) $started->json('id'), ...array_map(static fn (array $item): string => (string) $item['id'], $repeats)];
        $this->assertCount(3, $ids);
        foreach ($this->stored(Event::class)->whereIn('public_id', $ids)->get() as $made) {
            $this->assertSame([null, null, null], [$made->seat_limit, $this->ownPrices($made), $made->length_seconds]);
        }

        $this->ground->changeCourse($course, 'Other words.', $this->money(4400), 6);

        foreach ($ids as $id) {
            $this->callOperation('GET', '/api/v1/events/'.$id, headers: $as)->assertStatus(200)->assertJsonPath('pricingLevels.0.memberPrice.amount', 4400)->assertJsonPath('seats.limit', 6);
        }
    }

    public function test_the_calendars_free_filter_gives_the_answer_the_read_of_each_event_gives(): void
    {
        // A member in good standing is given every event whole, those for members among them.
        [, $as] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding());
        $category = $this->ground->category();
        $course = fn (int $member, ?int $nonmember, ?int $fee, EventAudience $audience = EventAudience::Everyone): CourseDetails => $this->courseOf($member, $nonmember, $fee, $audience);
        $at = fn (int $hour): \DateTimeImmutable => $this->at(9, $hour);
        $made = [
            $this->events->event('General free', [$category], self::elsewhere(), $at(1), ['prices.member' => $this->money(0), 'prices.nonmember' => $this->money(0)]),
            $this->events->event('General priced', [$category], self::elsewhere(), $at(2), ['prices.member' => $this->money(500), 'prices.nonmember' => $this->money(800)]),
            $this->events->event('General nobody registers', [$category], self::elsewhere(), $at(3), ['registration' => EventRegistration::None]),
            $this->events->event('Class priced', [$category], self::elsewhere(), $at(5), ['courseId' => $course(1000, 2000, null)->id]),
            $this->events->event('Class free', [$category], self::elsewhere(), $at(6), ['courseId' => $course(0, 0, null)->id]),
            $this->events->event('Class nonmembers pay', [$category], self::elsewhere(), $at(8), ['courseId' => $course(0, 500, 0)->id]),
            $this->events->event('Class for members with a nonmember price', [$category], self::elsewhere(), $at(9), ['courseId' => $course(0, 500, null, EventAudience::Members)->id]),
            $this->events->event('Class with a fee', [$category], self::elsewhere(), $at(10), ['courseId' => $course(0, 0, 200)->id]),
            $this->events->event('Class priced nobody registers', [$category], self::elsewhere(), $at(11), ['courseId' => $course(1000, 2000, 300)->id, 'registration' => EventRegistration::None]),
        ];

        $free = $this->listed($this->span($category->id).'&free=true', $as);
        $notFree = $this->listed($this->span($category->id).'&free=false', $as);

        $titles = [];
        foreach ($made as $event) {
            $titles[$event->public_id] = $event->title ?? $event->public_id;
        }
        $this->assertSame([], array_values(array_diff_key($titles, array_flip([...$free, ...$notFree]))), 'Every event is listed, free or not.');
        $this->assertCount(count($made), [...$free, ...$notFree], 'Every event is listed once.');
        $read = [];
        foreach ($made as $event) {
            $response = $this->callOperation('GET', '/api/v1/events/'.$event->public_id, headers: $as)->assertStatus(200);
            $amount = static fn (string $path): ?int => $response->json($path) === null ? null : (int) $response->json($path.'.amount');
            $read[$event->public_id] = $amount('pricingLevels.0.memberPrice') === 0 && in_array($amount('pricingLevels.0.nonmemberPrice'), [null, 0], true) && in_array($amount('pricingLevels.0.materialsFee'), [null, 0], true);
        }
        $this->assertEqualsCanonicalizing(array_keys(array_filter($read)), $free);
        $this->assertEqualsCanonicalizing(array_keys(array_filter($read, static fn (bool $isFree): bool => ! $isFree)), $notFree);
        $this->assertCount(5, $free, 'The general free and nobody registers, and the three classes free as their courses read them.');
    }

    public function test_a_course_keeps_a_price_a_published_class_still_to_come_needs(): void
    {
        [, $courses] = $this->signedIn([Permission::EventsCourseCreate, Permission::EventsCourseDelete, Permission::EventsCourseEdit, Permission::EventsCourseInstructorCreate, Permission::EventsCourseInstructorDelete, Permission::EventsCourseView]);
        $course = $this->ground->twoPriceCourse($this->money(1000), $this->money(2000), $this->money(0));
        $currency = $this->money(0)->currency;
        $path = '/api/v1/courses/'.$course->id;
        $draft = $this->events->event('A draft', [$this->ground->category()], self::elsewhere(), $this->at(5), ['courseId' => $course->id], publish: false);
        $id = $course->pricingLevels[0]->id;
        $level = static fn (?int $member, ?int $nonmember, array $more = []): array => ['id' => $id, 'memberPrice' => $member === null ? null : ['amount' => $member, 'currency' => $currency], 'nonmemberPrice' => $nonmember === null ? null : ['amount' => $nonmember, 'currency' => $currency], ...$more];
        $this->callOperationFromRead('PATCH', $path, ['pricingLevels' => [$level(null, 2000)]], $courses)->assertStatus(200)->assertJsonPath('pricingLevels.0.memberPrice', null);
        $this->callOperationFromRead('PATCH', $path, ['pricingLevels' => [$level(1000, 2000)]], $courses)->assertStatus(200);
        $this->events->event('Published', [$this->ground->category()], self::elsewhere(), $this->at(6), ['courseId' => $course->id]);
        $words = 'A published class of this course takes registrations. Give zero where it is free.';

        $this->callOperationFromRead('PATCH', $path, ['pricingLevels' => [$level(null, 2000)]], $courses)->assertStatus(422)->assertJsonPath('error.code', 'eventIncomplete')->assertJsonPath('error.fields', ['pricingLevels.0.memberPrice' => $words]);
        $both = $this->callOperationFromRead('PATCH', $path, ['pricingLevels' => [$level(null, null)], 'name' => 'Not saved'], $courses)->assertStatus(422)->assertJsonPath('error.code', 'eventIncomplete');
        $this->assertSame(['pricingLevels.0.memberPrice', 'pricingLevels.0.nonmemberPrice'], array_keys((array) $both->json('error.fields')));
        $added = $this->callOperationFromRead('PATCH', $path, ['pricingLevels' => [$level(1000, 2000, ['name' => 'Regular']), ['name' => 'Kit', 'memberPrice' => ['amount' => 0, 'currency' => $currency]]]], $courses)->assertStatus(422);
        $this->assertSame(['pricingLevels.1.nonmemberPrice'], array_keys((array) $added->json('error.fields')), 'A level added holds to the same rule.');
        $this->callOperation('GET', $path, headers: $courses)->assertStatus(200)->assertJsonPath('pricingLevels.0.memberPrice.amount', 1000)->assertJsonPath('pricingLevels.0.nonmemberPrice.amount', 2000)->assertJsonPath('name', $course->name);
        $this->callOperationFromRead('PATCH', $path, ['pricingLevels' => [$level(0, 0)]], $courses)->assertStatus(200);
        $this->callOperationFromRead('PATCH', $path, ['pricingLevels' => [$level(0, null)], 'whoCanCome' => ['audience' => 'members', 'ageLines' => []]], $courses)->assertStatus(200)->assertJsonPath('pricingLevels.0.nonmemberPrice', null);
        $this->assertNull($this->ownPrices($draft));

        $this->travelTo($this->at(7));
        [, $courses] = $this->signedIn([Permission::EventsCourseCreate, Permission::EventsCourseDelete, Permission::EventsCourseEdit, Permission::EventsCourseInstructorCreate, Permission::EventsCourseInstructorDelete, Permission::EventsCourseView]);
        $this->callOperationFromRead('PATCH', $path, ['pricingLevels' => [$level(null, null)]], $courses)->assertStatus(200)->assertJsonPath('pricingLevels.0.memberPrice', null);
    }

    public function test_publishing_a_class_whose_course_has_no_price_says_to_set_it_on_the_course(): void
    {
        [, $as] = $this->admin();
        $course = $this->courseOf(0, 0, null);
        $this->ground->changeCourse($course, 'No price yet.', null, 4);
        $class = $this->events->event('A class', [$this->ground->category()], self::elsewhere(), $this->at(5), ['courseId' => $course->id], publish: false, instructors: [$this->people->person()]);

        $this->callOperationFromRead('POST', '/api/v1/events/'.$class->public_id.'/publish', null, $as)->assertStatus(422)->assertJsonPath('error.code', 'eventIncomplete')
            ->assertJsonPath('error.fields', ['pricingLevels.0.memberPrice' => 'People register here, so it needs a member\'s price, zero where it is free. Set it on the course.']);
    }

    /**
     * An event's own first pricing level offered, its member's price, nonmember's price and materials fee in
     * minor units; null where it offers none of its own, as a class.
     *
     * @param  Event  $event  The event.
     * @return ?list<?int>
     */
    private function ownPrices(Event $event): ?array
    {
        $level = $this->stored(PricingLevel::class)->where('event_id', $event->id)->whereNull('retired_at')->orderBy('position')->first();

        return $level === null ? null : [$level->member_price_amount, $level->nonmember_price_amount, $level->materials_fee_amount];
    }

    /**
     * A course of the prices given, two hours long with ten seats.
     *
     * @param  int  $member  The member's price.
     * @param  ?int  $nonmember  The nonmember's price; null for none.
     * @param  ?int  $fee  The materials fee; null for none.
     * @param  EventAudience  $audience  Who it is for.
     */
    private function courseOf(int $member, ?int $nonmember, ?int $fee, EventAudience $audience = EventAudience::Everyone): CourseDetails
    {
        $course = $this->app->make(CourseFixture::class)->course(new NewCourse('Course '.$this->unknownId()->value, 'Its text.', [new PricingLevelInput(null, null, null, $this->money($member), $nonmember === null ? null : $this->money($nonmember), $fee === null ? null : $this->money($fee), null)], 7200, 10, [['fromAge' => 0, 'line' => AgeLine::Alone]], $audience));

        return $this->app->make(Courses::class)->find($course->public_id) ?? throw new \LogicException('The course is not on record.');
    }
}
