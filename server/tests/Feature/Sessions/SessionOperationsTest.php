<?php

declare(strict_types=1);

namespace Tests\Feature\Sessions;

use App\Contracts\HookAnnouncer;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Sessions\ProgramAudience;
use App\Enums\Sessions\SessionRegistration;
use App\Models\Sessions\Session;
use App\Services\Hooks\OutboxHookAnnouncer;
use App\Services\Sessions\SessionRepository;
use App\Support\Memberships\Money;
use App\Support\Sessions\PricingLevelInput;
use Database\Fixtures\SessionFixture;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;

/**
 * The admins' operations on sessions (docs/design.md EVT-1, EVT-5, EVT-8, EVT-12, EVT-15, EVT-26, EVT-28,
 * EVT-29): a session is made a draft or a private session, filled from a previous session or its program, its
 * facts kept consistent with how a person comes; it is published once it is whole, moved and canceled
 * with a reason, and never made private once published; each answered as it declares, refusing a field it
 * does not declare and an id it does not know, never stored along the way; and the three hooks are
 * announced for a published session alone, once each, and never by a change rolled back.
 */
final class SessionOperationsTest extends SessionsTestCase
{
    /** The fields a session is answered with, to an admin who runs sessions. */
    private const array SESSION_FIELDS = ['id', 'etag', 'title', 'whoCanCome', 'startsAt', 'endsAt', 'startsOn', 'whole', 'type', 'program', 'description', 'descriptionText', 'categories', 'place', 'areas', 'registration', 'seats', 'pricingLevels', 'priceFor', 'lowestPrice', 'severalPricingLevels', 'checkoutUse', 'savesMethod', 'asks', 'agreementsAsked', 'agreements', 'dateOfBirthAsked', 'over', 'started', 'yours', 'guestLimit', 'requiredCertifications', 'grantedCertifications', 'waitlistMode', 'instructors', 'registeredCount', 'registeredGuestCount', 'checkedInCount', 'completedCount', 'noShowCount', 'guestsCheckedInCount', 'rosterType', 'documents', 'links', 'programLinks', 'inRun', 'state', 'private', 'onlineLink', 'recordedAt', 'createdAt', 'publishedAt', 'firstOfRunId', 'runEndsOn', 'recurrence', 'access', 'waitlistModeOwn', 'instructorsNotCertified', 'mayTakeAttendance', 'maySubmitAttendance', 'listings', 'ranges', 'pricingLevelChangeAllowed', 'registrationClosesHoursBefore', 'cancelHoursBefore', 'cancellationFeePercent', 'itemIds', 'keepsMaterialsFee', 'effectiveTerms'];

    public function test_an_event_is_made_a_draft_under_the_admin_audited_and_answered_as_declared(): void
    {
        [$admin, $as] = $this->admin();
        $area = $this->ground->area();
        $category = $this->ground->category();
        $program = $this->eventProgram('Sample event', [$category->id], ['pricingLevels' => [new PricingLevelInput(null, null, null, $this->money(500), $this->money(1500), null, null)]]);

        $response = $this->callOperationFromRead('POST', '/api/v1/programs/'.$program->id.'/sessions', [
            'place' => ['type' => 'area'],
            'startsAt' => self::iso($this->at(3)), 'endsAt' => self::iso($this->at(3, 20)), 'areas' => [['areaId' => $area->id]],
        ], [...$as, 'Idempotency-Key' => 'event-'.$this->unknownId()->value]);

        $response->assertStatus(201);
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame(self::SESSION_FIELDS, array_keys((array) $response->json()));
        $response->assertJsonPath('state', 'draft')->assertJsonPath('private', false)->assertJsonPath('type', 'event')->assertJsonPath('whoCanCome.audience', 'everyone')
            ->assertJsonPath('title', 'Sample event')->assertJsonPath('program.id', $program->id)
            ->assertJsonPath('place.area.name', $area->name)->assertJsonPath('categories.0.name', $category->name)
            ->assertJsonPath('pricingLevels.0.memberPrice.amount', 500)->assertJsonPath('pricingLevels.0.nonmemberPrice.amount', 1500)->assertJsonPath('agreementsAsked', true)
            ->assertJsonPath('seats.status', 'noLimit')->assertJsonPath('startsOn', $this->at(3)->format('Y-m-d'))->assertJsonPath('areas.0.area.id', $area->id);
        $id = (string) $response->json('id');
        $entry = DB::table('audit_entries')->where('record_type', 'session')->where('record_public_id', $id)->sole();
        $this->assertSame(['created', $admin->public_id, 'createSession'], [$entry->action, $entry->actor_person_id, $entry->operation_id]);
        $this->assertSame([], $this->sessionHooks());
    }

