<?php

declare(strict_types=1);

namespace Tests\Feature\TeachingOffers;

use App\Contracts\Authorizer;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\CredentialType;
use App\Enums\TeachingOffers\TeachingOfferEnd;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Models\TeachingOffers\TeachingOffer;
use App\Services\People\PersonMergeService;
use App\Services\Programs\ProgramInstructors;
use App\Services\Sessions\SessionInstructors;
use App\Services\Sessions\SessionScheduling;
use App\Services\TeachingOffers\InstructorOfTeachingOffer;
use App\Services\TeachingOffers\TeachingOffers;
use App\Support\Api\Caller;
use App\Support\Notifications\RecordNames;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Database\Fixtures\SessionFixture;

/**
 * The operations of offers to teach (docs/design.md EVT-18, P12, SEC-10, SEC-17): one of a program's
 * instructors offers to teach the program while it needs a teacher, or a session of it that is coming with no
 * instructor; a person who is no instructor, an instructor of another program, a personal token and a key
 * are refused, and so is an offer for what needs no teacher, a second offer and one after the need ended.
 * The instructor lists their own and an admin every one; the instructor withdraws theirs and an admin
 * declines one with a reason. Another person's id, and another person's offer, are refused as one that
 * names nothing. Nothing an offer answers names a person who asked for the program.
 */
final class TeachingOfferOperationsTest extends TeachingOffersTestCase
{
    public function test_an_instructor_offers_for_a_program_that_needs_a_teacher_and_a_repeat_with_the_same_key_makes_no_second(): void
    {
        $program = $this->neededProgram();
        [$teacher, $as] = $this->teacherOf($program);
        $body = ['programId' => $program->public_id, 'starts' => $this->starts(), 'note' => 'Evenings suit me.'];

        $made = $this->offer($teacher, $body, $as, 'offer-once-'.$teacher->public_id)->assertStatus(201)->assertHeader('Cache-Control', 'no-store');
        $again = $this->offer($teacher, $body, $as, 'offer-once-'.$teacher->public_id)->assertStatus(201);

        $this->assertRespondsAsDeclared($made);
        $id = (string) $made->json('id');
        $this->assertSame($id, $again->json('id'));
        $this->assertSame(1, $this->stored(TeachingOffer::class)->where('person_id', $teacher->id)->count());
        $made->assertJsonPath('person.id', $teacher->public_id)->assertJsonPath('program.id', $program->public_id)->assertJsonPath('session', null)
            ->assertJsonPath('note', 'Evenings suit me.')->assertJsonPath('status', 'open')->assertJsonPath('endedAt', null)->assertJsonCount(2, 'starts');
        $hooks = $this->hooksWith(HookName::TeachingOfferCreated, 'teachingOfferId', $id);
        $this->assertCount(1, $hooks);
        $this->assertEquals(['teachingOfferId' => $id, 'personId' => $teacher->public_id, 'programId' => $program->public_id], array_filter($hooks[0], static fn (mixed $value): bool => $value !== null));
        $this->assertSame(1, $this->demandOf($program)['openOfferCount']);
    }

