<?php

declare(strict_types=1);

namespace Tests\Feature\Events;

use App\Contracts\HookAnnouncer;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Events\EventAudience;
use App\Enums\Events\EventRegistration;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Services\Events\EventRepository;
use App\Services\Hooks\OutboxHookAnnouncer;
use Database\Fixtures\EventFixture;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;

/**
 * The admins' operations on events (docs/design.md EVT-1, EVT-5, EVT-8, EVT-12, EVT-15, EVT-26, EVT-28,
 * EVT-29): an event is made a draft or a private event, filled from a previous event or its course, its
 * facts kept consistent with how a person comes; it is published once it is whole, moved and canceled
 * with a reason, and never made private once published; each answered as it declares, refusing a field it
 * does not declare and an id it does not know, never stored along the way; and the three hooks are
 * announced for a published event alone, once each, and never by a change rolled back.
 */
final class EventOperationsTest extends EventsTestCase
{
    public function test_an_event_is_made_a_draft_under_the_admin_audited_and_answered_as_declared(): void
    {
        [$admin, $as] = $this->admin();
        $area = $this->ground->area();
        $category = $this->ground->category();

        $response = $this->callOperationFromRead('POST', '/api/v1/events', [
            'title' => 'Sample event',
            'categoryIds' => [$category->id],
            'pricingLevels' => [['memberPrice' => ['amount' => 500, 'currency' => $this->money(0)->currency], 'nonmemberPrice' => ['amount' => 1500, 'currency' => $this->money(0)->currency]]],
            'place' => ['type' => 'area'],
            'meetings' => [['startsAt' => self::iso($this->at(3)), 'endsAt' => self::iso($this->at(3, 20)), 'areas' => [['areaId' => $area->id]]]],
        ], [...$as, 'Idempotency-Key' => 'event-'.$this->unknownId()->value]);

        $response->assertStatus(201);
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame(['id', 'etag', 'title', 'whoCanCome', 'meetings', 'whole', 'description', 'descriptionText', 'type', 'categories', 'place', 'registration', 'seats', 'pricingLevels', 'priceFor', 'lowestPrice', 'severalPricingLevels', 'checkoutUse', 'savesMethod', 'asks', 'agreementsAsked', 'agreements', 'dateOfBirthAsked', 'over', 'started', 'terms', 'yours', 'guestLimit', 'requiredCertifications', 'grantedCertifications', 'waitlistMode', 'instructors', 'registeredCount', 'registeredGuestCount', 'rosterType', 'links', 'inRun', 'state', 'private', 'onlineLink', 'lengthSeconds', 'recordedAt', 'createdAt', 'publishedAt', 'firstOfRunId', 'runEndsOn', 'recurrence', 'access', 'waitlistModeOwn', 'instructorsNotCertified', 'mayTakeAttendance', 'maySubmitAttendance', 'listings', 'ranges', 'pricingLevelChangeAllowed', 'registrationClosesHoursBefore', 'cancelHoursBefore', 'cancellationFeePercent', 'itemIds', 'keepsMaterialsFee'], array_keys((array) $response->json()));
        $response->assertJsonPath('state', 'draft')->assertJsonPath('private', false)->assertJsonPath('type', 'generalEvent')->assertJsonPath('whoCanCome.audience', 'everyone')
            ->assertJsonPath('place.area.name', $area->name)->assertJsonPath('categories.0.name', $category->name)
            ->assertJsonPath('pricingLevels.0.memberPrice.amount', 500)->assertJsonPath('pricingLevels.0.nonmemberPrice.amount', 1500)->assertJsonPath('agreementsAsked', true)
            ->assertJsonPath('seats.status', 'noLimit')->assertJsonPath('meetings.0.day', $this->at(3)->format('Y-m-d'));
        $id = (string) $response->json('id');
        $entry = DB::table('audit_entries')->where('record_type', 'event')->where('record_public_id', $id)->sole();
        $this->assertSame(['created', $admin->public_id, 'createEvent'], [$entry->action, $entry->actor_person_id, $entry->operation_id]);
        $this->assertSame([], $this->eventHooks());
    }

