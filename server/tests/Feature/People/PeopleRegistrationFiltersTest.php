<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Enums\Catalogue\Permission;
use App\Enums\Courses\RosterScope;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Services\Events\EventRepository;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Courses\StudentsTestCase;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * The list of people kept to whether each has a coming registration (docs/design.md ADM-1,
 * API-5): one not canceled, for an event not canceled that has a meeting not yet ended. It asks
 * events.registration.viewAll for every person, on the list and on a person's place in it, and a caller
 * without it is refused naming it, the refusal counted as a security event; a personal token is answered
 * as its person, a key as its permissions, and an instructor reaching only their students is refused it.
 * The Onboarding page's two calls for an instructor, with `notCompletedCourseId`, answer their students who
 * have not completed the course. The clock stands still in each test.
 */
final class PeopleRegistrationFiltersTest extends StudentsTestCase
{
    /** What lets a caller list every person and see standing. */
    private const array LISTS_EVERYONE = [Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::CertificationsCertificationHoldingView];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
    }

    public function test_it_keeps_who_has_a_coming_registration_and_leaves_out_one_canceled_one_whose_event_was_canceled_and_one_ended(): void
    {
        $soon = $this->aClass(days: 1);
        $later = $this->aClass(days: 10);
        $called = $this->aClass(days: 10);
        [$coming, $canceled, $eventCanceled, $ended, $none] = [$this->member(null), $this->member(null), $this->member(null), $this->member(null), $this->member(null)];
        $this->registered($later, $coming);
        $this->registrations->canceled($this->registered($later, $canceled), $canceled);
        $this->registered($called, $eventCanceled);
        $this->assertInstanceOf(Event::class, $this->app->make(EventRepository::class)->cancel($called, 'The room is closed.'));
        $this->registered($soon, $ended);
        $this->travel(3)->days();
        $all = [$coming, $canceled, $eventCanceled, $ended, $none];
        [, $as] = $this->signedIn([...self::LISTS_EVERYONE, Permission::EventsEventPurchaseView, Permission::EventsEventRegistrationView, Permission::EventsEventWaitlistEntryView]);

        $this->assertSame(self::ids($coming), $this->listedIds($as, $all, 'hasComingRegistration=true'));
        $this->assertEqualsCanonicalizing(self::ids($canceled, $eventCanceled, $ended, $none), $this->listedIds($as, $all, 'hasComingRegistration=false'));
    }

    public function test_a_key_and_a_person_without_the_permission_are_refused_naming_it_and_each_refusal_is_counted(): void
    {
        $someone = $this->member(null);
        $key = KeysAlone::make($this->app, $this->people, self::LISTS_EVERYONE);
        [$person, $as] = $this->signedIn(self::LISTS_EVERYONE);

        foreach (['key' => [KeysAlone::headers($key), 'integrationKey:'.$key->key->public_id], 'person' => [$as, 'person:'.$person->public_id]] as $who => [$headers, $subject]) {
            foreach ($this->paths($someone) as $path) {
                $before = $this->refusalsCountedFor($subject);
                $this->callOperation('GET', $path, headers: $headers)->assertStatus(403)
                    ->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', Permission::EventsEventRegistrationView->value);
                $this->assertSame($before + 1, $this->refusalsCountedFor($subject), "The {$who}'s refusal on {$path} is counted.");
            }
        }
        $given = KeysAlone::make($this->app, $this->people, [...self::LISTS_EVERYONE, Permission::EventsEventPurchaseView, Permission::EventsEventRegistrationView, Permission::EventsEventWaitlistEntryView]);
        foreach ($this->paths($someone) as $path) {
            $this->callOperation('GET', $path, headers: KeysAlone::headers($given))->assertStatus(200);
        }
    }

    public function test_a_role_whose_second_factor_is_not_live_is_answered_second_factor_needed(): void
    {
        $someone = $this->member(null);
        $person = $this->member(null);
        $this->grantPermissionsTo($person, [...self::LISTS_EVERYONE, Permission::EventsEventPurchaseView, Permission::EventsEventRegistrationView, Permission::EventsEventWaitlistEntryView]);
        $notLive = $this->notLive($person);

        foreach ($this->paths($someone) as $path) {
            $this->callOperation('GET', $path, headers: $notLive)->assertStatus(403)->assertJsonPath('error.code', 'secondFactorNeeded');
            $this->callOperation('GET', $path, headers: $this->live($person))->assertStatus(200);
        }
    }

    public function test_a_personal_token_is_answered_as_its_person(): void
    {
        $someone = $this->member(null);
        [$with, $without] = [$this->member(null), $this->member(null)];
        $this->grantPermissionsTo($with, [...self::LISTS_EVERYONE, Permission::EventsEventPurchaseView, Permission::EventsEventRegistrationView, Permission::EventsEventWaitlistEntryView]);
        $this->grantPermissionsTo($without, self::LISTS_EVERYONE);
        [$withToken, $withoutToken] = [$this->personalToken($with), $this->personalToken($without)];

        foreach ($this->paths($someone) as $path) {
            $this->callOperation('GET', $path, headers: $withToken)->assertStatus(200);
            $this->callOperation('GET', $path, headers: $withoutToken)->assertStatus(403)
                ->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', Permission::EventsEventRegistrationView->value);
        }
    }

    public function test_an_instructor_reaching_only_their_students_is_refused_it(): void
    {
        [$event, $course] = $this->scopedClass(RosterScope::Registered);
        $instructor = $this->member(null);
        $this->teach($event, [$instructor]);
        $this->registered($event, $this->member(null));
        $as = $this->live($instructor);

        $this->callOperation('GET', '/api/v1/people?hasComingRegistration=true', headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/people?registeredForCourseId='.$course->public_id.'&hasComingRegistration=true', headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/people?registeredForCourseId='.$course->public_id, headers: $as)->assertStatus(200);
    }

    public function test_the_onboarding_calls_answer_an_instructor_their_students_who_have_not_completed_the_course(): void
    {
        [$event, $course, $certification] = $this->scopedClass(RosterScope::NotCompleted);
        $registrant = $this->member(null);
        $this->registered($event, $registrant);
        $waiting = $this->member(null);
        $completed = $this->member(null);
        $this->holds($completed, $certification);
        $nonmember = $this->people->withSignIn();
        $instructor = $this->member(null);
        $this->teach($event, [$instructor]);
        $this->carries($course, [Permission::CertificationsCertificationView, Permission::CertificationsCertificationHoldingView]);
        $all = [$registrant, $waiting, $completed, $nonmember];
        $as = $this->live($instructor);
        $notCompleted = 'notCompletedCourseId='.$course->public_id;

        $this->assertSame(self::ids($registrant), $this->listedIds($as, $all, 'search='.rawurlencode($registrant->display_name).'&'.$notCompleted), 'A registrant is found.');
        $this->assertSame(self::ids($waiting), $this->listedIds($as, $all, 'search='.rawurlencode($waiting->display_name).'&'.$notCompleted), 'A member not completed is found.');
        $this->assertSame([], $this->listedIds($as, $all, 'search='.rawurlencode($nonmember->display_name).'&'.$notCompleted), 'A nonmember not registered is not.');
        $this->assertSame(self::ids($waiting, $registrant), $this->listedIds($as, $all, $notCompleted.'&sort=-createdAt'), 'Those not completed, newest first.');
    }

    /**
     * The list and a person's place in it, each kept to a coming registration.
     *
     * @param  Person  $someone  The person whose place is read.
     * @return list<string>
     */
    private function paths(Person $someone): array
    {
        return ['/api/v1/people?hasComingRegistration=true', '/api/v1/people/'.$someone->public_id.'/neighbors?hasComingRegistration=false'];
    }

    /**
     * The refusals for a missing permission counted against a caller (SEC-28).
     *
     * @param  string  $subject  The caller as the log names them.
     */
    private function refusalsCountedFor(string $subject): int
    {
        return (int) DB::table('security_events')->where('type', 'permissionRefused')->where('subject', $subject)->sum('count');
    }
}