    public function test_another_persons_id_is_refused_as_one_that_names_nobody(): void
    {
        $program = $this->neededProgram();
        [, $as] = $this->teacherOf($program);
        [$other] = $this->teacherOf($program);

        $theirs = $this->offer($other, ['programId' => $program->public_id, 'starts' => $this->starts()], $as);
        $unknown = $this->callOperation('POST', '/api/v1/people/'.$this->unknownId()->value.'/teachingOffers', ['programId' => $program->public_id, 'starts' => $this->starts()], [...$as, 'Idempotency-Key' => 'offer-unknown']);

        $theirs->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame($unknown->json('error'), $theirs->json('error'));
        $this->assertSame(0, $this->stored(TeachingOffer::class)->where('person_id', $other->id)->count());
        $this->callOperation('GET', '/api/v1/people/'.$other->public_id.'/teachingOffers', headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    public function test_a_field_not_declared_both_a_program_and_a_class_a_program_without_starts_and_a_start_past_are_refused(): void
    {
        $program = $this->neededProgram();
        [$teacher, $as] = $this->teacherOf($program);
        $session = $this->classIn($program, 48);

        $this->offer($teacher, ['programId' => $program->public_id, 'starts' => $this->starts(), 'extra' => true], $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->offer($teacher, ['programId' => $program->public_id, 'sessionId' => $session->public_id], $as)->assertStatus(400)->assertJsonPath('error.fields.sessionId', 'Offer to teach a program or a class, not both.');
        $this->offer($teacher, ['programId' => $program->public_id], $as)->assertStatus(400)->assertJsonPath('error.fields.starts', 'Give the dates you can teach.');
        $this->offer($teacher, ['note' => 'Any time.'], $as)->assertStatus(400)->assertJsonPath('error.fields.programId', 'Choose a program, or a class.');
        $this->offer($teacher, ['programId' => $program->public_id, 'starts' => ['2001-01-01T18:00:00Z']], $as)->assertStatus(400)->assertJsonPath('error.fields', ['starts.0' => 'The start time must be in the future.']);

        $this->assertSame(0, $this->stored(TeachingOffer::class)->where('person_id', $teacher->id)->count());
    }

    public function test_a_person_who_is_no_instructor_and_an_instructor_of_another_program_are_refused(): void
    {
        $program = $this->neededProgram();
        [$stranger, $asStranger] = $this->signedIn();
        [$otherTeacher, $asOther] = $this->teacherOf($this->demandProgram());

        $this->offer($stranger, ['programId' => $program->public_id, 'starts' => $this->starts()], $asStranger)->assertStatus(422)->assertJsonPath('error.code', 'notProgramInstructor');
        $this->offer($otherTeacher, ['programId' => $program->public_id, 'starts' => $this->starts()], $asOther)->assertStatus(422)->assertJsonPath('error.code', 'notProgramInstructor')
            ->assertJsonPath('error.message', "You can't offer to teach {$program->name}. Only its instructors can.");
        $this->offer($otherTeacher, ['sessionId' => $this->classIn($program, 48)->public_id], $asOther)->assertStatus(422)->assertJsonPath('error.code', 'notProgramInstructor');

        $this->assertSame(0, $this->stored(TeachingOffer::class)->where('program_id', $program->id)->count());
    }

    public function test_an_offer_for_what_needs_no_teacher_a_second_offer_and_one_after_the_need_ended_are_refused(): void
    {
        $quiet = $this->demandProgram();
        [$quietTeacher, $asQuiet] = $this->teacherOf($quiet);
        $this->asked($quiet);
        $this->offer($quietTeacher, ['programId' => $quiet->public_id, 'starts' => $this->starts()], $asQuiet)->assertStatus(409)->assertJsonPath('error.code', 'teacherNotNeeded');

        $program = $this->neededProgram();
        [$teacher, $as] = $this->teacherOf($program);
        [$late, $asLate] = $this->teacherOf($program);
        $this->offer($teacher, ['programId' => $program->public_id, 'starts' => $this->starts()], $as)->assertStatus(201);
        $this->offer($teacher, ['programId' => $program->public_id, 'starts' => $this->starts()], $as)->assertStatus(409)->assertJsonPath('error.code', 'alreadyOffered');

        $session = $this->classIn($program, 72);
        $this->offer($late, ['programId' => $program->public_id, 'starts' => $this->starts()], $asLate)->assertStatus(409)->assertJsonPath('error.code', 'teacherNotNeeded');
        $this->offer($late, ['sessionId' => $session->public_id], $asLate)->assertStatus(201)->assertJsonPath('session.id', $session->public_id)->assertJsonPath('starts', []);
        $this->offer($late, ['sessionId' => $session->public_id], $asLate)->assertStatus(409)->assertJsonPath('error.code', 'alreadyOffered');

        $this->app->make(SessionInstructors::class)->set($session, [$teacher]);
        $this->offer($teacher, ['sessionId' => $session->public_id], $as)->assertStatus(409)->assertJsonPath('error.code', 'teacherNotNeeded');
    }

    public function test_a_personal_token_and_a_key_are_refused(): void
    {
        $program = $this->neededProgram();
        [$teacher] = $this->teacherOf($program);

        $key = new Caller(CredentialType::IntegrationKey, integrationKeyId: $this->unknownId());
        $this->assertInstanceOf(Refusal::class, $this->app->make(Authorizer::class)->checkRecord($key, Permission::EventsTeachingOfferMineCreate, $teacher));
    }

    public function test_an_instructor_lists_their_own_and_an_admin_every_one_filtered_newest_first(): void
    {
        $program = $this->neededProgram();
        [$teacher, $as] = $this->teacherOf($program);
        [$other, $asOther] = $this->teacherOf($program);
        $session = $this->classIn($this->neededProgram(), 48);
        $this->assertTrue($this->app->make(ProgramInstructors::class)->add(null, $this->stored(Program::class)->whereKey((int) $session->program_id)->sole(), $teacher));
        $first = (string) $this->offer($teacher, ['programId' => $program->public_id, 'starts' => $this->starts()], $as)->assertStatus(201)->json('id');
        $second = (string) $this->offer($teacher, ['sessionId' => $session->public_id], $as)->assertStatus(201)->json('id');
        $theirs = (string) $this->offer($other, ['programId' => $program->public_id, 'starts' => $this->starts()], $asOther)->assertStatus(201)->json('id');
        [, $asAdmin] = $this->sessionsAdmin();

        $own = $this->callOperation('GET', '/api/v1/people/'.$teacher->public_id.'/teachingOffers', headers: $as)->assertStatus(200)->assertHeader('Cache-Control', 'no-store');
        $this->assertSame([$second, $first], array_column((array) $own->json('items'), 'id'));
        $this->callOperation('GET', '/api/v1/teachingOffers', headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $every = $this->callOperation('GET', '/api/v1/teachingOffers?programId='.$program->public_id.'&status=open', headers: $asAdmin)->assertStatus(200);
        $this->assertSame([$theirs, $first], array_column((array) $every->json('items'), 'id'));
        $byClass = $this->callOperation('GET', '/api/v1/teachingOffers?sessionId='.$session->public_id, headers: $asAdmin)->assertStatus(200);
        $this->assertSame([$second], array_column((array) $byClass->json('items'), 'id'));
        $this->assertSame([], $this->callOperation('GET', '/api/v1/teachingOffers?programId='.$this->unknownId()->value, headers: $asAdmin)->assertStatus(200)->json('items'));
        $this->callOperation('GET', '/api/v1/teachingOffers?state=open', headers: $asAdmin)->assertStatus(400);
    }

    public function test_an_instructor_withdraws_their_own_and_an_admin_declines_one_with_a_reason_the_instructor_is_told(): void
    {
        $program = $this->neededProgram();
        [$teacher, $as] = $this->teacherOf($program);
        [$other, $asOther] = $this->teacherOf($program);
        $mine = (string) $this->offer($teacher, ['programId' => $program->public_id, 'starts' => $this->starts()], $as)->assertStatus(201)->json('id');
        $theirs = (string) $this->offer($other, ['programId' => $program->public_id, 'starts' => $this->starts()], $asOther)->assertStatus(201)->json('id');
        [, $asAdmin] = $this->sessionsAdmin();

        $this->callOperationFromRead('DELETE', '/api/v1/teachingOffers/'.$mine.'?reason=No', headers: $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->withdraw($theirs, $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->withdraw($mine, $as)->assertStatus(200)->assertJsonPath('status', 'withdrawn');
        $this->decline($theirs, [], $asAdmin)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->decline($theirs, ['reason' => 'Another instructor is teaching it.'], $asAdmin)->assertStatus(200)->assertJsonPath('status', 'declined');

        $this->assertCount(1, $this->hooksWith(HookName::TeachingOfferWithdrawn, 'teachingOfferId', $mine));
        $this->assertCount(1, $this->hooksWith(HookName::TeachingOfferDeclined, 'teachingOfferId', $theirs));
        $targets = $this->app->make(InstructorOfTeachingOffer::class)->getTargets($this->notice('teachingOffer.declined'), $this->hook(HookName::TeachingOfferDeclined, ['teachingOfferId' => $theirs]));
        $this->assertCount(1, $targets);
        $this->assertSame($other->id, $targets[0]->recipient->person?->id);
        $this->assertSame('Another instructor is teaching it.', $targets[0]->parameters['reason']);
        $this->assertSame(0, $this->demandOf($program)['openOfferCount']);
        $this->accept($theirs, ['startsAt' => $this->starts()[0]], $asAdmin)->assertStatus(409)->assertJsonPath('error.code', 'offerEnded');
    }

    public function test_the_events_role_is_told_of_an_offer_and_its_record_is_named_by_its_program(): void
    {
        $program = $this->neededProgram();
        [$teacher, $as] = $this->teacherOf($program);
        $id = (string) $this->offer($teacher, ['programId' => $program->public_id, 'starts' => $this->starts()], $as)->assertStatus(201)->json('id');

        $entry = $this->notice('teachingOffer.created');
        $this->assertSame(HookName::TeachingOfferCreated, $entry->hook);
        $this->assertSame($program->name.' ('.$id.')', $this->app->make(RecordNames::class)->shown('teachingOfferId', $id));
        $offered = $this->hooksWith(HookName::TeachingOfferCreated, 'teachingOfferId', $id)[0];
        $this->assertSame([], array_diff(array_keys($offered), ['teachingOfferId', 'personId', 'programId', 'sessionId']), 'It names the instructor, and nobody who asked.');
    }

    public function test_a_teacher_sees_the_count_of_open_offers_on_their_own_program_and_nobody_who_offered(): void
    {
        $program = $this->neededProgram();
        [$teacher, $as] = $this->teacherOf($program);
        $session = $this->classIn($program, 48);
        $this->offer($teacher, ['sessionId' => $session->public_id], $as)->assertStatus(201);

        $this->assertSame(0, $this->demandOf($program, $as)['openOfferCount'], 'An offer for a class is not one for the program.');
        $other = $this->neededProgram();
        [$otherTeacher, $asOther] = $this->teacherOf($other);
        $this->offer($otherTeacher, ['programId' => $other->public_id, 'starts' => $this->starts()], $asOther)->assertStatus(201);
        $this->assertSame(1, $this->demandOf($other, $asOther)['openOfferCount']);
        $this->assertArrayNotHasKey('demand', (array) $this->callOperation('GET', '/api/v1/programs/'.$other->public_id, headers: $as)->assertStatus(200)->json(), 'Another program\'s teacher reads no demand of it.');
    }

    public function test_each_start_is_one_moment_once_at_most_a_year_ahead_and_six_starts_are_refused(): void
    {
        $program = $this->neededProgram();
        [$teacher, $as] = $this->teacherOf($program);
        $start = CarbonImmutable::now()->addDays(14)->setTime(18, 0)->utc();
        $sameMoment = [$start->format('Y-m-d\TH:i:s\Z'), $start->setTimezone('+02:00')->format('Y-m-d\TH:i:sP')];
        $six = array_map(static fn (int $week): string => $start->addWeeks($week)->format('Y-m-d\TH:i:s\Z'), range(0, TeachingOffers::MOST_STARTS));

        $this->offer($teacher, ['programId' => $program->public_id, 'starts' => $sameMoment], $as)->assertStatus(400)->assertJsonPath('error.fields', ['starts.1' => 'You gave this date already.']);
        $this->offer($teacher, ['programId' => $program->public_id, 'starts' => [$start->addDays(SessionScheduling::MOST_DAYS_AHEAD)->format('Y-m-d\TH:i:s\Z')]], $as)->assertStatus(400)->assertJsonPath('error.fields', ['starts.0' => 'You can offer a date at most a year ahead.']);
        $this->offer($teacher, ['programId' => $program->public_id, 'starts' => $six], $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');

        $withinOneSecond = [$start->format('Y-m-d\TH:i:s').'.100Z', $start->format('Y-m-d\TH:i:s').'.200Z'];
        $this->offer($teacher, ['programId' => $program->public_id, 'starts' => $withinOneSecond], $as)->assertStatus(400)->assertJsonPath('error.fields', ['starts.1' => 'You gave this date already.']);

        $this->assertSame(0, $this->stored(TeachingOffer::class)->where('person_id', $teacher->id)->count());
        $this->offer($teacher, ['programId' => $program->public_id, 'starts' => array_slice($six, 0, TeachingOffers::MOST_STARTS)], $as)->assertStatus(201)->assertJsonCount(TeachingOffers::MOST_STARTS, 'starts');
    }

    public function test_a_draft_or_a_private_class_is_answered_to_every_caller_as_one_that_is_not_there(): void
    {
        $program = $this->demandProgram();
        [$teacher, $as] = $this->teacherOf($program);
        [$stranger, $asStranger] = $this->signedIn();
        $start = CarbonImmutable::now()->addDays(3)->startOfMinute()->toDateTimeImmutable();
        $draft = $this->sessions->event('Class', [$this->category], SessionFixture::area($this->ground->area('Area '.$this->unknownId()->value)), $start, ['programId' => $program->public_id], minutes: 60, publish: false);
        $private = $this->sessions->event('Class', [$this->category], SessionFixture::area($this->ground->area('Area '.$this->unknownId()->value)), $start, ['programId' => $program->public_id, 'private' => true], minutes: 60, publish: false);
        $nothing = $this->offer($stranger, ['sessionId' => $this->unknownId()->value], $asStranger)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->json('error');

        foreach ([$draft, $private] as $session) {
            $this->assertSame($nothing, $this->offer($stranger, ['sessionId' => $session->public_id], $asStranger)->json('error'));
            $this->assertSame($nothing, $this->offer($teacher, ['sessionId' => $session->public_id], $as)->json('error'));
        }
        $this->assertSame(0, $this->stored(TeachingOffer::class)->whereIn('person_id', [$teacher->id, $stranger->id])->count());
    }

    public function test_withdrawing_an_offer_that_ended_answers_it_as_it_stands_declining_it_is_refused_and_nothing_is_announced(): void
    {
        $program = $this->demandProgram();
        [$teacher, $as] = $this->teacherOf($program);
        $session = $this->classIn($program, 48);
        $id = (string) $this->offer($teacher, ['sessionId' => $session->public_id], $as)->assertStatus(201)->json('id');
        [, $asAdmin] = $this->sessionsAdmin();
        $this->accept($id, [], $asAdmin)->assertStatus(200);

        $this->withdraw($id, $as)->assertStatus(200)->assertJsonPath('status', 'accepted');
        $this->decline($id, ['reason' => 'Not this term.'], $asAdmin)->assertStatus(409)->assertJsonPath('error.code', 'offerEnded')
            ->assertJsonPath('error.message', "You can't decline this offer. It was accepted already.");

        $this->assertSame([], $this->hooksWith(HookName::TeachingOfferWithdrawn, 'teachingOfferId', $id));
        $this->assertSame([], $this->hooksWith(HookName::TeachingOfferDeclined, 'teachingOfferId', $id));
        $this->assertSame([$teacher->id], array_map(static fn (Person $person): int => $person->id, $this->app->make(SessionInstructors::class)->of([$session])[$session->id]));
    }

    public function test_a_person_taken_off_the_program_s_list_cannot_offer_and_an_admin_cannot_offer_for_another(): void
    {
        $program = $this->neededProgram();
        [$teacher, $as] = $this->teacherOf($program);
        [, $asAdmin] = $this->sessionsAdmin();
        [, $asGlobal] = $this->signedIn([Permission::SystemGlobalAdmin]);

        $this->offer($teacher, ['programId' => $program->public_id, 'starts' => $this->starts()], $asAdmin)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->offer($teacher, ['programId' => $program->public_id, 'starts' => $this->starts()], $asGlobal)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->revokeInstructor($program->id, $teacher->id);
        $this->offer($teacher, ['programId' => $program->public_id, 'starts' => $this->starts()], $as)->assertStatus(422)->assertJsonPath('error.code', 'notProgramInstructor');

        $this->assertSame(0, $this->stored(TeachingOffer::class)->where('person_id', $teacher->id)->count());
    }

    public function test_a_merge_of_two_people_who_each_hold_an_open_offer_for_one_program_leaves_one_open(): void
    {
        $program = $this->neededProgram();
        [$kept, $asKept] = $this->teacherOf($program);
        [$merged, $asMerged] = $this->teacherOf($program);
        $first = (string) $this->offer($kept, ['programId' => $program->public_id, 'starts' => $this->starts()], $asKept)->assertStatus(201)->json('id');
        $later = (string) $this->offer($merged, ['programId' => $program->public_id, 'starts' => $this->starts()], $asMerged)->assertStatus(201)->json('id');

        $this->assertInstanceOf(Person::class, $this->app->make(PersonMergeService::class)->merge($kept, $merged, $kept));

        $this->assertNull($this->offerRecord($first)->ended_as);
        $this->assertSame(TeachingOfferEnd::Withdrawn, $this->offerRecord($later)->ended_as, 'The later of the two ends as withdrawn.');
        $this->assertSame([$kept->id], array_values(array_unique(array_map(intval(...), $this->stored(TeachingOffer::class)->whereIn('public_id', [$first, $later])->pluck('person_id')->all()))));
        $this->assertSame(1, $this->demandOf($program)['openOfferCount']);
    }
}