    public function test_an_event_is_made_once_under_one_idempotency_key_and_not_at_all_without_one(): void
    {
        [, $as] = $this->admin();
        $category = $this->ground->category();
        $body = ['title' => 'Once '.$this->unknownId()->value, 'categoryIds' => [$category->id]];
        $headers = [...$as, 'Idempotency-Key' => 'event-'.$this->unknownId()->value];

        $this->callOperationFromRead('POST', '/api/v1/events', $body, $as)->assertStatus(400)->assertJsonPath('error.code', 'idempotencyKeyNeeded');
        $first = $this->callOperationFromRead('POST', '/api/v1/events', $body, $headers)->assertStatus(201);
        $second = $this->callOperationFromRead('POST', '/api/v1/events', $body, $headers)->assertStatus(201);

        $this->assertSame($first->json('id'), $second->json('id'));
        $this->assertSame(1, DB::table('events')->where('title', $body['title'])->count());
    }

    public function test_an_input_the_event_does_not_take_is_refused_and_changes_nothing(): void
    {
        [, $as] = $this->admin();
        $category = $this->ground->category();
        $headers = [...$as, 'Idempotency-Key' => 'event-'.$this->unknownId()->value];
        $body = ['title' => 'Refused '.$this->unknownId()->value, 'categoryIds' => [$category->id]];
        $event = $this->events->event('Kept', [$category], null, $this->at(5), publish: false);

        $this->callOperationFromRead('POST', '/api/v1/events', [...$body, 'status' => 'published'], $headers)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['status']]]);
        $this->callOperationFromRead('POST', '/api/v1/events', [...$body, 'place' => ['type' => 'area', 'words' => 'A hall']], $headers)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['place']]]);
        $this->callOperationFromRead('POST', '/api/v1/events', [...$body, 'whoCanCome' => ['audience' => 'everyone', 'ageLines' => [['fromAge' => 0, 'line' => 'alone'], ['fromAge' => 0, 'line' => 'notAtAll']]]], $headers)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['whoCanCome.ageLines']]]);
        $this->callOperationFromRead('POST', '/api/v1/events', [...$body, 'whoCanCome' => ['audience' => 'private', 'ageLines' => []]], $headers)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['whoCanCome.audience']]]);
        $this->callOperationFromRead('POST', '/api/v1/events', [...$body, 'audience' => 'members'], $headers)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['audience']]]);
        $this->callOperationFromRead('POST', '/api/v1/events', [...$body, 'meetings' => [['startsAt' => self::iso($this->at(3)), 'endsAt' => self::iso($this->at(3))]]], $headers)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['meetings']]]);
        $this->callOperationFromRead('POST', '/api/v1/events', [...$body, 'meetings' => [['startsAt' => self::iso($this->at(3))]]], $headers)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['meetings.0.endsAt']]]);
        $this->callOperationFromRead('POST', '/api/v1/events', [...$body, 'categoryIds' => [$this->unknownId()->value]], $headers)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['categoryIds.0']]]);
        $this->callOperationFromRead('POST', '/api/v1/events', [...$body, 'whoCanCome' => ['audience' => 'everyone', 'ageLines' => [['fromAge' => 7, 'line' => 'alone']]]], $headers)->assertStatus(422)->assertJsonPath('error.code', 'ageBandUnknown')->assertJsonStructure(['error' => ['fields' => ['whoCanCome.ageLines.0.fromAge']]]);
        $this->callOperationFromRead('POST', '/api/v1/events', [...$body, 'pricingLevels' => [['memberPrice' => ['amount' => 100, 'currency' => 'ZZZ']]]], $headers)->assertStatus(422)->assertJsonPath('error.code', 'currencyRefused')->assertJsonStructure(['error' => ['fields' => ['pricingLevels.0.memberPrice']]]);
        $this->callOperationFromRead('PATCH', '/api/v1/events/'.$event->public_id, [], $as)->assertStatus(400);
        $this->callOperationFromRead('PATCH', '/api/v1/events/'.$event->public_id, ['meetings' => []], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['meetings']]]);

        $this->assertSame(0, DB::table('events')->where('title', $body['title'])->count());
        $this->assertSame('Kept', $this->fresh($event)->title);
    }

    public function test_an_unknown_event_is_not_found_and_a_caller_without_the_permission_is_refused(): void
    {
        [, $as] = $this->admin();
        [, $member] = $this->signedIn([Permission::EventsEventView, Permission::EventsEventPublisherView]);
        $category = $this->ground->category();
        $event = $this->events->event('Guarded', [$category], null, $this->at(5), publish: false);
        $unknown = $this->unknownId()->value;

        foreach ([['GET', "/api/v1/events/{$unknown}", null], ['PATCH', "/api/v1/events/{$unknown}", ['title' => 'New']], ['POST', "/api/v1/events/{$unknown}/publish", null], ['POST', "/api/v1/events/{$unknown}/cancel", ['reason' => 'Gone.']]] as [$method, $path, $body]) {
            $this->callOperationFromRead($method, $path, $body, $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        }
        $this->callOperation('GET', '/api/v1/events/'.$unknown)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('GET', '/api/v1/events/'.$event->public_id, headers: $member)->assertStatus(200);
        $this->callOperationFromRead('PATCH', '/api/v1/events/'.$event->public_id, ['title' => 'New'], $member)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperationFromRead('POST', '/api/v1/events/'.$event->public_id.'/publish', null, $member)->assertStatus(403);
        $this->callOperation('GET', '/api/v1/events/'.$event->public_id)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', Permission::EventsEventView->value);

        $this->assertSame('Guarded', $this->fresh($event)->title);
    }

    public function test_a_class_is_answered_with_its_courses_facts_and_prices_and_follows_the_course_when_it_changes(): void
    {
        [, $as] = $this->admin();
        $course = $this->ground->membersCourse($this->money(2500), seats: 4);

        $made = $this->callOperationFromRead('POST', '/api/v1/events', ['courseId' => $course->id, 'note' => 'Bring gloves.', 'meetings' => [['startsAt' => self::iso($this->at(4))]]], [...$as, 'Idempotency-Key' => 'event-'.$this->unknownId()->value])->assertStatus(201);
        $made->assertJsonPath('type', 'class')->assertJsonPath('course', ['id' => $course->id, 'name' => $course->name])->assertJsonPath('title', $course->name)
            ->assertJsonPath('description', $course->description)->assertJsonPath('note', 'Bring gloves.')->assertJsonPath('whoCanCome.audience', 'members')
            ->assertJsonPath('pricingLevels.0.memberPrice.amount', 2500)->assertJsonPath('pricingLevels.0.nonmemberPrice', null)->assertJsonPath('seats.limit', 4)
            ->assertJsonPath('lengthSeconds', 7200)->assertJsonPath('meetings.0.endsAt', self::iso($this->at(4, 20)))
            ->assertJsonPath('whoCanCome.ageLines.0.line', 'notAtAll')->assertJsonPath('whoCanCome.ageLines.1.line', 'alone');
        $this->assertContains('Ages 16 and up', array_column((array) $made->json('asks'), 'words'));
        $stored = $this->stored(Event::class)->where('public_id', (string) $made->json('id'))->sole();
        $this->assertSame([null, null, null, null], [$stored->title, $stored->description, $stored->audience, $stored->agreements_asked], 'Nothing of the course\'s facts is kept on the class.');
        $this->assertSame([null, null, null, null], [$stored->member_price_amount, $stored->nonmember_price_amount, $stored->seat_limit, $stored->length_seconds], 'Nor its prices, its length or its seats.');
        $this->ground->changeCourse($course, 'Other words.', $this->money(9900), 10);
        $this->callOperationFromRead('PATCH', '/api/v1/courses/'.$course->id, ['name' => 'Renamed course', 'whoCanCome' => ['audience' => 'everyone', 'ageLines' => []]], $as)->assertStatus(200);

        $read = $this->callOperation('GET', '/api/v1/events/'.$made->json('id'), headers: $as)->assertStatus(200);
        $read->assertJsonPath('title', 'Renamed course')->assertJsonPath('description', 'Other words.')->assertJsonPath('agreementsAsked', true)
            ->assertJsonPath('whoCanCome.audience', 'everyone')->assertJsonPath('whoCanCome.ageLines.0.line', 'alone')
            ->assertJsonPath('pricingLevels.0.memberPrice.amount', 9900)->assertJsonPath('seats.limit', 10);
    }

    public function test_a_class_is_sent_none_of_its_courses_facts_and_its_course_changes_only_before_it_is_published(): void
    {
        [, $as] = $this->admin();
        $course = $this->ground->membersCourse($this->money(0), seats: 4);
        $other = $this->ground->twoPriceCourse($this->money(1000), $this->money(2000), $this->money(0));
        $category = $this->ground->category();
        $key = fn (): array => [...$as, 'Idempotency-Key' => 'event-'.$this->unknownId()->value];
        $before = DB::table('events')->count();

        $refused = $this->callOperationFromRead('POST', '/api/v1/events', ['courseId' => $course->id, 'title' => 'Mine', 'description' => 'Text', 'categoryIds' => [$category->id], 'agreementsAsked' => false, 'whoCanCome' => ['audience' => 'everyone', 'ageLines' => []]], $key())
            ->assertStatus(422)->assertJsonPath('error.code', 'setOnTheCourse');
        $this->assertEqualsCanonicalizing(['title', 'description', 'categoryIds', 'agreementsAsked', 'whoCanCome'], array_keys((array) $refused->json('error.fields')));
        $this->assertSame($before, DB::table('events')->count());
        $draft = $this->events->membersClass($this->ground->area(), $category, $course, $this->at(5));
        $this->callOperationFromRead('PATCH', '/api/v1/events/'.$draft->public_id, ['title' => 'Mine'], $as)->assertStatus(422)->assertJsonPath('error.code', 'setOnTheCourse');
        $this->callOperationFromRead('PATCH', '/api/v1/events/'.$draft->public_id, ['courseId' => $other->id], $as)->assertStatus(422)->assertJsonPath('error.code', 'courseFixed');

        $unpublished = $this->callOperationFromRead('POST', '/api/v1/events', ['courseId' => $course->id], $key())->assertStatus(201);
        $this->callOperationFromRead('PATCH', '/api/v1/events/'.$unpublished->json('id'), ['courseId' => $other->id], $as)->assertStatus(200)
            ->assertJsonPath('course.id', $other->id)->assertJsonPath('title', $other->name)->assertJsonPath('pricingLevels.0.memberPrice.amount', 1000)->assertJsonPath('pricingLevels.0.nonmemberPrice.amount', 2000);
        $this->callOperationFromRead('PATCH', '/api/v1/events/'.$unpublished->json('id'), ['courseId' => null, 'title' => 'Now a general event', 'categoryIds' => [$category->id]], $as)->assertStatus(200)
            ->assertJsonPath('type', 'generalEvent')->assertJsonPath('title', 'Now a general event')->assertJsonPath('description', $other->description)
            ->assertJsonPath('pricingLevels.0.memberPrice.amount', 1000)->assertJsonPath('pricingLevels.0.nonmemberPrice.amount', 2000)->assertJsonPath('seats.limit', 12);
    }

    public function test_a_general_event_states_its_own_title_and_who_can_come_and_is_refused_without_a_title(): void
    {
        [, $as] = $this->admin();
        $category = $this->ground->category();
        $key = fn (): array => [...$as, 'Idempotency-Key' => 'event-'.$this->unknownId()->value];

        $this->callOperationFromRead('POST', '/api/v1/events', ['categoryIds' => [$category->id]], $key())->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['title']]]);
        $made = $this->callOperationFromRead('POST', '/api/v1/events', ['title' => 'A social', 'categoryIds' => [$category->id], 'agreementsAsked' => false, 'whoCanCome' => ['audience' => 'members', 'ageLines' => [['fromAge' => 16, 'line' => 'withGuardian']]]], $key())->assertStatus(201);

        $made->assertJsonPath('title', 'A social')->assertJsonPath('whoCanCome.audience', 'members')->assertJsonPath('whoCanCome.ageLines.1.line', 'withGuardian')
            ->assertJsonPath('agreementsAsked', false)->assertJsonMissingPath('course');
    }

    public function test_an_event_started_from_a_previous_one_takes_its_facts_and_place_but_not_its_meetings_whose_areas_are_the_place_s(): void
    {
        [, $as] = $this->admin();
        $area = $this->ground->area();
        $category = $this->ground->category();
        $course = $this->ground->twoPriceCourse($this->money(1000), $this->money(2000), $this->money(300));
        $previous = $this->events->twoPriceClass($area, $category, $course, $this->at(2));

        $this->callOperationFromRead('PATCH', '/api/v1/events/'.$previous->public_id, ['note' => 'Only this one.'], $as)->assertStatus(200);

        $made = $this->callOperationFromRead('POST', '/api/v1/events', ['fromEventId' => $previous->public_id], [...$as, 'Idempotency-Key' => 'event-'.$this->unknownId()->value])->assertStatus(201);

        $made->assertJsonPath('state', 'draft')->assertJsonPath('course.id', $course->id)->assertJsonPath('categories.0.id', $category->id)
            ->assertJsonPath('place.type', 'area')->assertJsonPath('place.area', null)->assertJsonPath('pricingLevels.0.nonmemberPrice.amount', 2000)->assertJsonPath('pricingLevels.0.materialsFee.amount', 300)
            ->assertJsonPath('seats.limit', 12)->assertJsonPath('meetings', [])->assertJsonPath('title', $course->name)->assertJsonMissingPath('note');
        $general = $this->events->event('An evening', [$category], self::elsewhere(), $this->at(3), ['audience' => EventAudience::Members, 'registration' => EventRegistration::None]);
        $this->callOperationFromRead('POST', '/api/v1/events', ['fromEventId' => $general->public_id], [...$as, 'Idempotency-Key' => 'event-'.$this->unknownId()->value])->assertStatus(201)
            ->assertJsonPath('title', 'An evening')->assertJsonPath('whoCanCome.audience', 'members')->assertJsonPath('categories.0.id', $category->id);
        $this->callOperationFromRead('POST', '/api/v1/events', ['title' => 'From nothing', 'fromEventId' => $this->unknownId()->value], [...$as, 'Idempotency-Key' => 'event-'.$this->unknownId()->value])
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['fromEventId']]]);
    }

    public function test_an_event_nobody_registers_for_is_free_with_no_seats(): void
    {
        [, $as] = $this->admin();
        $category = $this->ground->category();
        $key = fn (): array => [...$as, 'Idempotency-Key' => 'event-'.$this->unknownId()->value];

        $none = $this->callOperationFromRead('POST', '/api/v1/events', ['title' => 'Just come', 'categoryIds' => [$category->id], 'registration' => 'none', 'seats' => 20, 'pricingLevels' => [['memberPrice' => ['amount' => 500, 'currency' => $this->money(0)->currency]]]], $key())->assertStatus(201);
        $none->assertJsonPath('pricingLevels.0.memberPrice.amount', 0)->assertJsonPath('pricingLevels.0.nonmemberPrice.amount', 0)->assertJsonPath('pricingLevels.0.materialsFee', null)
            ->assertJsonPath('seats', ['limit' => null, 'left' => null, 'status' => 'notNeeded', 'waitlistOpen' => false, 'reservedForWaitlistUntil' => null]);
        $members = $this->callOperationFromRead('POST', '/api/v1/events', ['title' => 'For members', 'categoryIds' => [$category->id], 'whoCanCome' => ['audience' => 'members', 'ageLines' => []], 'pricingLevels' => [['nonmemberPrice' => ['amount' => 500, 'currency' => $this->money(0)->currency]]]], $key())->assertStatus(201);
        $members->assertJsonPath('pricingLevels.0.nonmemberPrice', null);
        $this->assertContains(['type' => 'membersOnly', 'words' => 'It is for members only.'], ApiTestCase::withoutTags((array) $members->json('asks')));
    }

    public function test_an_event_is_registered_for_here_or_by_nobody_and_nothing_else(): void
    {
        [, $as] = $this->admin();
        $category = $this->ground->category();

        $this->callOperationFromRead('POST', '/api/v1/events', ['title' => 'A fair', 'categoryIds' => [$category->id], 'registration' => 'elsewhere'], [...$as, 'Idempotency-Key' => 'event-'.$this->unknownId()->value])
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['registration']]]);
        $this->callOperation('GET', '/api/v1/events?'.$this->span($category->id).'&registration=elsewhere', headers: $as)
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['registration']]]);
    }

    public function test_publishing_asks_a_whole_event_and_announces_once(): void
    {
        [, $as] = $this->admin();
        $area = $this->ground->area();
        $category = $this->ground->category();
        $id = (string) $this->callOperationFromRead('POST', '/api/v1/events', ['title' => 'Not whole', 'categoryIds' => [$category->id]], [...$as, 'Idempotency-Key' => 'event-'.$this->unknownId()->value])->assertStatus(201)->json('id');
        $path = '/api/v1/events/'.$id;

        $refused = $this->callOperationFromRead('POST', $path.'/publish', null, $as)->assertStatus(422)->assertJsonPath('error.code', 'eventIncomplete');
        $this->assertEqualsCanonicalizing(['meetings', 'place', 'pricingLevels.0.memberPrice', 'pricingLevels.0.nonmemberPrice'], array_keys((array) $refused->json('error.fields')));
        $this->callOperationFromRead('PUT', $path.'/meetings', ['meetings' => [['startsAt' => self::iso($this->at(3)), 'endsAt' => self::iso($this->at(3, 21)), 'areas' => [['areaId' => $area->id]]]], 'place' => ['type' => 'area']], $as)->assertStatus(200);
        $this->callOperationFromRead('PATCH', $path, ['pricingLevels' => [['memberPrice' => ['amount' => 0, 'currency' => $this->money(0)->currency], 'nonmemberPrice' => ['amount' => 1000, 'currency' => $this->money(0)->currency]]]], $as)->assertStatus(200);
        $this->assertSame([], $this->eventHooks(), 'Nothing is announced for a draft.');

        $this->callOperationFromRead('POST', $path.'/publish', null, $as)->assertStatus(200)->assertJsonPath('state', 'published');
        $this->callOperationFromRead('POST', $path.'/publish', null, $as)->assertStatus(200)->assertJsonPath('state', 'published');

        $this->assertSame([[HookName::EventPublished, ['eventId' => $id], []]], $this->eventHooks());
        $this->assertContains($id, $this->listed($this->span($category->id)));
    }

    public function test_a_change_to_a_published_event_announces_the_fields_that_changed_and_one_that_changes_nothing_announces_nothing(): void
    {
        [, $as] = $this->admin();
        $category = $this->ground->category();
        $other = $this->ground->category('Second category');
        $event = $this->events->event('Published', [$category], self::elsewhere(), $this->at(3), ['registration' => EventRegistration::None]);
        $this->hooks->announced = [];
        $path = '/api/v1/events/'.$event->public_id;

        $this->callOperationFromRead('PATCH', $path, ['title' => 'Renamed', 'categoryIds' => [$category->id, $other->id]], $as)->assertStatus(200)->assertJsonPath('title', 'Renamed');
        $this->callOperationFromRead('PATCH', $path, ['title' => 'Renamed'], $as)->assertStatus(200);

        $this->assertSame([[HookName::EventChanged, ['eventId' => $event->public_id], ['title', 'categoryIds']]], $this->eventHooks());
        $this->assertContains($event->public_id, $this->listed($this->span($other->id)), 'An event of two categories is listed under each.');
        $this->assertContains($event->public_id, $this->listed($this->span($category->id)));
    }

    public function test_a_move_after_publishing_keeps_its_reason_which_the_calendar_shows_and_a_published_event_is_never_made_private(): void
    {
        [, $as] = $this->admin();
        $area = $this->ground->area();
        $category = $this->ground->category();
        $event = $this->events->event('Moved', [$category], EventFixture::area($area), $this->at(3), ['registration' => EventRegistration::None]);
        $meeting = $this->stored(EventMeeting::class)->where('event_id', $event->id)->sole();
        $this->hooks->announced = [];
        $path = '/api/v1/events/'.$event->public_id;
        $later = ['meetings' => [['id' => $meeting->public_id, 'startsAt' => self::iso($this->at(4)), 'endsAt' => self::iso($this->at(4, 20)), 'areas' => [['areaId' => $area->id]]]], 'place' => ['type' => 'area']];

        $this->callOperationFromRead('PUT', $path.'/meetings', $later, $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['reason']]]);
        $moved = $this->callOperationFromRead('PUT', $path.'/meetings', [...$later, 'reason' => 'The room is being painted.'], $as)->assertStatus(200);

        $moved->assertJsonPath('meetings.0.id', $meeting->public_id)->assertJsonPath('move.reason', 'The room is being painted.');
        $this->assertSame([[HookName::EventChanged, ['eventId' => $event->public_id], ['meetings']]], $this->eventHooks());
        $this->callOperation('GET', '/api/v1/events/'.$event->public_id)->assertStatus(200)->assertJsonPath('move.reason', 'The room is being painted.');
        $this->callOperationFromRead('PATCH', $path, ['private' => true], $as)->assertStatus(422)->assertJsonPath('error.code', 'privateNotPublished');
        $this->assertFalse($this->fresh($event)->private);
    }

    public function test_a_canceled_event_keeps_its_reason_announces_once_and_changes_no_more(): void
    {
        [, $as] = $this->admin();
        $category = $this->ground->category();
        $event = $this->events->event('Canceled', [$category], self::elsewhere(), $this->at(3), ['registration' => EventRegistration::None]);
        $draft = $this->events->event('Draft canceled', [$category], null, $this->at(3), publish: false);
        $this->hooks->announced = [];
        $path = '/api/v1/events/'.$event->public_id;

        $this->callOperationFromRead('POST', $path.'/cancel', ['reason' => 'The instructor is ill.'], $as)->assertStatus(200)->assertJsonPath('state', 'canceled')->assertJsonPath('cancellation.reason', 'The instructor is ill.');
        $this->callOperationFromRead('POST', $path.'/cancel', ['reason' => 'Again.'], $as)->assertStatus(200)->assertJsonPath('cancellation.reason', 'The instructor is ill.');
        $this->callOperationFromRead('POST', '/api/v1/events/'.$draft->public_id.'/cancel', ['reason' => 'Not needed.'], $as)->assertStatus(200);

        $this->assertSame([[HookName::EventCanceled, ['eventId' => $event->public_id], []]], $this->eventHooks());
        $this->callOperationFromRead('PATCH', $path, ['title' => 'Back'], $as)->assertStatus(409)->assertJsonPath('error.code', 'eventCanceled');
        $this->callOperationFromRead('POST', $path.'/publish', null, $as)->assertStatus(409)->assertJsonPath('error.code', 'eventCanceled');
        $this->callOperation('GET', '/api/v1/events/'.$event->public_id)->assertStatus(200)->assertJsonPath('cancellation.reason', 'The instructor is ill.');
        $this->assertContains($event->public_id, $this->listed($this->span($category->id)), 'A canceled event stays on the calendar, marked, until it is over.');
    }

    public function test_an_event_that_is_over_is_not_moved_or_canceled(): void
    {
        $category = $this->ground->category();
        $event = $this->events->event('Over', [$category], self::elsewhere(), $this->at(1), ['registration' => EventRegistration::None]);
        $this->travelTo($this->at(3));
        [, $as] = $this->admin();

        $this->callOperationFromRead('POST', '/api/v1/events/'.$event->public_id.'/cancel', ['reason' => 'Late.'], $as)->assertStatus(409)->assertJsonPath('error.code', 'eventEnded');
        $this->callOperationFromRead('PUT', '/api/v1/events/'.$event->public_id.'/meetings', ['meetings' => [['startsAt' => self::iso($this->at(5)), 'endsAt' => self::iso($this->at(5, 20))]], 'place' => ['type' => 'online', 'onlineLink' => 'https://meet.example.org/x'], 'reason' => 'Again.'], $as)
            ->assertStatus(409)->assertJsonPath('error.code', 'eventEnded');
        $this->callOperation('GET', '/api/v1/events/'.$event->public_id)->assertStatus(200)->assertJsonPath('over', true);
    }

    public function test_a_hook_is_never_announced_by_a_change_rolled_back_and_once_by_one_committed(): void
    {
        $category = $this->ground->category();
        $rolledBack = $this->events->event('Rolled back', [$category], self::elsewhere(), $this->at(3), ['registration' => EventRegistration::None], publish: false);
        $committed = $this->events->event('Committed', [$category], self::elsewhere(), $this->at(3), ['registration' => EventRegistration::None], publish: false);
        $this->swap(HookAnnouncer::class, $this->app->make(OutboxHookAnnouncer::class));
        $book = $this->app->make(EventRepository::class);

        try {
            DB::transaction(static function () use ($book, $rolledBack): void {
                $book->publish($rolledBack);

                throw new \RuntimeException('Rolled back.');
            });
        } catch (\RuntimeException) {
        }
        $book->publish($committed);

        $this->assertNull($this->fresh($rolledBack)->published_at);
        $outbox = static fn (Event $event): int => DB::table('hook_outbox')->where('name', HookName::EventPublished->value)->whereRaw("ids->>'eventId' = ?", [$event->public_id])->count();
        $this->assertSame([0, 1], [$outbox($rolledBack), $outbox($committed)]);
    }

    public function test_the_other_writes_refuse_a_field_they_do_not_take_and_an_event_or_meeting_they_do_not_know(): void
    {
        [, $as] = $this->admin();
        $category = $this->ground->category();
        $event = $this->events->event('Kept', [$category], self::elsewhere(), $this->at(5), ['registration' => EventRegistration::None], publish: false);
        $path = '/api/v1/events/'.$event->public_id;
        $unknown = $this->unknownId()->value;
        $meetings = ['meetings' => [['startsAt' => self::iso($this->at(6)), 'endsAt' => self::iso($this->at(6, 20))]], 'place' => ['type' => 'elsewhere', 'words' => 'A hall']];

        $this->callOperationFromRead('PUT', $path.'/meetings', [...$meetings, 'title' => 'New'], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['title']]]);
        $this->callOperationFromRead('PUT', $path.'/meetings', ['meetings' => [['id' => $unknown, 'startsAt' => self::iso($this->at(6)), 'endsAt' => self::iso($this->at(6, 20))]], 'place' => $meetings['place']], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['meetings.0.id']]]);
        $this->callOperationFromRead('PUT', "/api/v1/events/{$unknown}/meetings", $meetings, $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperationFromRead('POST', $path.'/cancel', ['reason' => 'No.', 'refund' => true], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['refund']]]);
        $this->callOperationFromRead('POST', $path.'/repeat', ['recurrence' => ['frequency' => 'weekly', 'count' => 368]], [...$as, 'Idempotency-Key' => 'repeat-'.$unknown])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['recurrence.count']]]);
        $this->callOperationFromRead('POST', "/api/v1/events/{$unknown}/repeat", ['recurrence' => ['frequency' => 'weekly', 'count' => 2]], [...$as, 'Idempotency-Key' => 'repeat-'.$this->unknownId()->value])->assertStatus(404);
        $this->callOperation('GET', '/api/v1/events?status=draft', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['status']]]);

        $this->assertNull($this->fresh($event)->canceled_at);
        $this->assertSame(1, $this->stored(EventMeeting::class)->where('event_id', $event->id)->count());
    }

    public function test_an_online_events_link_is_answered_to_admins_alone(): void
    {
        [, $as] = $this->admin();
        $category = $this->ground->category();
        $course = $this->ground->twoPriceCourse($this->money(1000), $this->money(2000), $this->money(0));
        $event = $this->events->onlineClass($category, $course, $this->at(3));

        $this->callOperation('GET', '/api/v1/events/'.$event->public_id, headers: $as)->assertStatus(200)->assertJsonPath('onlineLink', 'https://meet.example.org/class-one');
        $public = $this->callOperation('GET', '/api/v1/events/'.$event->public_id)->assertStatus(200);
        $public->assertJsonPath('place', ['type' => 'online', 'area' => null, 'address' => null, 'words' => null]);
        $this->assertStringNotContainsString('meet.example.org', (string) $public->getContent());
    }

    public function test_the_admins_list_holds_every_event_private_ones_included_and_filters_by_state(): void
    {
        [, $as] = $this->admin();
        $area = $this->ground->area();
        $category = $this->ground->category();
        $published = $this->events->event('Listed', [$category], EventFixture::area($area), $this->at(2), ['registration' => EventRegistration::None]);
        $private = $this->events->privateBooking($area, $category, $this->at(3));
        $draft = $this->events->event('Draft', [$category], null, $this->at(1), publish: false);
        $query = '/api/v1/events?categoryId='.$category->id;

        $all = $this->callOperation('GET', $query.'&state=draft,published,private,canceled', headers: $as)->assertStatus(200);
        $this->assertSame([$draft->public_id, $published->public_id, $private->public_id], array_column((array) $all->json('items'), 'id'));
        $this->assertSame([$private->public_id], array_column((array) $this->callOperation('GET', $query.'&state=private', headers: $as)->json('items'), 'id'));
        $this->assertSame([$published->public_id], array_column((array) $this->callOperation('GET', $query.'&state=published&areaId='.$area->id, headers: $as)->json('items'), 'id'));
        $this->callOperation('GET', $query.'&from='.$this->at(2)->format('Y-m-d').'&until='.$this->at(1)->format('Y-m-d'), headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['until']]]);
    }
}
