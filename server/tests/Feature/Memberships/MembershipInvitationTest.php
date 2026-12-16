<?php

declare(strict_types=1);

namespace Tests\Feature\Memberships;

use App\Contracts\Notifications\Notifier;
use App\Contracts\People\HouseholdRepository;
use App\Contracts\People\SignInAddressRepository;
use App\Enums\Catalogue\HookName;
use App\Jobs\Memberships\SendPlanPeopleNotice;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Services\Memberships\PlanPeopleNotices;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\FakeActorContext;
use Tests\Support\FirstParty\MarkedFrontends;
use Tests\Support\SignInPages\RecordingNotifier;

/**
 * readMembershipInvitation and setMembershipInvitationResponse (docs/design.md MEM-2, D271, AGE-1, PRM-10,
 * SEC-32): the invitation's link reads it and answers it once. Accepting gives the place to the person who signs
 * in with the address, or to a new person made from the legal name with the address confirmed and their set-up link
 * asked for; declining frees the place. The date of birth given is held to the age group invited in and to the
 * one on record. A person on a plan already, or who holds a membership an admin gave them, is refused. The payer
 * is told the answer.
 */
final class MembershipInvitationTest extends PlanPeopleTestCase
{
    public function test_the_link_reads_the_invitation_and_nothing_else(): void
    {
        [$membership, $payer, $as] = $this->familyOfOne();
        $email = $this->address();
        $id = $this->invite($membership, $as, $email);
        $link = $this->linkToken($id);

        $read = $this->callOperation('GET', $this->invitationPath($id), headers: $link)->assertStatus(200)
            ->assertJsonPath('id', $id)->assertJsonPath('membershipId', $membership->public_id)->assertJsonPath('payer.name', $payer->display_name)
            ->assertJsonPath('state', 'pending')->assertJsonPath('email', $email)->assertJsonPath('legalName', 'Robin Example')->assertJsonMissingPath('firstName')->assertJsonPath('ageBand', 18);
        $this->assertSame('no-store', $read->headers->get('Cache-Control'));
        $this->callOperation('GET', '/api/v1/memberships/'.$membership->public_id, headers: $link)->assertStatus(403);
        $this->callOperation('GET', $this->invitationPath($this->unknownId()->value), headers: $link)->assertStatus(403);
        $this->callOperation('GET', $this->invitationPath($id), headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->accept($id, ['dateOfBirth' => '1990-01-01', 'unusedPart' => 'refund'], $link)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->accept($id, [], $link)->assertStatus(400)->assertJsonPath('error.fields.dateOfBirth', 'Give your date of birth to accept.');
    }

    public function test_the_invitation_goes_to_the_address_with_its_link_and_carries_nothing_the_payer_typed(): void
    {
        $notifier = new RecordingNotifier;
        $this->swap(Notifier::class, $notifier);
        $this->app->make(MarkedFrontends::class)->onFile('https://members.example.org');
        [$membership, , $as] = $this->familyOfOne();
        $email = $this->address();
        $id = $this->invite($membership, $as, $email);

        $this->sendNotices($id);

        $sent = $notifier->to(PlanPeopleNotices::INVITED, $email);
        $this->assertCount(1, $sent);
        $words = implode(' ', $sent[0]->values());
        $this->assertStringNotContainsString('Robin', $words, 'An address nobody proved is sent nothing a person typed.');
        $this->assertSame(1, preg_match('#https://members\.example\.org/membership-invitation\?link=([^\s&]+)#', $words, $found));
        $secret = rawurldecode($found[1] ?? '');
        $exchanged = $this->callOperationFromRead('POST', '/api/v1/linkSessions', ['secret' => $secret])->assertStatus(201);
        $this->callOperation('GET', $this->invitationPath($id), headers: ['Authorization' => 'Bearer '.$exchanged->json('token')])->assertStatus(200)->assertJsonPath('state', 'pending');

        $this->cancelInvitation($id, $as)->assertStatus(204);
        $this->sendNotices($id);
        $this->assertCount(1, $notifier->to(PlanPeopleNotices::INVITED, $email), 'An invitation canceled before its notice went is not sent.');
        $this->callOperationFromRead('POST', '/api/v1/linkSessions', ['secret' => $secret])->assertStatus(401)->assertJsonPath('error.code', 'linkRefused');
    }

    public function test_accepting_makes_a_new_person_with_the_address_confirmed_and_their_link_asked_for_and_tells_the_payer(): void
    {
        [$membership, , $as] = $this->familyOfOne();
        $email = $this->address();
        $id = $this->invite($membership, $as, $email);
        $link = $this->linkToken($id);
        $born = $this->people->bornYearsAgo(30)->format('Y-m-d');

        $this->accept($id, ['dateOfBirth' => $born], $link)->assertStatus(200)->assertJsonPath('state', 'accepted');

        $invitation = $this->invitation($id);
        $person = $this->stored(Person::class)->whereKey($invitation->person_id)->sole();
        $this->assertSame(['Robin Example', 'Robin Example', $born], [$person->legal_name, $person->display_name, $person->date_of_birth], 'The person made has the legal name given, and a display name that is a copy of it.');
        $address = $this->app->make(SignInAddressRepository::class)->findForPerson($person);
        $this->assertSame($email, $address?->value);
        $this->assertNotNull($address->confirmed_at, 'The invitation\'s link proved the address.');
        $this->assertContains($person->public_id, $this->setUpLinksQueued());
        $place = $this->app->make(HouseholdRepository::class)->findMember($person);
        $this->assertSame([$this->membershipNow($membership)->household_id, 18, $membership->person_id], [$place?->household_id, $place?->added_as_age_band, $place?->added_by_person_id]);
        $this->assertContains([PlanPeopleNotices::ACCEPTED, $id], $this->noticesQueued());
        $this->assertContains($person->public_id, array_column($this->announced(HookName::MembershipStarted, $membership->public_id), 'personId'));
        $this->callOperation('GET', '/api/v1/memberships/'.$membership->public_id, headers: $as)->assertStatus(200)
            ->assertJsonPath('people.0.person.id', $person->public_id)->assertJsonPath('people.0.state', 'linkSent')->assertJsonPath('invitations', []);

        $this->decline($id, $link)->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
    }

    public function test_accepting_gives_the_place_to_the_person_who_signs_in_with_the_address_and_writes_a_date_of_birth_they_lacked(): void
    {
        [$membership, , $as] = $this->familyOfOne();
        $onFile = $this->people->withSignIn();
        DB::transaction(static function () use ($onFile): void {
            $onFile->date_of_birth = null;
            $onFile->save();
        });
        $email = (string) $this->app->make(SignInAddressRepository::class)->findForPerson($onFile)?->value;
        $id = $this->invite($membership, $as, $email);
        $born = $this->people->bornYearsAgo(40)->format('Y-m-d');
        $people = $this->stored(Person::class)->count();

        $this->accept($id, ['dateOfBirth' => $born], $this->linkToken($id))->assertStatus(200)->assertJsonPath('state', 'accepted');

        $this->assertSame($onFile->id, $this->invitation($id)->person_id);
        $this->assertSame($people, $this->stored(Person::class)->count(), 'Nobody new is made.');
        $this->assertSame($born, $this->stored(Person::class)->whereKey($onFile->id)->value('date_of_birth'));
        $this->assertSame($this->membershipNow($membership)->household_id, $this->app->make(HouseholdRepository::class)->findMember($onFile)?->household_id);
        $this->assertNotContains($onFile->public_id, $this->setUpLinksQueued(), 'A person who signs in already is sent no set-up link.');
        $this->assertContains([HookName::PersonUpdated, $onFile->public_id], array_map(static fn (array $hook): array => [$hook[0], $hook[1]['personId'] ?? null], $this->hooks->announced));
    }

    public function test_accepting_confirms_the_address_of_the_person_on_file_who_signs_in_with_it(): void
    {
        [$membership, , $as] = $this->familyOfOne();
        $onFile = $this->people->person();
        $email = $this->address();
        $this->app->make(SignInAddressRepository::class)->setFirstAddress($onFile, $email);
        $this->assertNull($this->app->make(SignInAddressRepository::class)->findForPerson($onFile)?->confirmed_at, 'Nobody has confirmed the address yet.');
        $id = $this->invite($membership, $as, $email);

        $this->accept($id, ['dateOfBirth' => (string) $onFile->date_of_birth], $this->linkToken($id))->assertStatus(200)->assertJsonPath('state', 'accepted');

        $this->assertSame($onFile->id, $this->invitation($id)->person_id);
        $this->assertNotNull($this->app->make(SignInAddressRepository::class)->findForPerson($onFile)?->confirmed_at, 'The invitation\'s link proved the address, as it does for a new person.');
    }

    public function test_declining_frees_the_place_tells_the_payer_and_the_link_then_stops(): void
    {
        [$membership, , $as] = $this->familyOfOne(2);
        $id = $this->invite($membership, $as, $this->address());
        $link = $this->linkToken($id);
        $this->add($membership, $this->person(0), $as)->assertStatus(409)->assertJsonPath('error.code', 'householdFull');

        $this->decline($id, $link)->assertStatus(200)->assertJsonPath('state', 'declined');

        $this->assertContains([PlanPeopleNotices::DECLINED, $id], $this->noticesQueued());
        $this->callOperation('GET', '/api/v1/memberships/'.$membership->public_id, headers: $as)->assertStatus(200)->assertJsonPath('invitations.0.state', 'declined');
        $this->callOperation('GET', $this->invitationPath($id), headers: $link)->assertStatus(401);
        $this->add($membership, $this->person(0), $as)->assertStatus(200);
    }

    public function test_a_date_of_birth_outside_the_age_group_or_unlike_the_one_on_record_is_refused(): void
    {
        [$membership, , $as] = $this->familyOfOne();
        $id = $this->invite($membership, $as, $this->address());
        $link = $this->linkToken($id);

        $this->accept($id, ['dateOfBirth' => $this->people->bornYearsAgo(16)->format('Y-m-d')], $link)
            ->assertStatus(422)->assertJsonPath('error.code', 'ageBandMismatch')->assertJsonPath('error.fields.dateOfBirth', 'Not in the age group you were invited in.');
        $this->assertNull($this->invitation($id)->accepted_at);

        $onFile = $this->people->withSignIn(50);
        $email = (string) $this->app->make(SignInAddressRepository::class)->findForPerson($onFile)?->value;
        $other = $this->invite($membership, $as, $email);
        $this->accept($other, ['dateOfBirth' => $this->people->bornYearsAgo(30)->format('Y-m-d')], $this->linkToken($other))
            ->assertStatus(409)->assertJsonPath('error.code', 'dateOfBirthConflict');
        $this->assertNull($this->app->make(HouseholdRepository::class)->findMember($onFile));
        $this->accept($other, ['dateOfBirth' => (string) $onFile->date_of_birth], $this->linkToken($other))->assertStatus(200);
    }

    public function test_a_person_on_a_plan_already_or_who_holds_a_membership_an_admin_gave_is_refused(): void
    {
        [$membership, , $as] = $this->familyOfOne();
        $family = $this->fixture->family();
        $onPlan = $family['adult'];
        $this->app->make(SignInAddressRepository::class)->setFirstAddress($onPlan, $onPlanAddress = $this->address());
        $id = $this->invite($membership, $as, $onPlanAddress);
        $this->accept($id, ['dateOfBirth' => (string) $onPlan->date_of_birth], $this->linkToken($id))->assertStatus(409)->assertJsonPath('error.code', 'householdConflict');

        $own = $this->fixture->assigned($this->people->person());
        $holder = $this->stored(Person::class)->whereKey($own->person_id)->sole();
        $this->app->make(SignInAddressRepository::class)->setFirstAddress($holder, $ownAddress = $this->address());
        $paying = $this->invite($membership, $as, $ownAddress);
        $this->accept($paying, ['dateOfBirth' => (string) $holder->date_of_birth, 'refundAmount' => ['amount' => 0, 'currency' => 'USD']], $this->linkToken($paying))
            ->assertStatus(409)->assertJsonPath('error.code', 'alreadyMember')
            ->assertJsonPath('error.message', 'You can\'t take this place while you hold a membership an admin gave you. Ask an admin to end it, then accept.');
        $this->assertNull($this->invitation($paying)->accepted_at);
        $this->assertNull($this->app->make(HouseholdRepository::class)->findMember($holder));
    }

    /**
     * Run the queued notices about one invitation, as the worker does.
     *
     * @param  string  $id  The invitation's id.
     */
    private function sendNotices(string $id): void
    {
        foreach ($this->queued(SendPlanPeopleNotice::class) as $job) {
            if ($job->recordId === $id) {
                $this->actors->actingAs(FakeActorContext::job('queuedJob:sendPlanPeopleNotice'), function () use ($job): bool {
                    $job->handle($this->app->make(PlanPeopleNotices::class));

                    return true;
                });
            }
        }
    }

    /**
     * Invite an adult as the payer, and give the invitation's id.
     *
     * @param  Membership  $membership  The membership.
     * @param  array<string, string>  $as  The payer's headers.
     * @param  string  $email  The address.
     */
    private function invite(Membership $membership, array $as, string $email): string
    {
        $response = $this->add($membership, $this->person(18, $email), $as)->assertStatus(200);
        foreach ((array) $response->json('invitations') as $invitation) {
            if (is_array($invitation) && $invitation['email'] === $email) {
                return (string) $invitation['id'];
            }
        }
        $this->fail('The invitation is not in the answer.');
    }

    /**
     * Accept an invitation.
     *
     * @param  string  $id  The invitation's id.
     * @param  array<string, mixed>  $body  What accepting sends.
     * @param  array<string, string>  $link  The link's headers.
     * @return TestResponse<Response>
     */
    private function accept(string $id, array $body, array $link): TestResponse
    {
        return $this->callOperationFromRead('POST', $this->invitationPath($id).'/accept', $body, $link);
    }

    /**
     * Decline an invitation.
     *
     * @param  string  $id  The invitation's id.
     * @param  array<string, string>  $link  The link's headers.
     * @return TestResponse<Response>
     */
    private function decline(string $id, array $link): TestResponse
    {
        return $this->callOperationFromRead('POST', $this->invitationPath($id).'/decline', null, $link);
    }
}