    public function test_an_event_is_made_once_under_one_idempotency_key_and_not_at_all_without_one(): void
    {
        [, $as] = $this->admin();
        $category = $this->ground->category();
        $program = $this->eventProgram('Once '.$this->unknownId()->value, [$category->id]);
        $path = '/api/v1/programs/'.$program->id.'/sessions';
        $body = ['startsAt' => self::iso($this->at(3)), 'endsAt' => self::iso($this->at(3, 20))];
        $headers = [...$as, 'Idempotency-Key' => 'event-'.$this->unknownId()->value];

        $this->callOperationFromRead('POST', $path, $body, $as)->assertStatus(400)->assertJsonPath('error.code', 'idempotencyKeyNeeded');
        $first = $this->callOperationFromRead('POST', $path, $body, $headers)->assertStatus(201);
        $second = $this->callOperationFromRead('POST', $path, $body, $headers)->assertStatus(201);

        $this->assertSame($first->json('id'), $second->json('id'));
        $this->assertSame(1, DB::table('sessions')->where('program_id', $program->key)->count());
    }

    public function test_an_input_the_event_does_not_take_is_refused_and_changes_nothing(): void
    {
        [, $as] = $this->admin();
        $category = $this->ground->category();
        $headers = [...$as, 'Idempotency-Key' => 'event-'.$this->unknownId()->value];
        $program = $this->eventProgram('Refused '.$this->unknownId()->value, [$category->id]);
        $path = '/api/v1/programs/'.$program->id.'/sessions';
        $body = $this->timesBody();
        $session = $this->sessions->event('Kept', [$category], null, $this->at(5), publish: false);
        $programs = '/api/v1/programs';
        $programBody = ['type' => 'event', 'name' => 'Refused program '.$this->unknownId()->value, 'categoryIds' => [$category->id]];
        $programHeaders = [...$as, 'Idempotency-Key' => 'program-'.$this->unknownId()->value];

        $this->callOperationFromRead('POST', $path, [...$body, 'status' => 'published'], $headers)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['status']]]);
        $this->callOperationFromRead('POST', $path, [...$body, 'place' => ['type' => 'area', 'words' => 'A hall']], $headers)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['place']]]);
        $this->callOperationFromRead('POST', $path, [...$body, 'audience' => 'members'], $headers)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['audience']]]);
        $this->callOperationFromRead('POST', $path, [...$body, 'startsAt' => self::iso($this->at(3)), 'endsAt' => self::iso($this->at(3))], $headers)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['endsAt']]]);
        $this->callOperationFromRead('POST', $path, [...array_diff_key($body, ['endsAt' => true]), 'startsAt' => self::iso($this->at(3))], $headers)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['endsAt']]]);
        $this->callOperationFromRead('POST', $path, [...$body, 'whoCanCome' => ['audience' => 'everyone', 'ageLines' => []], 'categoryIds' => [$category->id], 'pricingLevels' => []], $headers)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['whoCanCome.audience', 'categoryIds.0', 'pricingLevels']]]);
        $this->callOperationFromRead('POST', $programs, [...$programBody, 'whoCanCome' => ['audience' => 'everyone', 'ageLines' => [['fromAge' => 0, 'line' => 'alone'], ['fromAge' => 0, 'line' => 'notAtAll']]]], $programHeaders)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['whoCanCome.ageLines']]]);
        $this->callOperationFromRead('POST', $programs, [...$programBody, 'whoCanCome' => ['audience' => 'private', 'ageLines' => []]], $programHeaders)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['whoCanCome.audience']]]);
        $this->callOperationFromRead('POST', $programs, [...$programBody, 'categoryIds' => [$this->unknownId()->value]], $programHeaders)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['categoryIds']]]);
        $this->callOperationFromRead('POST', $programs, [...$programBody, 'whoCanCome' => ['audience' => 'everyone', 'ageLines' => [['fromAge' => 7, 'line' => 'alone']]]], $programHeaders)->assertStatus(422)->assertJsonPath('error.code', 'ageBandUnknown')->assertJsonStructure(['error' => ['fields' => ['whoCanCome.ageLines.0.fromAge']]]);
        $this->callOperationFromRead('POST', $programs, [...$programBody, 'pricingLevels' => [['memberPrice' => ['amount' => 100, 'currency' => 'ZZZ']]]], $programHeaders)->assertStatus(422)->assertJsonPath('error.code', 'currencyRefused')->assertJsonStructure(['error' => ['fields' => ['pricingLevels.0.memberPrice']]]);
        $this->callOperationFromRead('PATCH', '/api/v1/sessions/'.$session->public_id, [], $as)->assertStatus(400);
        $this->callOperationFromRead('PATCH', '/api/v1/sessions/'.$session->public_id, ['startsAt' => 'tomorrow'], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['startsAt']]]);

        $this->assertSame(0, DB::table('sessions')->where('program_id', $program->key)->count());
        $this->assertSame(0, DB::table('programs')->where('name', $programBody['name'])->count());
        $this->assertSame(self::iso($this->at(5)), self::iso($this->fresh($session)->starts_at));
    }

    public function test_an_unknown_event_is_not_found_and_a_caller_without_the_permission_is_refused(): void
    {
        [, $as] = $this->admin();
        [, $member] = $this->signedIn([Permission::EventsSessionView, Permission::EventsSessionPublisherView]);
        $category = $this->ground->category();
        $session = $this->sessions->event('Guarded', [$category], null, $this->at(5), publish: false);
        $unknown = $this->unknownId()->value;

        foreach ([['GET', "/api/v1/sessions/{$unknown}", null], ['PATCH', "/api/v1/sessions/{$unknown}", ['note' => 'New']], ['POST', "/api/v1/sessions/{$unknown}/publish", null], ['POST', "/api/v1/sessions/{$unknown}/cancel", ['reason' => 'Gone.']]] as [$method, $path, $body]) {
            $this->callOperationFromRead($method, $path, $body, $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        }
        $this->callOperation('GET', '/api/v1/sessions/'.$unknown)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $member)->assertStatus(200);
        $this->callOperationFromRead('PATCH', '/api/v1/sessions/'.$session->public_id, ['note' => 'New'], $member)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/publish', null, $member)->assertStatus(403);
        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', Permission::EventsSessionView->value);

        $this->assertNull($this->fresh($session)->note);
    }

    public function test_a_class_is_answered_with_its_programs_facts_and_prices_and_follows_the_program_when_it_changes(): void
    {
        [, $as] = $this->admin();
        $program = $this->ground->membersProgram($this->money(2500), seats: 4);

        $made = $this->callOperationFromRead('POST', '/api/v1/programs/'.$program->id.'/sessions', ['note' => 'Bring gloves.', 'startsAt' => self::iso($this->at(4))], [...$as, 'Idempotency-Key' => 'event-'.$this->unknownId()->value])->assertStatus(201);
        $made->assertJsonPath('type', 'class')->assertJsonPath('program', ['id' => $program->id, 'name' => $program->name])->assertJsonPath('title', $program->name)
            ->assertJsonPath('description', $program->description)->assertJsonPath('note', 'Bring gloves.')->assertJsonPath('whoCanCome.audience', 'members')
            ->assertJsonPath('pricingLevels.0.memberPrice.amount', 2500)->assertJsonPath('pricingLevels.0.nonmemberPrice', null)->assertJsonPath('seats.limit', 4)
            ->assertJsonPath('endsAt', self::iso($this->at(4, 20)))
            ->assertJsonPath('whoCanCome.ageLines.0.line', 'notAtAll')->assertJsonPath('whoCanCome.ageLines.1.line', 'alone');
        $this->assertContains('Ages 16 and up', array_column((array) $made->json('asks'), 'words'));
        $stored = $this->stored(Session::class)->where('public_id', (string) $made->json('id'))->sole();
        $this->assertSame([null, null, null, null], [$stored->title, $stored->description, $stored->audience, $stored->seat_limit], 'Nothing of the program\'s facts is kept on the class, its seats among them.');
        $this->assertSame(0, DB::table('pricing_levels')->where('session_id', $stored->id)->count(), 'Nor its prices.');
        $this->ground->changeProgram($program, 'Other words.', $this->money(9900), 10);
        $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$program->id, ['name' => 'Renamed program', 'whoCanCome' => ['audience' => 'everyone', 'ageLines' => []]], $as)->assertStatus(200);

        $read = $this->callOperation('GET', '/api/v1/sessions/'.$made->json('id'), headers: $as)->assertStatus(200);
        $read->assertJsonPath('title', 'Renamed program')->assertJsonPath('description', 'Other words.')->assertJsonPath('agreementsAsked', true)
            ->assertJsonPath('whoCanCome.audience', 'everyone')->assertJsonPath('whoCanCome.ageLines.0.line', 'alone')
            ->assertJsonPath('pricingLevels.0.memberPrice.amount', 9900)->assertJsonPath('seats.limit', 10);
    }

    public function test_a_session_is_sent_none_of_its_programs_facts_and_its_program_changes_only_before_it_is_published(): void
    {
        [, $as] = $this->admin();
        $program = $this->ground->membersProgram($this->money(0), seats: 4);
        $other = $this->ground->twoPriceProgram($this->money(1000), $this->money(2000), $this->money(0));
        $category = $this->ground->category();
        $key = fn (): array => [...$as, 'Idempotency-Key' => 'event-'.$this->unknownId()->value];
        $before = DB::table('sessions')->count();

        $refused = $this->callOperationFromRead('POST', '/api/v1/programs/'.$program->id.'/sessions', [...$this->timesBody(), 'title' => 'Mine', 'description' => 'Text', 'categoryIds' => [$category->id], 'agreementsAsked' => false, 'whoCanCome' => ['audience' => 'everyone', 'ageLines' => []]], $key())
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->assertEqualsCanonicalizing(['title', 'description', 'categoryIds.0', 'agreementsAsked', 'whoCanCome.audience', 'whoCanCome.ageLines'], array_keys((array) $refused->json('error.fields')));
        $this->assertSame($before, DB::table('sessions')->count());
        $draft = $this->sessions->membersClass($this->ground->area(), $category, $program, $this->at(5));
        $this->callOperationFromRead('PATCH', '/api/v1/sessions/'.$draft->public_id, ['title' => 'Mine'], $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->callOperationFromRead('PATCH', '/api/v1/sessions/'.$draft->public_id, ['programId' => $other->id], $as)->assertStatus(422)->assertJsonPath('error.code', 'programFixed');

        $unpublished = $this->callOperationFromRead('POST', '/api/v1/programs/'.$program->id.'/sessions', $this->timesBody(), $key())->assertStatus(201);
        $this->callOperationFromRead('PATCH', '/api/v1/sessions/'.$unpublished->json('id'), ['programId' => $other->id], $as)->assertStatus(200)
            ->assertJsonPath('program.id', $other->id)->assertJsonPath('title', $other->name)->assertJsonPath('pricingLevels.0.memberPrice.amount', 1000)->assertJsonPath('pricingLevels.0.nonmemberPrice.amount', 2000);
        $this->callOperationFromRead('PATCH', '/api/v1/sessions/'.$unpublished->json('id'), ['programId' => null], $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->callOperation('GET', '/api/v1/sessions/'.$unpublished->json('id'), headers: $as)->assertStatus(200)->assertJsonPath('program.id', $other->id);
    }

    public function test_an_event_program_states_its_name_and_who_can_come_and_its_session_answers_them(): void
    {
        [, $as] = $this->admin();
        $category = $this->ground->category();
        $key = fn (string $what): array => [...$as, 'Idempotency-Key' => $what.'-'.$this->unknownId()->value];

        $this->callOperationFromRead('POST', '/api/v1/programs', ['type' => 'event', 'categoryIds' => [$category->id]], $key('program'))->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['name']]]);
        $program = $this->callOperationFromRead('POST', '/api/v1/programs', ['type' => 'event', 'name' => 'A social', 'categoryIds' => [$category->id], 'agreementsAsked' => false, 'whoCanCome' => ['audience' => 'members', 'ageLines' => [['fromAge' => 16, 'line' => 'withGuardian']]]], $key('program'))->assertStatus(201);
        $made = $this->callOperationFromRead('POST', '/api/v1/programs/'.$program->json('id').'/sessions', $this->timesBody(), $key('event'))->assertStatus(201);

        $made->assertJsonPath('title', 'A social')->assertJsonPath('whoCanCome.audience', 'members')->assertJsonPath('whoCanCome.ageLines.1.line', 'withGuardian')
            ->assertJsonPath('agreementsAsked', false)->assertJsonPath('type', 'event')->assertJsonPath('program.id', $program->json('id'));
    }

    public function test_an_event_started_from_a_previous_one_takes_its_facts_place_areas_and_length_but_not_its_times(): void
    {
        [, $as] = $this->admin();
        $area = $this->ground->area();
        $category = $this->ground->category();
        $program = $this->ground->twoPriceProgram($this->money(1000), $this->money(2000), $this->money(300));
        $previous = $this->sessions->twoPriceClass($area, $category, $program, $this->at(2));

        $this->callOperationFromRead('PATCH', '/api/v1/sessions/'.$previous->public_id, ['note' => 'Only this one.'], $as)->assertStatus(200);

        $made = $this->callOperationFromRead('POST', '/api/v1/programs/'.$program->id.'/sessions', ['fromSessionId' => $previous->public_id, 'startsAt' => self::iso($this->at(9))], [...$as, 'Idempotency-Key' => 'event-'.$this->unknownId()->value])->assertStatus(201);

        $made->assertJsonPath('state', 'draft')->assertJsonPath('program.id', $program->id)->assertJsonPath('categories.0.id', $category->id)
            ->assertJsonPath('place.type', 'area')->assertJsonPath('place.area.id', $area->id)->assertJsonPath('pricingLevels.0.nonmemberPrice.amount', 2000)->assertJsonPath('pricingLevels.0.materialsFee.amount', 300)
            ->assertJsonPath('seats.limit', 12)->assertJsonPath('areas.0.area.id', $area->id)->assertJsonPath('startsAt', self::iso($this->at(9)))->assertJsonPath('title', $program->name)->assertJsonMissingPath('note');
        $general = $this->sessions->event('An evening', [$category], self::elsewhere(), $this->at(3), ['audience' => ProgramAudience::Members, 'registration' => SessionRegistration::None]);
        $this->callOperationFromRead('POST', '/api/v1/programs/'.$this->programIdOf($general).'/sessions', ['fromSessionId' => $general->public_id, 'startsAt' => self::iso($this->at(9))], [...$as, 'Idempotency-Key' => 'event-'.$this->unknownId()->value])->assertStatus(201)
            ->assertJsonPath('title', 'An evening')->assertJsonPath('endsAt', self::iso($this->at(9)->modify('+120 minutes')))->assertJsonPath('whoCanCome.audience', 'members')->assertJsonPath('categories.0.id', $category->id);
        $this->callOperationFromRead('POST', '/api/v1/programs/'.$program->id.'/sessions', ['fromSessionId' => $this->unknownId()->value, 'startsAt' => self::iso($this->at(9))], [...$as, 'Idempotency-Key' => 'event-'.$this->unknownId()->value])
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['fromSessionId']]]);
    }

    public function test_an_event_nobody_registers_for_is_free_with_no_seats(): void
    {
        [, $as] = $this->admin();
        $category = $this->ground->category();
        $key = fn (): array => [...$as, 'Idempotency-Key' => 'event-'.$this->unknownId()->value];
        $currency = $this->money(0)->currency;

        $none = $this->callOperationFromRead('POST', $this->sessionsOf('Just come', [$category->id], ['seats' => 20, 'registration' => SessionRegistration::None, 'pricingLevels' => [new PricingLevelInput(null, null, null, $this->money(500), null, null, null)]]), $this->timesBody(), $key())->assertStatus(201);
        $none->assertJsonPath('registration', 'none')->assertJsonPath('pricingLevels.0.memberPrice.amount', 0)->assertJsonPath('pricingLevels.0.nonmemberPrice.amount', 0)->assertJsonPath('pricingLevels.0.materialsFee', null)
            ->assertJsonPath('seats', ['limit' => null, 'left' => null, 'status' => 'notNeeded', 'waitlistOpen' => false, 'reservedForWaitlistUntil' => null]);
        $members = $this->callOperationFromRead('POST', $this->sessionsOf('For members', [$category->id], ['audience' => ProgramAudience::Members, 'pricingLevels' => [new PricingLevelInput(null, null, null, null, new Money(500, $currency), null, null)]]), $this->timesBody(), $key())->assertStatus(201);
        $members->assertJsonPath('pricingLevels.0.nonmemberPrice', null);
        $this->assertContains(['type' => 'membersOnly', 'words' => 'It is for members only.'], ApiTestCase::withoutTags((array) $members->json('asks')));
    }

    public function test_a_session_states_no_registration_of_its_own_and_the_list_asks_here_or_none(): void
    {
        [, $as] = $this->admin();
        $category = $this->ground->category();

        $this->callOperationFromRead('POST', $this->sessionsOf('A fair', [$category->id]), [...$this->timesBody(), 'registration' => 'here'], [...$as, 'Idempotency-Key' => 'event-'.$this->unknownId()->value])
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['registration']]]);
        $this->callOperation('GET', '/api/v1/sessions?'.$this->span($category->id).'&registration=elsewhere', headers: $as)
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['registration']]]);
    }

    public function test_publishing_asks_a_whole_event_and_announces_once(): void
    {
        [, $as] = $this->admin();
        $area = $this->ground->area();
        $category = $this->ground->category();
        $program = $this->eventProgram('Not whole', [$category->id]);
        $id = (string) $this->callOperationFromRead('POST', '/api/v1/programs/'.$program->id.'/sessions', ['startsAt' => self::iso($this->at(3)), 'endsAt' => self::iso($this->at(3, 21))], [...$as, 'Idempotency-Key' => 'event-'.$this->unknownId()->value])->assertStatus(201)->json('id');
        $path = '/api/v1/sessions/'.$id;

        $refused = $this->callOperationFromRead('POST', $path.'/publish', null, $as)->assertStatus(422)->assertJsonPath('error.code', 'sessionIncomplete');
        $this->assertEqualsCanonicalizing(['place', 'pricingLevels.0.memberPrice', 'pricingLevels.0.nonmemberPrice'], array_keys((array) $refused->json('error.fields')));
        $this->callOperationFromRead('PATCH', $path, ['areas' => [['areaId' => $area->id]], 'place' => ['type' => 'area']], $as)->assertStatus(200);
        $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$program->id, ['pricingLevels' => [['memberPrice' => ['amount' => 0, 'currency' => $this->money(0)->currency], 'nonmemberPrice' => ['amount' => 1000, 'currency' => $this->money(0)->currency]]]], $as)->assertStatus(200);
        $this->assertSame([], $this->sessionHooks(), 'Nothing is announced for a draft.');

        $this->callOperationFromRead('POST', $path.'/publish', null, $as)->assertStatus(200)->assertJsonPath('state', 'published');
        $this->callOperationFromRead('POST', $path.'/publish', null, $as)->assertStatus(200)->assertJsonPath('state', 'published');

        $this->assertSame([[HookName::SessionPublished, ['sessionId' => $id], []]], $this->sessionHooks());
        $this->assertContains($id, $this->listed($this->span($category->id)));
    }

    public function test_a_change_of_a_published_events_program_announces_the_name_that_changed_and_one_that_changes_nothing_announces_nothing(): void
    {
        [, $as] = $this->admin();
        $category = $this->ground->category();
        $other = $this->ground->category('Second category');
        $session = $this->sessions->event('Published', [$category], self::elsewhere(), $this->at(3), ['registration' => SessionRegistration::None]);
        $this->hooks->announced = [];
        $path = '/api/v1/programs/'.$this->programIdOf($session);

        $this->callOperationFromRead('PATCH', $path, ['name' => 'Renamed', 'categoryIds' => [$category->id, $other->id]], $as)->assertStatus(200)->assertJsonPath('name', 'Renamed');
        $this->callOperationFromRead('PATCH', $path, ['name' => 'Renamed'], $as)->assertStatus(200);

        $this->assertSame([[HookName::SessionChanged, ['sessionId' => $session->public_id], ['title']]], $this->sessionHooks());
        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $as)->assertStatus(200)->assertJsonPath('title', 'Renamed');
        $this->assertContains($session->public_id, $this->listed($this->span($other->id)), 'An event of two categories is listed under each.');
        $this->assertContains($session->public_id, $this->listed($this->span($category->id)));
    }

    public function test_a_move_after_publishing_keeps_its_reason_which_the_calendar_shows_and_a_published_event_is_never_made_private(): void
    {
        [, $as] = $this->admin();
        $area = $this->ground->area();
        $category = $this->ground->category();
        $session = $this->sessions->event('Moved', [$category], SessionFixture::area($area), $this->at(3), ['registration' => SessionRegistration::None]);
        $this->hooks->announced = [];
        $path = '/api/v1/sessions/'.$session->public_id;
        $later = ['startsAt' => self::iso($this->at(4)), 'endsAt' => self::iso($this->at(4, 20)), 'areas' => [['areaId' => $area->id]], 'place' => ['type' => 'area']];

        $this->callOperationFromRead('PATCH', $path, $later, $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['reason']]]);
        $moved = $this->callOperationFromRead('PATCH', $path, [...$later, 'reason' => 'The room is being painted.'], $as)->assertStatus(200);

        $moved->assertJsonPath('startsAt', self::iso($this->at(4)))->assertJsonPath('move.reason', 'The room is being painted.');
        $this->assertSame([[HookName::SessionChanged, ['sessionId' => $session->public_id], ['startsAt', 'endsAt']]], $this->sessionHooks());
        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id)->assertStatus(200)->assertJsonPath('move.reason', 'The room is being painted.');
        $this->callOperationFromRead('PATCH', $path, ['private' => true], $as)->assertStatus(422)->assertJsonPath('error.code', 'privateNotPublished');
        $this->assertFalse($this->fresh($session)->private);
    }

    public function test_a_canceled_event_keeps_its_reason_announces_once_and_changes_no_more(): void
    {
        [, $as] = $this->admin();
        $category = $this->ground->category();
        $session = $this->sessions->event('Canceled', [$category], self::elsewhere(), $this->at(3), ['registration' => SessionRegistration::None]);
        $draft = $this->sessions->event('Draft canceled', [$category], null, $this->at(3), publish: false);
        $this->hooks->announced = [];
        $path = '/api/v1/sessions/'.$session->public_id;

        $this->callOperationFromRead('POST', $path.'/cancel', ['reason' => 'The instructor is ill.'], $as)->assertStatus(200)->assertJsonPath('state', 'canceled')->assertJsonPath('cancellation.reason', 'The instructor is ill.');
        $this->callOperationFromRead('POST', $path.'/cancel', ['reason' => 'Again.'], $as)->assertStatus(200)->assertJsonPath('cancellation.reason', 'The instructor is ill.');
        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$draft->public_id.'/cancel', ['reason' => 'Not needed.'], $as)->assertStatus(200);

        $this->assertSame([[HookName::SessionCanceled, ['sessionId' => $session->public_id], []]], $this->sessionHooks());
        $this->callOperationFromRead('PATCH', $path, ['note' => 'Back'], $as)->assertStatus(409)->assertJsonPath('error.code', 'sessionCanceled');
        $this->callOperationFromRead('POST', $path.'/publish', null, $as)->assertStatus(409)->assertJsonPath('error.code', 'sessionCanceled');
        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id)->assertStatus(200)->assertJsonPath('cancellation.reason', 'The instructor is ill.');
        $this->assertContains($session->public_id, $this->listed($this->span($category->id)), 'A canceled event stays on the calendar, marked, until it is over.');
    }

    public function test_an_event_that_is_over_is_not_moved_or_canceled(): void
    {
        $category = $this->ground->category();
        $session = $this->sessions->event('Over', [$category], self::elsewhere(), $this->at(1), ['registration' => SessionRegistration::None]);
        $this->travelTo($this->at(3));
        [, $as] = $this->admin();

        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/cancel', ['reason' => 'Late.'], $as)->assertStatus(409)->assertJsonPath('error.code', 'sessionEnded');
        $this->callOperationFromRead('PATCH', '/api/v1/sessions/'.$session->public_id, ['startsAt' => self::iso($this->at(5)), 'endsAt' => self::iso($this->at(5, 20)), 'place' => ['type' => 'online', 'onlineLink' => 'https://meet.example.org/x'], 'reason' => 'Again.'], $as)
            ->assertStatus(409)->assertJsonPath('error.code', 'sessionEnded');
        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id)->assertStatus(200)->assertJsonPath('over', true);
    }

    public function test_a_hook_is_never_announced_by_a_change_rolled_back_and_once_by_one_committed(): void
    {
        $category = $this->ground->category();
        $rolledBack = $this->sessions->event('Rolled back', [$category], self::elsewhere(), $this->at(3), ['registration' => SessionRegistration::None], publish: false);
        $committed = $this->sessions->event('Committed', [$category], self::elsewhere(), $this->at(3), ['registration' => SessionRegistration::None], publish: false);
        $this->swap(HookAnnouncer::class, $this->app->make(OutboxHookAnnouncer::class));
        $book = $this->app->make(SessionRepository::class);

        try {
            DB::transaction(static function () use ($book, $rolledBack): void {
                $book->publish($rolledBack);

                throw new \RuntimeException('Rolled back.');
            });
        } catch (\RuntimeException) {
        }
        $book->publish($committed);

        $this->assertNull($this->fresh($rolledBack)->published_at);
        $outbox = static fn (Session $session): int => DB::table('hook_outbox')->where('name', HookName::SessionPublished->value)->whereRaw("ids->>'sessionId' = ?", [$session->public_id])->count();
        $this->assertSame([0, 1], [$outbox($rolledBack), $outbox($committed)]);
    }

    public function test_the_other_writes_refuse_a_field_they_do_not_take_and_an_event_they_do_not_know(): void
    {
        [, $as] = $this->admin();
        $category = $this->ground->category();
        $session = $this->sessions->event('Kept', [$category], self::elsewhere(), $this->at(5), ['registration' => SessionRegistration::None], publish: false);
        $path = '/api/v1/sessions/'.$session->public_id;
        $unknown = $this->unknownId()->value;
        $times = ['startsAt' => self::iso($this->at(6)), 'endsAt' => self::iso($this->at(6, 20)), 'place' => ['type' => 'elsewhere', 'words' => 'A hall']];

        $this->callOperationFromRead('PATCH', "/api/v1/sessions/{$unknown}", $times, $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperationFromRead('POST', $path.'/cancel', ['reason' => 'No.', 'refund' => true], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['refund']]]);
        $this->callOperationFromRead('POST', $path.'/repeat', ['recurrence' => ['frequency' => 'weekly', 'count' => 368]], [...$as, 'Idempotency-Key' => 'repeat-'.$unknown])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['recurrence.count']]]);
        $this->callOperationFromRead('POST', "/api/v1/sessions/{$unknown}/repeat", ['recurrence' => ['frequency' => 'weekly', 'count' => 2]], [...$as, 'Idempotency-Key' => 'repeat-'.$this->unknownId()->value])->assertStatus(404);
        $this->callOperation('GET', '/api/v1/sessions?status=draft', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['status']]]);

        $this->assertNull($this->fresh($session)->canceled_at);
        $this->assertSame(self::iso($this->at(5)), self::iso($this->fresh($session)->starts_at));
    }

    public function test_an_online_events_link_is_answered_to_admins_alone(): void
    {
        [, $as] = $this->admin();
        $category = $this->ground->category();
        $program = $this->ground->twoPriceProgram($this->money(1000), $this->money(2000), $this->money(0));
        $session = $this->sessions->onlineClass($category, $program, $this->at(3));

        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $as)->assertStatus(200)->assertJsonPath('onlineLink', 'https://meet.example.org/class-one');
        $public = $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id)->assertStatus(200);
        $public->assertJsonPath('place', ['type' => 'online', 'area' => null, 'address' => null, 'words' => null]);
        $this->assertStringNotContainsString('meet.example.org', (string) $public->getContent());
    }

    public function test_the_admins_list_holds_every_event_private_ones_included_and_filters_by_state(): void
    {
        [, $as] = $this->admin();
        $area = $this->ground->area();
        $category = $this->ground->category();
        $published = $this->sessions->event('Listed', [$category], SessionFixture::area($area), $this->at(2), ['registration' => SessionRegistration::None]);
        $private = $this->sessions->privateBooking($area, $category, $this->at(3));
        $draft = $this->sessions->event('Draft', [$category], null, $this->at(1), publish: false);
        $query = '/api/v1/sessions?categoryId='.$category->id;

        $all = $this->callOperation('GET', $query.'&state=draft,published,private,canceled', headers: $as)->assertStatus(200);
        $this->assertSame([$draft->public_id, $published->public_id, $private->public_id], array_column((array) $all->json('items'), 'id'));
        $this->assertSame([$private->public_id], array_column((array) $this->callOperation('GET', $query.'&state=private', headers: $as)->json('items'), 'id'));
        $this->assertSame([$published->public_id], array_column((array) $this->callOperation('GET', $query.'&state=published&areaId='.$area->id, headers: $as)->json('items'), 'id'));
        $this->callOperation('GET', $query.'&from='.$this->at(2)->format('Y-m-d').'&until='.$this->at(1)->format('Y-m-d'), headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['until']]]);
    }
}
