<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\People\HouseholdRepository;
use App\Models\People\Household;
use App\Models\People\Person;

/**
 * The registrations of the people on a family account (docs/design.md PRM-15, D142, D187, SEC-10): an
 * adult on the account, its payer or another adult, reads the registrations of everyone on it; a person
 * under 18 on it reads nobody else's, which is answered as not found, as a person outside the account's is.
 */
final class FamilyAccountRegistrationsTest extends RegistrationsTestCase
{
    public function test_another_adult_on_the_account_lists_and_reads_the_payers_registrations(): void
    {
        ['payer' => $payer, 'adult' => $adult] = $this->account();
        $registration = $this->registrations->registered($this->membersClass(), $payer)->registrations[0];
        [, $as] = $this->signedIn(person: $adult);

        $this->callOperation('GET', '/api/v1/people/'.$payer->public_id.'/eventRegistrations', headers: $as)->assertStatus(200)
            ->assertHeader('Cache-Control', 'no-store')->assertJsonPath('items.0.id', $registration->public_id)->assertJsonCount(1, 'items');
        $this->callOperation('GET', '/api/v1/eventRegistrations/'.$registration->public_id, headers: $as)->assertStatus(200)
            ->assertHeader('Cache-Control', 'no-store')->assertJsonPath('id', $registration->public_id);
    }

    public function test_the_payer_lists_the_registrations_of_the_others_on_the_account(): void
    {
        ['payer' => $payer, 'adult' => $adult, 'child' => $child] = $this->account();
        [, $as] = $this->signedIn(person: $payer);

        $this->callOperation('GET', '/api/v1/people/'.$adult->public_id.'/eventRegistrations', headers: $as)->assertStatus(200);
        $this->callOperation('GET', '/api/v1/people/'.$child->public_id.'/eventRegistrations', headers: $as)->assertStatus(200);
    }

    public function test_a_person_under_18_on_the_account_reads_nobody_elses_registrations(): void
    {
        ['payer' => $payer, 'adult' => $adult, 'child' => $child] = $this->account();
        $registration = $this->registrations->registered($this->membersClass(), $payer)->registrations[0];
        [, $as] = $this->signedIn(person: $child);

        $unknown = $this->callOperation('GET', '/api/v1/eventRegistrations/'.$this->unknownId()->value, headers: $as)->assertStatus(403);
        $this->callOperation('GET', '/api/v1/eventRegistrations/'.$registration->public_id, headers: $as)->assertStatus(403)->assertJsonPath('error', $unknown->json('error'));
        $this->callOperation('GET', '/api/v1/people/'.$payer->public_id.'/eventRegistrations', headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/people/'.$adult->public_id.'/eventRegistrations', headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/people/'.$child->public_id.'/eventRegistrations', headers: $as)->assertStatus(200);
    }

    public function test_an_adult_outside_the_account_reads_none_of_its_registrations(): void
    {
        ['payer' => $payer] = $this->account();
        $registration = $this->registrations->registered($this->membersClass(), $payer)->registrations[0];
        [, $as] = $this->signedIn(person: $this->member());

        $this->callOperation('GET', '/api/v1/people/'.$payer->public_id.'/eventRegistrations', headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/eventRegistrations/'.$registration->public_id, headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    /**
     * A family account: a member who pays, another adult and a person of 14 on it, each with a sign-in.
     *
     * @return array{household: Household, payer: Person, adult: Person, child: Person}
     */
    private function account(): array
    {
        $payer = $this->member();
        $adult = $this->people->withSignIn(35);
        $child = $this->people->withSignIn(14);
        $households = $this->app->make(HouseholdRepository::class);
        $household = $households->create($payer);
        $this->assertInstanceOf(Household::class, $household);
        $this->assertTrue($households->add($household, $adult));
        $this->assertTrue($households->add($household, $child));

        return ['household' => $household, 'payer' => $payer, 'adult' => $adult, 'child' => $child];
    }
}
