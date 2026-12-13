<?php

declare(strict_types=1);

namespace Tests\Feature\Events;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Enums\Events\EventAudience;
use App\Enums\Events\EventPriceFor;
use App\Enums\Events\EventRegistration;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Services\Events\EventAudiences;
use App\Support\Api\Caller;
use App\Support\Events\EventsSettings;
use App\Support\Events\SeatsTaken;
use App\Support\People\PostalAddress;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Database\Fixtures\AreaFixture;
use Database\Fixtures\CallerFixture;
use Database\Fixtures\EventFixture;
use PHPUnit\Framework\Attributes\Group;

/**
 * The calendar as anyone reads it (docs/design.md EVT-2, EVT-6, EVT-12, EVT-26, EVT-28, EVT-29, SEC-62;
 * decisions 3, 11 to 15 and 25 of the plan): a visitor sees on today's mix the open nights and the classes
 * for everyone and nothing for members and nothing private; a member, in good standing or in grace, sees
 * the events for members too, and pays the member's price; a draft and a private event are on no calendar,
 * and refused by their ids but to a caller who reads every event; an event for members is answered to anyone else in the short form, its title,
 * audience and meetings alone, kept by a filter of the span and left out by a filter on what that form
 * does not give, and by its id with the words that say who it is for; a key alone and a link's token for an address are
 * visitors, and a personal token sees what its person sees. The span is of the organization's days, an event is listed once in the order of its first
 * meeting in the span, and pages neither repeat nor skip one. Seats left are the limit less what the
 * registry of seats taken sums. The list is searched by the event's name, case ignored, together with its
 * filters, and finds no event the caller may not see.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class CalendarTest extends EventsTestCase
{
    public function test_on_todays_mix_a_visitor_sees_the_open_nights_and_the_classes_for_everyone_and_nothing_for_members_or_private(): void
    {
        $category = $this->ground->category();
        $mix = $this->events->todaysMix($this->ground->area(), $this->ground->area('Area two'), $category, $this->ground->membersCourse($this->money(0), seats: 4), $this->ground->twoPriceCourse($this->money(1500), $this->money(3000), $this->money(500)), $this->at(0, 0));

        $listed = $this->listed($this->span($category->id));

        $public = [...array_map(static fn (Event $event): string => $event->public_id, $mix['openNights']), $mix['twoPriceClass']->public_id, ...array_map(static fn (Event $event): string => $event->public_id, $mix['meetups']), $mix['onlineClass']->public_id];
        $this->assertEqualsCanonicalizing($public, $listed);
        foreach ([$mix['membersClass'], $mix['membersSocial'], $mix['privateBooking'], ...$mix['workDays']] as $hidden) {
            $this->assertNotContains($hidden->public_id, $listed);
        }
        $justCome = $this->listed($this->span($category->id).'&registration=none');
        $this->assertEqualsCanonicalizing([...array_map(static fn (Event $event): string => $event->public_id, $mix['openNights']), ...array_map(static fn (Event $event): string => $event->public_id, $mix['meetups'])], $justCome);
        $this->assertEqualsCanonicalizing($justCome, $this->listed($this->span($category->id).'&free=true'));
        $this->assertEqualsCanonicalizing([$mix['twoPriceClass']->public_id, $mix['onlineClass']->public_id], $this->listed($this->span($category->id).'&type=class'));
        $priced = $this->callOperation('GET', '/api/v1/events/'.$mix['twoPriceClass']->public_id)->assertStatus(200);
        $priced->assertJsonPath('priceFor', 'nonmember')->assertJsonPath('pricingLevels.0.memberPrice.amount', 1500)->assertJsonPath('pricingLevels.0.nonmemberPrice.amount', 3000)->assertJsonPath('pricingLevels.0.materialsFee.amount', 500);
        $this->callOperation('GET', '/api/v1/events/'.$mix['openNights'][0]->public_id)->assertStatus(200)->assertJsonPath('registration', 'none')->assertJsonPath('seats.status', 'notNeeded');
    }

    public function test_a_member_in_good_standing_or_in_grace_sees_the_events_for_members_and_pays_the_members_price(): void
    {
        $area = $this->ground->area();
        $category = $this->ground->category();
        $course = $this->ground->membersCourse($this->money(1000), seats: 4);
        $class = $this->events->membersClass($area, $category, $course, $this->at(3));
        [, $good] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding());
        [, $grace] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGrace());

        foreach ([$good, $grace] as $member) {
            $this->assertContains($class->public_id, $this->listed($this->span($category->id), $member));
            $read = $this->callOperation('GET', '/api/v1/events/'.$class->public_id, headers: $member)->assertStatus(200);
            $read->assertJsonPath('priceFor', EventPriceFor::Member->value)->assertJsonPath('whoCanCome.audience', 'members')->assertJsonPath('pricingLevels.0.memberPrice.amount', 1000)->assertJsonPath('seats', ['limit' => 4, 'left' => 4, 'status' => 'many', 'waitlistOpen' => false, 'reservedForWaitlistUntil' => null]);
            $this->assertSame('no-store', $read->headers->get('Cache-Control'), 'A signed-in caller\'s answer is not stored along the way.');
        }
    }

    #[Group('slow')]
    public function test_an_event_for_members_is_answered_to_anyone_else_by_its_title_audience_and_meetings_alone_and_by_its_id_with_who_it_is_for(): void
    {
        $area = $this->ground->area();
        $category = $this->ground->category();
        $social = $this->events->membersSocial($area, $category, $this->at(3));
        [, $lapsed] = $this->memberSignedIn(fn (): Membership => $this->fixture->lapsed());
        [, $nobody] = $this->signedIn();
        $days = $this->span($category->id);
        $span = substr($days, 0, (int) strpos($days, '&categoryId='));

        foreach ([[], $lapsed, $nobody, $this->key(Permission::EventsCourseView)] as $visitor) {
            $listed = array_values(array_filter($this->calendarItems($span, $visitor), static fn (array $item): bool => $item['id'] === $social->public_id));
            $this->assertCount(1, $listed, 'The span of days alone keeps it.');
            $this->assertSame(['id', 'etag', 'title', 'whoCanCome', 'meetings', 'whole', 'over'], array_keys($listed[0]));
            $this->assertSame([$social->title, 'members', false], [$listed[0]['title'], $listed[0]['whoCanCome']['audience'], $listed[0]['whole']]);
            $this->assertSame(['id', 'etag', 'startsAt', 'endsAt', 'day'], array_keys($listed[0]['meetings'][0]));
            $this->assertContains($social->public_id, $this->listed($span.'&coming=true', $visitor), 'Whether it is still to come is seen, so that filter keeps it.');
            $this->assertSame([], $this->listed($days, $visitor), 'Its category is not seen, so a filter by category leaves it out.');
            foreach (['&free=true', '&type=generalEvent', '&registration=none'] as $unseen) {
                $this->assertNotContains($social->public_id, $this->listed($span.$unseen, $visitor), 'A filter on what is not seen leaves it out: '.$unseen);
            }

            $read = $this->callOperation('GET', '/api/v1/events/'.$social->public_id, headers: $visitor)->assertStatus(200);
            $this->assertSame(['id', 'etag', 'title', 'whoCanCome', 'meetings', 'whole', 'forWhom', 'over'], array_keys((array) $read->json()));
            $this->assertSame('This is for members.', $read->json('forWhom'));
        }
        [, $member] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding());
        $whole = $this->callOperation('GET', '/api/v1/events/'.$social->public_id, headers: $member)->assertStatus(200);
        $whole->assertJsonPath('whole', true)->assertJsonPath('priceFor', 'member')->assertJsonMissingPath('forWhom');
        $this->assertContains($social->public_id, $this->listed($days, $member), 'A member is filtered on all of it.');
    }

    public function test_an_instructor_outside_the_audience_is_answered_the_class_they_teach_whole_and_nobody_else_gains(): void
    {
        $area = $this->app->make(AreaFixture::class)->area('Area with address', address: new PostalAddress(['1 Sample Street'], 'Sample City', 'Sample Region', '00000', 'US'));
        $category = $this->ground->category();
        $course = $this->ground->membersCourse($this->money(1000), seats: 4);
        $teacher = $this->people->withSignIn();
        $class = $this->events->event('Members class', [$category], EventFixture::area($area), $this->at(3), ['courseId' => $course->id, 'audience' => EventAudience::Members], instructors: [$teacher]);
        [, $teaching] = $this->signedIn(person: $teacher);
        [, $outsider] = $this->signedIn();

        foreach (['the read' => $this->callOperation('GET', '/api/v1/events/'.$class->public_id, headers: $teaching)->assertStatus(200)->json(), 'the list' => $this->listedWhole($class, $teaching)] as $where => $answer) {
            $this->assertTrue($answer['whole'], $where.': the instructor is answered the class whole.');
            $this->assertSame('1 Sample Street', $answer['place']['address']['lines'][0] ?? null, $where.': with its place.');
        }
        $this->callOperation('GET', '/api/v1/events/'.$class->public_id, headers: $outsider)->assertStatus(200)->assertJsonPath('whole', false)->assertJsonPath('place', null);
    }

    public function test_a_visitors_list_kept_to_a_course_gives_its_class_for_members_short_with_its_course(): void
    {
        $category = $this->ground->category();
        $course = $this->ground->membersCourse($this->money(1000), seats: 4);
        $class = $this->events->event('Members class', [$category], self::elsewhere(), $this->at(3), ['courseId' => $course->id, 'audience' => EventAudience::Members]);
        $days = $this->span($category->id);
        $span = substr($days, 0, (int) strpos($days, '&categoryId='));

        $listed = array_values(array_filter($this->calendarItems($span.'&courseId='.$course->id), static fn (array $item): bool => $item['id'] === $class->public_id));
        $this->assertCount(1, $listed, 'A course is read by anyone, so a filter by it keeps the class.');
        $this->assertSame(['id', 'etag', 'title', 'whoCanCome', 'meetings', 'whole', 'course', 'over'], array_keys($listed[0]));
        $this->assertSame([false, $course->id, $course->name], [$listed[0]['whole'], $listed[0]['course']['id'], $listed[0]['course']['name']]);
        $this->assertNotContains($class->public_id, $this->listed($span.'&courseId='.$course->id.'&type=class'), 'A filter by type still leaves it out.');
    }

    public function test_an_event_for_members_canceled_is_marked_canceled_in_its_short_form(): void
    {
        $category = $this->ground->category();
        $social = $this->events->membersSocial($this->ground->area(), $category, $this->at(3));
        [, $admin] = $this->admin();
        $this->callOperationFromRead('POST', '/api/v1/events/'.$social->public_id.'/cancel', ['reason' => 'The room is flooded.'], $admin)->assertStatus(200);

        $read = $this->callOperation('GET', '/api/v1/events/'.$social->public_id)->assertStatus(200);

        $read->assertJsonPath('whole', false)->assertJsonPath('cancellation.reason', 'The room is flooded.');
        $this->assertSame(['id', 'etag', 'title', 'whoCanCome', 'meetings', 'whole', 'cancellation', 'forWhom', 'over'], array_keys((array) $read->json()));
    }

    public function test_the_short_form_says_whether_an_event_is_over_and_when_it_moved_and_nothing_of_where_it_is_held_or_why_it_moved(): void
    {
        $area = $this->app->make(AreaFixture::class)->area('Area with address', address: new PostalAddress(['1 Sample Street'], 'Sample City', 'Sample Region', '00000', 'US'));
        $category = $this->ground->category();
        $social = $this->events->membersSocial($area, $category, $this->at(3));
        $away = $this->events->event('Members away', [$category], self::elsewhere(), $this->at(3), ['audience' => EventAudience::Members, 'registration' => EventRegistration::None]);
        $open = $this->events->event('Open night', [$category], EventFixture::area($area), $this->at(6), ['registration' => EventRegistration::None]);
        [, $admin] = $this->admin();
        foreach ([4 => $social, 7 => $open] as $day => $event) {
            $meeting = $this->stored(EventMeeting::class)->where('event_id', $event->id)->sole();
            $later = ['meetings' => [['id' => $meeting->public_id, 'startsAt' => self::iso($this->at($day)), 'endsAt' => self::iso($this->at($day, 20)), 'areas' => [['areaId' => $area->id]]]], 'place' => ['type' => 'area'], 'reason' => 'The room is being painted.'];
            $this->callOperationFromRead('PUT', '/api/v1/events/'.$event->public_id.'/meetings', $later, $admin)->assertStatus(200);
        }
        [, $member] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding());
        [, $outsider] = $this->signedIn();

        foreach (['visitor' => [], 'member outside the audience' => $outsider, 'member' => $member, 'admin' => $admin] as $who => $headers) {
            $whole = $who === 'member' || $who === 'admin';
            $read = $this->callOperation('GET', '/api/v1/events/'.$social->public_id, headers: $headers)->assertStatus(200);
            $read->assertJsonPath('whole', $whole)->assertJsonPath('over', false);
            $this->assertNotNull($read->json('move.movedAt'), $who.': when it moved is given to every caller.');
            $this->assertSame($whole ? $area->id : null, $read->json('place.area.id'), $who.': the area only with the whole answer.');
            $this->assertSame($whole ? '1 Sample Street' : null, $read->json('place.address.lines.0'), $who.': the address only with the whole answer.');
            $this->assertSame($whole ? 'The room is being painted.' : null, $read->json('move.reason'), $who.': the reason only with the whole answer.');
            $listed = $this->listedWhole($social, $headers);
            $this->assertSame($whole ? $area->id : null, $listed['place']['area']['id'] ?? null, $who.': the list gives the area only with the whole answer.');
            $elsewhere = $this->callOperation('GET', '/api/v1/events/'.$away->public_id, headers: $headers)->assertStatus(200);
            $this->assertSame($whole ? 'elsewhere' : null, $elsewhere->json('place.type'), $who.': a place elsewhere only with the whole answer.');
            $this->assertSame($whole ? 'The parking lot' : null, $elsewhere->json('place.words'), $who.': the words only with the whole answer.');
            $public = $this->callOperation('GET', '/api/v1/events/'.$open->public_id, headers: $headers)->assertStatus(200);
            $public->assertJsonPath('whole', true)->assertJsonPath('place.address.lines.0', '1 Sample Street')->assertJsonPath('move.reason', 'The room is being painted.');
        }
        $this->assertNull($this->callOperation('GET', '/api/v1/events/'.$social->public_id)->json('seats'), 'Nothing else is given.');
        $this->travelTo($this->at(5));
        $this->callOperation('GET', '/api/v1/events/'.$social->public_id)->assertStatus(200)->assertJsonPath('whole', false)->assertJsonPath('over', true);
    }

    public function test_a_draft_and_a_private_event_are_on_no_calendar_and_refused_by_their_ids_but_to_a_caller_who_reads_every_event(): void
    {
        $area = $this->ground->area();
        $category = $this->ground->category();
        $draft = $this->events->event('Draft', [$category], EventFixture::area($area), $this->at(2), ['registration' => EventRegistration::None], publish: false);
        $private = $this->events->privateBooking($area, $category, $this->at(3));
        [, $member] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding());
        $key = $this->key();

        foreach ([[], $member, $key] as $caller) {
            $this->assertSame([], $this->listed($this->span($category->id), $caller));
            foreach ([$draft, $private] as $hidden) {
                $this->callOperation('GET', '/api/v1/events/'.$hidden->public_id, headers: $caller)->assertStatus($caller === $key ? 200 : 403);
            }
        }
        $this->assertSame([], $this->eventHooks(), 'A private event and a draft announce nothing.');
        [, $admin] = $this->admin();
        $this->callOperationFromRead('POST', '/api/v1/events/'.$private->public_id.'/publish', null, $admin)->assertStatus(422)->assertJsonPath('error.code', 'privateNotPublished');
    }

    public function test_the_list_is_searched_by_the_events_name_in_any_case_with_its_filters_and_finds_nothing_the_caller_may_not_see(): void
    {
        $area = $this->ground->area();
        $category = $this->ground->category();
        $course = $this->ground->twoPriceCourse($this->money(1500), $this->money(3000), $this->money(500));
        $laser = $this->events->event('Laser night', [$category], EventFixture::area($area), $this->at(2), ['registration' => EventRegistration::None]);
        $class = $this->events->twoPriceClass($area, $category, $course, $this->at(3));
        $this->events->event('Open night', [$category], EventFixture::area($area), $this->at(4), ['registration' => EventRegistration::None]);
        $draft = $this->events->event('Laser night draft', [$category], EventFixture::area($area), $this->at(5), ['registration' => EventRegistration::None], publish: false);
        [, $admin] = $this->admin();
        $span = $this->span($category->id);

        foreach ([[], $admin] as $caller) {
            $this->assertSame([$laser->public_id], $this->listed($span.'&search=LASER&type=generalEvent', $caller), 'A word of the name in another case, with a filter.');
            $this->assertSame([$class->public_id], $this->listed($span.'&search=TAKE+Class&type=class', $caller), 'A class is found by its course\'s name.');
            $this->assertSame([], $this->listed($span.'&search=laser&type=class', $caller), 'The search narrows what the filters keep.');
        }
        $this->assertSame([$laser->public_id], $this->listed($span.'&search=laser&state=draft,published'), 'A draft is not found by its name by a visitor.');
        $this->assertSame([$laser->public_id, $draft->public_id], $this->listed($span.'&search=laser&state=draft,published', $admin), 'A caller who reads every event finds it.');
    }

    public function test_a_key_alone_and_a_links_token_for_an_address_are_visitors_and_only_a_member_pays_the_members_price(): void
    {
        $audiences = $this->app->make(EventAudiences::class);
        $link = new Caller(CredentialType::Link, null, $this->unknownId(), [TokenScope::SubscriptionsLink]);
        $key = new Caller(CredentialType::IntegrationKey, integrationKeyId: $this->unknownId());
        $member = $this->app->make(CallerFixture::class)->caller($this->stored(Person::class)->whereKey($this->fixture->inGoodStanding()->person_id)->firstOrFail());

        foreach ([$link, $key, Caller::nobody()] as $visitor) {
            $viewer = $audiences->viewerOf($visitor);
            $this->assertFalse($viewer->isMember());
            $this->assertSame(EventPriceFor::Nonmember, $viewer->priceFor());
            $this->assertSame('This is for members.', $viewer->excluded?->message);
        }
        $this->assertSame(EventPriceFor::Member, $audiences->viewerOf($member)->priceFor());
    }

    public function test_with_nothing_registered_seats_left_are_the_limit_and_a_counter_lowers_them_never_below_none(): void
    {
        $area = $this->ground->area();
        $category = $this->ground->category();
        $course = $this->ground->twoPriceCourse($this->money(100), $this->money(200), $this->money(0));
        $class = $this->events->twoPriceClass($area, $category, $course, $this->at(3));
        $path = '/api/v1/events/'.$class->public_id;

        $this->callOperation('GET', $path)->assertStatus(200)->assertJsonPath('seats', ['limit' => 12, 'left' => 12, 'status' => 'many', 'waitlistOpen' => false, 'reservedForWaitlistUntil' => null]);
        $taken = 9;
        $this->app->make(SeatsTaken::class)->add('sample', static function (array $keys) use (&$taken, $class): array {
            return in_array($class->id, $keys, true) ? [$class->id => $taken] : [];
        }, 0);
        $this->callOperation('GET', $path)->assertStatus(200)->assertJsonPath('seats', ['limit' => 12, 'left' => 3, 'status' => 'few', 'waitlistOpen' => false, 'reservedForWaitlistUntil' => null]);
        $taken = 8;
        $this->callOperation('GET', $path)->assertStatus(200)->assertJsonPath('seats.status', 'many');
        $this->settings->set(EventsSettings::FEW_SEATS, 4);
        $this->callOperation('GET', $path)->assertStatus(200)->assertJsonPath('seats.status', 'few');
        $taken = 40;
        $this->callOperation('GET', $path)->assertStatus(200)->assertJsonPath('seats', ['limit' => 12, 'left' => 0, 'status' => 'full', 'waitlistOpen' => true, 'reservedForWaitlistUntil' => null]);
        $taken = -5;
        $this->callOperation('GET', $path)->assertStatus(200)->assertJsonPath('seats.left', 12);
    }

    public function test_a_meeting_late_in_the_evening_where_the_organization_is_is_listed_on_that_evenings_day(): void
    {
        $this->settings->set(SystemSettings::ORGANIZATION_TIME_ZONE, 'America/New_York');
        $category = $this->ground->category();
        $day = CarbonImmutable::now('America/New_York')->addDays(10);
        $late = $day->setTime(23, 30)->utc()->toDateTimeImmutable();
        $event = $this->events->event('Late', [$category], self::elsewhere(), $late, ['registration' => EventRegistration::None], 60);
        $this->assertNotSame($day->format('Y-m-d'), $late->format('Y-m-d'), 'In UTC it is already the next day.');
        $on = static fn (string $date): string => 'from='.$date.'&until='.$date.'&categoryId='.$category->id;

        $this->assertSame([$event->public_id], $this->listed($on($day->format('Y-m-d'))));
        $this->assertSame([], $this->listed($on($day->addDay()->format('Y-m-d'))));
        $this->callOperation('GET', '/api/v1/events/'.$event->public_id)->assertJsonPath('meetings.0.day', $day->format('Y-m-d'));
    }

    public function test_a_series_is_listed_once_and_two_pages_neither_repeat_nor_skip_an_event(): void
    {
        $category = $this->ground->category();
        $series = $this->events->event('Four evenings', [$category], self::elsewhere(), $this->at(1), ['registration' => EventRegistration::None], 120, 4);
        $made = [$series->public_id];
        foreach ([2, 3, 4, 5] as $day) {
            $made[] = $this->events->event('Evening '.$day, [$category], self::elsewhere(), $this->at($day, 12), ['registration' => EventRegistration::None])->public_id;
        }

        $first = $this->callOperation('GET', '/api/v1/events?'.$this->span($category->id).'&limit=2')->assertStatus(200);
        $this->assertCount(2, (array) $first->json('items'));
        $this->assertCount(4, (array) $first->json('items.0.meetings'));

        $this->assertSame($made, $this->listed($this->span($category->id).'&limit=2'));
        $this->assertSame($made, $this->listed($this->span($category->id)));
    }

    public function test_a_canceled_event_is_listed_marked_until_it_is_over(): void
    {
        $category = $this->ground->category();
        $event = $this->events->event('Canceled', [$category], self::elsewhere(), $this->at(1), ['registration' => EventRegistration::None]);
        [, $as] = $this->admin();
        $this->callOperationFromRead('POST', '/api/v1/events/'.$event->public_id.'/cancel', ['reason' => 'Snow.'], $as)->assertStatus(200);

        $listed = $this->callOperation('GET', '/api/v1/events?'.$this->span($category->id))->assertStatus(200);
        $listed->assertJsonPath('items.0.cancellation.reason', 'Snow.');
        $this->travelTo($this->at(2));

        $this->assertSame([], $this->listed($this->span($category->id, -3, 3)));
    }

    public function test_asked_for_what_is_coming_the_list_leaves_out_what_is_over_and_keeps_a_series_still_under_way(): void
    {
        // The day's events are made before the first of them starts and read at noon, both moments of the
        // test's own clock, whatever the hour the run happens at.
        $this->travelTo($this->at(0, 5));
        $category = $this->ground->category();
        $morning = $this->events->event('This morning', [$category], self::elsewhere(), $this->at(0, 8), ['registration' => EventRegistration::None], minutes: 120);
        $evening = $this->events->event('This evening', [$category], self::elsewhere(), $this->at(0, 20), ['registration' => EventRegistration::None], minutes: 60);
        $series = $this->events->event('A series', [$category], self::elsewhere(), $this->at(0, 6), ['registration' => EventRegistration::None], minutes: 60, meetings: 2);
        $this->travelTo($this->at(0, 12));

        $today = $this->span($category->id, 0, 30);
        $this->assertEqualsCanonicalizing([$morning->public_id, $evening->public_id, $series->public_id], $this->listed($today), 'A month or a week shows the whole of its days.');
        $this->assertEqualsCanonicalizing([$evening->public_id, $series->public_id], $this->listed($today.'&coming=true'), 'What is over is not coming.');
        $this->assertEqualsCanonicalizing([$morning->public_id, $evening->public_id, $series->public_id], $this->listed($today.'&coming=false'));
        $this->travelBack();
    }

    public function test_a_span_that_ends_before_it_starts_or_lasts_past_92_days_is_refused_and_one_open_on_a_side_is_not(): void
    {
        $today = CarbonImmutable::now()->utc();

        $this->callOperation('GET', '/api/v1/events?from='.$today->format('Y-m-d').'&until='.$today->subDay()->format('Y-m-d'))->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['until']]]);
        $this->callOperation('GET', '/api/v1/events?from='.$today->format('Y-m-d').'&until='.$today->addDays(93)->format('Y-m-d'))->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['until']]]);
        $this->callOperation('GET', '/api/v1/events?from='.$today->format('Y-m-d').'&until='.$today->addDays(92)->format('Y-m-d').'&categoryId='.$this->unknownId()->value)->assertStatus(200)->assertJsonPath('items', []);
        // Either end left out, the span is open on that side.
        $this->callOperation('GET', '/api/v1/events?from='.$today->format('Y-m-d').'&categoryId='.$this->unknownId()->value)->assertStatus(200)->assertJsonPath('items', []);
        $this->callOperation('GET', '/api/v1/events?from='.$today->format('Y-m-d').'&until='.$today->format('Y-m-d').'&ownOnly=true')->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['ownOnly']]]);
    }

    public function test_the_public_answers_hold_no_field_of_a_person_but_who_teaches_and_no_online_link(): void
    {
        $contract = json_decode((string) file_get_contents(base_path('../api/openapi.json')), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($contract);
        $names = [];
        // What an event is to the caller signed in holds their own place on its waitlist and their own
        // registration, their records alone and never given to anyone else; who teaches an event is named to
        // everyone who reads it whole (EVT-11), by their id and name alone; the public fields are the rest.
        $seen = ['waitlistEntry' => true, 'calendarInstructor' => true, 'registration' => true];
        $walk = static function (array $schema) use (&$walk, &$names, &$seen, $contract): void {
            foreach ($schema as $key => $value) {
                if ($key === '$ref' && is_string($value) && str_starts_with($value, '#/components/schemas/')) {
                    $name = substr($value, strlen('#/components/schemas/'));
                    if (! isset($seen[$name])) {
                        $seen[$name] = true;
                        $walk((array) $contract['components']['schemas'][$name]);
                    }
                } elseif ($key === 'properties' && is_array($value)) {
                    // A field shown with a permission is given to its holders alone, as the tests of who reads
                    // what hold: the facts that manage an event, its online link among them, are such fields.
                    $given = array_filter($value, static fn (mixed $field): bool => ! is_array($field) || ! isset($field['x-shownWith']));
                    $names = [...$names, ...array_keys($given)];
                    $walk($given);
                } elseif (is_array($value)) {
                    $walk($value);
                }
            }
        };
        foreach (['/api/v1/events', '/api/v1/events/{eventId}'] as $path) {
            $walk((array) $contract['paths'][$path]['get']['responses']['200']['content']);
        }

        $this->assertContains('priceFor', $names);
        $this->assertContains('instructors', $names);
        // A course's document that is a link names its address, `linkUrl`: a document's fact, given to whoever may read it.
        // An event's own `links`, and whether the caller may set them, are given only to its people, never to the public (EVT-11): EventLinksReadersTest holds that.
        // What an event is to the caller signed in names the other people they may register, `yours.others` and each one's `person` (EVT-3): never given to the public.
        // The caller's own registration names the registrations of theirs linked to it, `linked` and each one's `link` (CERT-5): never given to the public.
        foreach (array_diff($names, ['instructors', 'linkUrl', 'links', 'maySetLinks', 'person', 'linked', 'link']) as $name) {
            $this->assertDoesNotMatchRegularExpression('/person|people|online|link|email|instructor/i', (string) $name);
        }
    }

    /**
     * A key made through the operation by an admin who may give it what it is given, which reads every
     * event as an admin does: it reads a draft and a private event by their ids, and pays as a visitor,
     * since a key alone is never asked about the audience. A key given another permission is a visitor.
     *
     * @param  Permission  $permission  What it is given: reading every event, or another permission for a key that is a visitor to the calendar.
     * @return array<string, string> The header that names it.
     */
    private function key(Permission $permission = Permission::EventsEventView): array
    {
        [, $admin] = $this->signedIn([Permission::SystemIntegrationKeyCreate, $permission]);
        $key = $this->callOperationFromRead('POST', '/api/v1/integrationKeys', [
            'name' => 'Key '.$this->ids->next()->value,
            'expiresAt' => CarbonImmutable::now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z'),
            'permissions' => [$permission->value],
        ], $admin)->assertStatus(201)->json('key');

        return ['MH-Integration-Key' => (string) $key];
    }

    /**
     * One event as the calendar's list answers it to a caller, every page followed until it is found.
     *
     * @param  Event  $event  The event, which the list holds in the days around now.
     * @param  array<string, string>  $headers  Headers to send.
     * @return array<string, mixed>
     */
    private function listedWhole(Event $event, array $headers): array
    {
        $today = CarbonImmutable::now()->utc();
        $query = 'from='.$today->subDay()->format('Y-m-d').'&until='.$today->addDays(10)->format('Y-m-d');
        $cursor = null;
        do {
            $response = $this->callOperation('GET', '/api/v1/events?'.$query.($cursor === null ? '' : '&cursor='.$cursor), headers: $headers)->assertStatus(200);
            foreach ((array) $response->json('items') as $item) {
                if ($item['id'] === $event->public_id) {
                    return $item;
                }
            }
            $cursor = $response->json('nextCursor');
        } while (is_string($cursor));
        $this->fail('The list does not hold the event.');
    }
}
