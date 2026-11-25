<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\People\Households;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\Activity\ListPersonActivityRequest;
use App\Http\Requests\Registrations\ListPersonEventRegistrationsRequest;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\SecondFactor\SecondFactorService;
use App\Support\Refusal;
use Illuminate\Testing\TestResponse;
use PragmaRX\Google2FA\Google2FA;
use Symfony\Component\HttpFoundation\Response;

/**
 * Who reads a person's registrations (docs/design.md ADM-2, POR-8, PRM-15, D142): a role at the view
 * level of events reads every person's, as a list, one by one, and as the registration lines of their
 * activity; an admin without it reads none of them, each answered as a person or a registration that
 * is not there; the person, their guardian and an adult on their family account read them as before; an
 * integration key that holds the permission reads them; and an admin's personal token reads as its
 * person. The clock stands still at the test's noon.
 */
final class RegistrationViewPermissionTest extends AttendanceTestCase
{
    /**
     * Call an operation, as the base class does, forgetting the form requests of the lists after it.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        $response = parent::callOperation($method, $uri, $body, $headers);
        $this->app->forgetInstance(ListPersonEventRegistrationsRequest::class);
        $this->app->forgetInstance(ListPersonActivityRequest::class);

        return $response;
    }

    public function test_an_admin_at_the_view_level_of_events_reads_another_persons_registrations_and_their_activity_lines(): void
    {
        $person = $this->member(null);
        $registration = $this->registered($this->aClass(), $person);
        [, $as] = $this->signedIn([Permission::EventsEventRegistrationView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MembersActivityView], person: $this->member(null));

        $this->assertReads($as, $person, $registration);
    }

    public function test_an_admin_without_the_view_level_of_events_reads_none_of_them(): void
    {
        $person = $this->member(null);
        $registration = $this->registered($this->aClass(), $person);
        [, $as] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MembersActivityView], person: $this->member(null));

        $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/eventRegistrations', headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/eventRegistrations/'.$registration->public_id, headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $activity = $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/activity', headers: $as)->assertStatus(200);
        $this->assertNotContains('registration', (array) $activity->json('offeredTypes'));
        $this->assertNotContains('registration', array_column((array) $activity->json('items'), 'type'));
    }

    public function test_the_person_their_guardian_and_an_adult_on_their_family_account_read_them_as_before(): void
    {
        $person = $this->member(null);
        $own = $this->registered($this->aClass(), $person);
        ['guardian' => $guardian, 'minor' => $child] = $this->people->guardianAndMinor(15);
        $this->signAgreement($guardian);
        $this->signAgreement($child, $guardian);
        $forEveryone = $this->events->twoPriceClass($this->ground->area(), $this->category, $this->ground->twoPriceCourse($this->money(0), $this->money(0), $this->money(0)), $this->at(4));
        $childs = $this->registrations->registered($forEveryone, $child, [], $guardian)->registrations[0];
        $adult = $this->people->withSignIn(35);
        $households = $this->app->make(Households::class);
        $household = $households->create($person);
        $this->assertInstanceOf(Household::class, $household);
        $this->assertTrue($households->add($household, $adult));

        foreach ([[$person, $person, $own], [$guardian, $child, $childs], [$adult, $person, $own]] as [$reader, $of, $registration]) {
            $as = $this->signedIn(person: $reader)[1];
            $listed = $this->callOperation('GET', '/api/v1/people/'.$of->public_id.'/eventRegistrations', headers: $as)->assertStatus(200);
            $this->assertSame([$registration->public_id], array_column((array) $listed->json('items'), 'id'));
            $this->callOperation('GET', '/api/v1/eventRegistrations/'.$registration->public_id, headers: $as)->assertStatus(200);
        }
    }

    public function test_an_integration_key_that_holds_the_permission_reads_them(): void
    {
        $person = $this->member(null);
        $registration = $this->registered($this->aClass(), $person);
        [, $admin] = $this->signedIn([Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace, Permission::ReportsReportRunExportPersonalData, Permission::EventsEventRegistrationView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MembersActivityView], person: $this->member(null));
        $made = $this->callOperation('POST', '/api/v1/integrationKeys', [
            'name' => 'Key '.$this->ids->next()->value,
            'permissions' => [Permission::EventsEventRegistrationView->value, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView->value, Permission::MembersActivityView->value],
            'expiresAt' => now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z'),
        ], $admin);
        $this->assertSame(201, $made->getStatusCode(), (string) $made->getContent());

        $this->assertReads(['MH-Integration-Key' => (string) $made->json('key')], $person, $registration);
    }

    public function test_an_admins_personal_token_reads_them_as_its_person(): void
    {
        $person = $this->member(null);
        $registration = $this->registered($this->aClass(), $person);
        [, $as] = $this->signedInWithPersonalToken([Permission::EventsEventRegistrationView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MembersActivityView], $this->withFactor());

        $this->assertReads($as, $person, $registration);
    }

    /**
     * An admin with a second factor set up, so the powers of their roles are live through a personal token.
     */
    private function withFactor(): Person
    {
        $person = $this->people->withSignIn();
        $factors = $this->app->make(SecondFactorService::class);
        $secret = $factors->newAuthenticator($person)->secret;
        $this->assertNotInstanceOf(Refusal::class, $factors->setUpAuthenticator($person, 'Phone', $secret, $this->app->make(Google2FA::class)->getCurrentOtp($secret)));

        return $person;
    }

    /**
     * Hold that a caller reads a person's one registration as a list, alone, and as a line of their activity.
     *
     * @param  array<string, string>  $as  The caller's headers.
     * @param  Person  $person  The person.
     * @param  Registration  $registration  Their one registration.
     */
    private function assertReads(array $as, Person $person, Registration $registration): void
    {
        $listed = $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/eventRegistrations', headers: $as);
        $this->assertSame(200, $listed->getStatusCode(), (string) $listed->getContent());
        $this->assertSame([$registration->public_id], array_column((array) $listed->json('items'), 'id'));
        $this->callOperation('GET', '/api/v1/eventRegistrations/'.$registration->public_id, headers: $as)->assertStatus(200)->assertJsonPath('id', $registration->public_id);
        $activity = $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/activity?types=registration', headers: $as)->assertStatus(200);
        $this->assertContains('registration', (array) $activity->json('offeredTypes'));
        $this->assertSame([['registration', 'registered', $registration->public_id]], array_map(static fn (array $line): array => [$line['type'], $line['what'], $line['recordId']], (array) $activity->json('items')));
    }
}
