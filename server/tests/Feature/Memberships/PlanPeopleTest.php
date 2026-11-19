<?php

declare(strict_types=1);

namespace Tests\Feature\Memberships;

use App\Contracts\Notifications\Notifier;
use App\Contracts\People\Households;
use App\Contracts\People\PlanChildren;
use App\Contracts\People\SignInAddresses;
use App\Contracts\SignIn\SinglePurposeLinks;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Jobs\SignInPages\SendSetUpLink;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\Memberships\MembershipInvitation;
use App\Models\People\ContactPoint;
use App\Models\People\Guardianship;
use App\Models\People\HouseholdMember;
use App\Models\People\Person;
use App\Models\People\SignInAddressChange;
use App\Services\Memberships\PlanPeopleNotices;
use App\Support\Memberships\PlanPeopleSettings;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeActorContext;
use Tests\Support\SignInPages\RecordingNotifier;

/**
 * addMembershipPerson, removeMembershipPerson, sendMembershipPersonSetUpLink and cancelMembershipInvitation, and
 * what a membership's read gains (docs/design.md MEM-2, D124, D271, D273, AGE-1, AGE-8, R166, SEC-10, SEC-16):
 * the payer adds a child, who is on the plan at once with the payer as guardian, or invites an adult, whose
 * invitation holds a place; asks for a set-up link again; takes a person off; and cancels an invitation. No
 * money moves. An answer is alike whatever the address. Another person's membership, and another adult on the
 * account, are answered not found. Only the payer and an admin are given the plan's people and invitations.
 */
final class PlanPeopleTest extends PlanPeopleTestCase
{
    /** The tables of the ledger, which no act here writes. */
    private const array LEDGER_TABLES = ['invoices', 'invoice_lines', 'payments', 'credits', 'refunds'];

    public function test_a_child_is_on_the_plan_at_once_with_the_payer_as_guardian_and_their_link_asked_for(): void
    {
        [$membership, $payer, $as] = $this->familyOfOne();
        $ledger = $this->ledgerRows();
        $email = $this->address();

        $response = $this->add($membership, $this->person(0, $email), $as);

        $response->assertStatus(200)->assertJsonCount(1, 'people')->assertJsonPath('people.0.person.name', 'Robin Example')
            ->assertJsonPath('people.0.ageBand', 0)->assertJsonPath('people.0.state', 'linkSent')->assertJsonPath('invitations', []);
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame([], $this->reauthentications->asked, 'The payer is asked no reauthentication.');
        $child = $this->stored(Person::class)->where('public_id', $response->json('people.0.person.id'))->sole();
        $this->assertSame(['Robin Example', 'Robin Example'], [$child->legal_name, $child->display_name], 'The name given is the child\'s legal name, and their display name is a copy of it.');
        $this->assertNull($child->date_of_birth, 'A child is never given an age from the band.');
        $stored = $this->membershipNow($membership);
        $this->assertNotNull($stored->household_id, 'The first person added makes the household, which the membership covers.');
        $place = $this->stored(HouseholdMember::class)->where('person_id', $child->id)->whereNull('last_day')->sole();
        $this->assertSame([$stored->household_id, 0, $payer->id], [$place->household_id, $place->added_as_age_band, $place->added_by_person_id]);
        $this->assertSame([$payer->id], $this->guardiansOf($child), 'The payer is the child\'s guardian, which counts once their date of birth is recorded.');
        $address = $this->app->make(SignInAddresses::class)->of($child);
        $this->assertSame($email, $address?->value);
        $this->assertNull($address->confirmed_at);
        $this->assertContains($child->public_id, $this->setUpLinksQueued());
        $this->assertSame([$child->public_id], array_column($this->announced(HookName::MembershipStarted, $membership->public_id), 'personId'), 'A child put on the plan is announced as joining announces a new member.');
        $this->assertContains([HookName::PersonCreated, $child->public_id], array_map(static fn (array $hook): array => [$hook[0], $hook[1]['personId'] ?? null], $this->hooks->announced));
        $this->assertSame($ledger, $this->ledgerRows(), 'Adding a person moves no money.');

        $quiet = $this->add($membership, ['legalName' => 'Sam Example', 'ageBand' => 16], $as)->assertStatus(200);
        $this->assertSame(['linkSent', 'added'], array_column($quiet->json('people'), 'state'), 'A child given no address is sent nothing.');
    }

    public function test_a_child_awaits_a_sign_in_until_their_first_and_a_person_the_move_brought_never_does(): void
    {
        [$membership, , $as] = $this->familyOfOne();
        $id = $this->add($membership, $this->person(0, $this->address()), $as)->assertStatus(200)->json('people.0.person.id');
        $child = $this->stored(Person::class)->where('public_id', $id)->sole();
        $children = $this->app->make(PlanChildren::class);

        $this->assertTrue($children->awaitsSignIn($child));
        $this->callers->signedIn($child);
        $this->assertFalse($children->awaitsSignIn($child), 'Once they have signed in they are a member like any other.');

        $brought = $this->fixture->family()['minor'];
        $this->assertFalse($children->awaitsSignIn($brought), 'A person who came onto a plan otherwise, as from the old system, is not held to it.');
        $read = $this->callOperation('GET', '/api/v1/memberships/'.$membership->public_id, headers: $as)->assertStatus(200);
        $this->assertSame('signedIn', $read->json('people.0.state'));
    }

    public function test_an_adult_is_invited_their_invitation_holds_a_place_and_asking_again_sends_it_again_with_a_new_time(): void
    {
        [$membership, , $as] = $this->familyOfOne(2);
        $email = $this->address();

        $first = $this->add($membership, $this->person(18, $email), $as)->assertStatus(200)
            ->assertJsonPath('people', [])->assertJsonCount(1, 'invitations')->assertJsonPath('invitations.0.state', 'pending')
            ->assertJsonPath('invitations.0.email', $email)->assertJsonPath('invitations.0.ageBand', 18);
        $id = (string) $first->json('invitations.0.id');
        $expires = $this->invitation($id)->expires_at;
        $this->assertSame(PlanPeopleSettings::DEFAULT_INVITATION_SECONDS, (int) $expires->getTimestamp() - $this->invitation($id)->created_at->getTimestamp());

        $this->travel(1)->hours();
        $this->add($membership, $this->person(18, strtoupper($email)), $as)->assertStatus(200)->assertJsonCount(1, 'invitations')->assertJsonPath('invitations.0.id', $id);
        $this->assertTrue($this->invitation($id)->expires_at > $expires, 'An address invited before is sent its invitation again, with a new time.');
        $this->assertCount(2, array_filter($this->noticesQueued(), static fn (array $notice): bool => $notice === [PlanPeopleNotices::INVITED, $id]));

        $this->add($membership, $this->person(18, $this->address()), $as)->assertStatus(409)->assertJsonPath('error.code', 'householdFull');
        $this->add($membership, $this->person(0), $as)->assertStatus(409)->assertJsonPath('error.code', 'householdFull');
        $this->assertSame(1, $this->stored(MembershipInvitation::class)->where('membership_id', $membership->id)->count());
    }

    public function test_what_is_refused_a_band_that_starts_none_an_adult_with_no_address_and_an_address_of_ones_own(): void
    {
        [$membership, $payer, $as] = $this->familyOfOne();
        $own = (string) $this->app->make(SignInAddresses::class)->of($payer)?->value;

        $this->add($membership, $this->person(5), $as)->assertStatus(422)->assertJsonPath('error.code', 'ageBandUnknown')->assertJsonPath('error.fields.ageBand', 'Choose one of the age groups.');
        $this->add($membership, $this->person(18), $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonPath('error.fields.email', 'An adult is invited by their email address.');
        $this->add($membership, $this->person(0, $own), $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonPath('error.fields.email', 'Give the person\'s own email address, not yours.');
        $this->add($membership, [...$this->person(), 'nickname' => 'Robbie'], $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->add($membership, ['legalName' => '', 'ageBand' => 0], $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->add($membership, ['legalName' => "Robin\nExample", 'ageBand' => 0], $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => ['legalName']]]);
        $this->assertNull($this->membershipNow($membership)->household_id, 'Nothing refused is written.');
        $this->assertSame(0, $this->stored(MembershipInvitation::class)->where('membership_id', $membership->id)->count());
    }

    public function test_an_answer_is_alike_for_an_address_on_file_and_one_unknown(): void
    {
        $taken = $this->people->withSignIn();
        $takenAddress = (string) $this->app->make(SignInAddresses::class)->of($taken)?->value;
        $adds = [];
        $again = [];
        $links = [];
        $holds = [];
        foreach ([$takenAddress, $this->address()] as $email) {
            [$membership, , $as] = $this->familyOfOne();
            $before = count($this->setUpLinksQueued());
            $response = null;
            $writes = $this->writesOf(function () use ($membership, $email, $as, &$response): void {
                $response = $this->add($membership, $this->person(0, $email), $as);
            });
            $this->assertInstanceOf(TestResponse::class, $response);
            $adds[] = [$response->getStatusCode(), self::shapeOf((array) $response->json()), $response->headers->get('Cache-Control'), $writes];
            $id = (string) $response->json('people.0.person.id');
            $child = $this->stored(Person::class)->where('public_id', $id)->sole();
            $holds[] = $this->app->make(SignInAddresses::class)->of($child)?->value;
            // The payer presses Send again with the email left empty, as the form says to.
            $sent = null;
            $writes = $this->writesOf(function () use ($membership, $id, $as, &$sent): void {
                $sent = $this->callOperation('POST', $this->peoplePath($membership).'/'.$id.'/setUpLinks', [], $as);
            });
            $this->assertInstanceOf(TestResponse::class, $sent);
            $again[] = [$sent->getStatusCode(), self::shapeOf((array) $sent->json()), $writes];
            $links[] = count($this->setUpLinksQueued()) - $before;
        }

        $this->assertSame(200, $adds[0][0]);
        // An address given is recorded as a change of the child's sign-in address, one row with its audit entry,
        // which nothing true stands in for where none is given; every other write is the same.
        $adds[1][3] = self::lessOneRecord($adds[1][3], 'sign_in_address_changes');
        $this->assertSame($adds[0], $adds[1], 'The payer is answered the same whatever the address, and the same is written.');
        $this->assertSame(200, $again[0][0]);
        $this->assertSame($again[0], $again[1], 'Asking again with no address is answered and written the same whatever the address given before (SEC-16).');
        $this->assertSame([2, 2], $links, 'The same job is pushed either way; the worker sends nothing where the child has no address.');
        $this->assertNull($holds[0], 'An address another record signs in with is not given to the child.');
        $this->assertNotNull($holds[1]);
    }

    public function test_a_second_address_is_refused_in_either_order_alike_whether_or_not_it_is_on_file(): void
    {
        $notifier = new RecordingNotifier;
        $this->app->instance(Notifier::class, $notifier);
        $taken = (string) $this->app->make(SignInAddresses::class)->of($this->people->withSignIn())?->value;
        $kept = [];
        foreach (['tested first', 'tested second'] as $order) {
            $seen = [];
            foreach ([$taken, $this->address()] as $tested) {
                // The payer's own mailbox, given to the child before or after the address tested.
                $mailbox = $this->address();
                [$first, $second] = $order === 'tested first' ? [$tested, $mailbox] : [$mailbox, $tested];
                [$membership, , $as] = $this->familyOfOne();
                $id = (string) $this->add($membership, $this->person(0, $first), $as)->assertStatus(200)->json('people.0.person.id');
                $child = $this->stored(Person::class)->where('public_id', $id)->sole();
                $links = count($this->setUpLinksQueued());
                $hooks = count($this->hooks->announced);
                $sent = null;
                $writes = $this->writesOf(function () use ($membership, $id, $second, $as, &$sent): void {
                    $sent = $this->callOperation('POST', $this->peoplePath($membership).'/'.$id.'/setUpLinks', ['email' => $second], $as);
                });
                $this->assertInstanceOf(TestResponse::class, $sent);
                $this->sendSetUpLinks($id);
                $seen[] = [
                    $sent->getStatusCode(), self::shapeOf((array) $sent->json()), $writes,
                    count($this->setUpLinksQueued()) - $links,
                    array_map(static fn (array $hook): string => $hook[0]->value, array_slice($this->hooks->announced, $hooks)),
                    count(array_filter($notifier->sent, static fn (array $message): bool => $message['target']->recipient->email === $mailbox)),
                ];
                $kept[] = [$second, $this->app->make(SignInAddresses::class)->of($child)?->value];
            }

            $this->assertSame($seen[0], $seen[1], "Answered, written, queued, announced and sent to the payer's mailbox alike, with the address {$order}.");
            $this->assertSame(400, $seen[0][0], $order);
        }
        foreach ($kept as [$second, $holds]) {
            $this->assertNotSame($second, $holds, 'An address is given once.');
        }
    }

    public function test_the_payer_gives_no_address_to_an_adult_on_the_plan(): void
    {
        $family = $this->fixture->family();
        $membership = $family['membership'];
        $adult = $family['adult'];
        [, $as] = $this->signedIn(person: $family['payer']);
        [, $asAdmin] = $this->signedIn(self::ADMIN);
        $this->assertNull($this->app->make(SignInAddresses::class)->of($adult), 'The adult, as one brought over from the old system, has never had a sign-in.');
        $points = $this->stored(ContactPoint::class)->where('person_id', $adult->id)->count();
        $path = $this->peoplePath($membership).'/'.$adult->public_id.'/setUpLinks';

        foreach ([$as, $asAdmin] as $caller) {
            $this->callOperation('POST', $path, ['email' => $this->address()], $caller)->assertStatus(400)->assertJsonPath('error.code', 'malformed')
                ->assertJsonPath('error.fields.email', 'Only a child added to the plan is given an email address here. An adult sets their own.');
        }

        $this->assertNull($this->app->make(SignInAddresses::class)->of($adult), 'Nobody on the plan gives an adult an address to sign in with.');
        $this->assertSame($points, $this->stored(ContactPoint::class)->where('person_id', $adult->id)->count());
        $this->assertFalse($this->stored(SignInAddressChange::class)->where('person_id', $adult->id)->exists());
        $this->assertNotContains($adult->public_id, $this->setUpLinksQueued(), 'No link is sent for them.');
        $this->assertNull($this->app->make(Households::class)->placeOf($adult)?->link_asked_at);
    }

    public function test_a_person_taken_off_has_today_as_their_last_day_is_told_and_the_payer_stays(): void
    {
        $family = $this->fixture->family();
        $membership = $family['membership'];
        [, $as] = $this->signedIn(person: $family['payer']);
        $ledger = $this->ledgerRows();
        $path = $this->peoplePath($membership).'/'.$family['adult']->public_id;

        $response = $this->callOperation('DELETE', $path, null, $as)->assertStatus(200);

        $this->assertSame([$family['minor']->public_id], array_column(array_column($response->json('people'), 'person'), 'id'));
        $place = $this->stored(HouseholdMember::class)->where('person_id', $family['adult']->id)->orderByDesc('id')->firstOrFail();
        $this->assertSame($this->fixture->day(0), $place->last_day);
        $this->assertContains([PlanPeopleNotices::REMOVED, $membership->public_id], $this->noticesQueued());
        $this->assertContains([HookName::PersonUpdated, $family['adult']->public_id], array_map(static fn (array $hook): array => [$hook[0], $hook[1]['personId'] ?? null], $this->hooks->announced));
        $this->assertSame($ledger, $this->ledgerRows(), 'Taking a person off moves no money.');

        $this->callOperation('DELETE', $path, null, $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('DELETE', $this->peoplePath($membership).'/'.$family['payer']->public_id, null, $as)->assertStatus(404);
        [, $asAdmin] = $this->signedIn(self::ADMIN);
        $this->callOperation('DELETE', $this->peoplePath($membership).'/'.$family['payer']->public_id, null, $asAdmin)->assertStatus(409)->assertJsonPath('error.code', 'stillDependedOn');
    }

    public function test_a_set_up_link_is_sent_again_to_the_address_given_and_never_to_a_person_who_has_signed_in(): void
    {
        [$membership, , $as] = $this->familyOfOne();
        $id = (string) $this->add($membership, $this->person(), $as)->assertStatus(200)->json('people.0.person.id');
        $child = $this->stored(Person::class)->where('public_id', $id)->sole();
        $path = $this->peoplePath($membership).'/'.$id.'/setUpLinks';

        $this->callOperation('POST', $path, [], $as)->assertStatus(400)->assertJsonPath('error.fields.email', 'Give an email address to send the link to.');
        $email = $this->address();
        $this->callOperation('POST', $path, ['email' => $email], $as)->assertStatus(200)->assertJsonPath('people.0.state', 'linkSent');
        $this->assertSame($email, $this->app->make(SignInAddresses::class)->of($child)?->value);
        $this->callOperation('POST', $path, ['email' => $this->address()], $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed')
            ->assertJsonPath('error.fields.email', 'An email address was given already. To use another, remove this person and add them again.');
        $this->assertSame($email, $this->app->make(SignInAddresses::class)->of($child)->value, 'An address is given once.');
        $this->callOperation('POST', $path, [], $as)->assertStatus(200);
        $this->assertSame($email, $this->app->make(SignInAddresses::class)->of($child)?->value);
        $this->assertCount(2, array_filter($this->setUpLinksQueued(), static fn (string $person): bool => $person === $id), 'Send again goes to the address on record.');

        $this->callers->signedIn($child);
        $this->callOperation('POST', $path, [], $as)->assertStatus(200)->assertJsonPath('people.0.state', 'signedIn');
        $this->assertCount(2, array_filter($this->setUpLinksQueued(), static fn (string $person): bool => $person === $id), 'A person who has signed in is sent nothing.');
        $this->callOperation('POST', $this->peoplePath($membership).'/'.$this->stored(Person::class)->whereKey($membership->person_id)->sole()->public_id.'/setUpLinks', [], $as)->assertStatus(404);
    }

    public function test_an_invitation_is_canceled_its_place_is_free_again_and_its_link_stops(): void
    {
        [$membership, , $as] = $this->familyOfOne(2);
        $id = (string) $this->add($membership, $this->person(18, $this->address()), $as)->assertStatus(200)->json('invitations.0.id');
        $link = $this->linkToken($id);

        $this->callOperation('DELETE', $this->invitationPath($id), null, $as)->assertStatus(204);
        $this->callOperation('DELETE', $this->invitationPath($id), null, $as)->assertStatus(204);

        $this->assertNotNull($this->invitation($id)->canceled_at);
        $this->callOperation('GET', $this->invitationPath($id), headers: $link)->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        $secret = $this->app->make(SinglePurposeLinks::class)->issue(SinglePurposeLinkType::MembershipInvitation, $id);
        $this->assertInstanceOf(Refusal::class, $secret, 'A canceled invitation is given no link.');
        $this->callOperation('GET', '/api/v1/memberships/'.$membership->public_id, headers: $as)->assertStatus(200)->assertJsonPath('invitations', []);
        $this->add($membership, $this->person(18, $this->address()), $as)->assertStatus(200);
    }

    public function test_an_admin_adds_for_the_payer_only_with_a_recent_reauthentication(): void
    {
        [$admin, $as] = $this->signedIn(self::ADMIN);
        [$membership] = $this->familyOfOne();

        $this->reauthentications->given = false;
        $this->add($membership, $this->person(), $as)->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->reauthentications->given = true;
        $response = $this->add($membership, $this->person(), $as)->assertStatus(200)->assertJsonCount(1, 'people');
        $childPath = $this->peoplePath($membership).'/'.$response->json('people.0.person.id');
        $links = count($this->setUpLinksQueued());
        $this->reauthentications->given = false;
        $this->callOperation('POST', $childPath.'/setUpLinks', ['email' => $this->address()], $as)->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->callOperation('DELETE', $childPath, null, $as)->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->assertSame(1, $this->stored(HouseholdMember::class)->where('household_id', $this->membershipNow($membership)->household_id)->where('person_id', '<>', $membership->person_id)->whereNull('last_day')->count(), 'An admin without a recent reauthentication takes nobody off.');
        $this->assertCount($links, $this->setUpLinksQueued(), 'and asks for no link.');
        $this->reauthentications->given = true;

        $child = $this->stored(Person::class)->where('public_id', $response->json('people.0.person.id'))->sole();
        $this->assertSame($admin->id, $this->app->make(Households::class)->placeOf($child)?->added_by_person_id);
        $this->assertSame([$membership->person_id], $this->guardiansOf($child), 'The payer is the guardian, whoever added the child.');
    }

    public function test_the_plan_s_people_and_invitations_are_given_to_the_payer_and_an_admin_and_left_out_for_another_adult(): void
    {
        $family = $this->fixture->family();
        $membership = $family['membership'];
        [, $asPayer] = $this->signedIn(person: $family['payer']);
        [, $asAdmin] = $this->signedIn(self::ADMIN);
        $this->add($membership, $this->person(18, $this->address()), $asPayer)->assertStatus(200);
        $read = '/api/v1/memberships/'.$membership->public_id;

        $payers = $this->callOperation('GET', $read, headers: $asPayer)->assertStatus(200);
        $this->assertSame(['added', 'added'], array_column($payers->json('people'), 'state'));
        $this->assertNull($payers->json('people.0.ageBand'), 'A person who came onto the plan otherwise names no age group.');
        [, $asAdult] = $this->signedIn(person: $family['adult']);
        $this->assertCount(1, $payers->json('invitations'));
        $this->callOperation('GET', $read, headers: $asAdmin)->assertStatus(200)->assertJsonCount(2, 'people')->assertJsonCount(1, 'invitations');
        $adults = $this->callOperation('GET', $read, headers: $asAdult)->assertStatus(200);
        $this->assertArrayNotHasKey('people', (array) $adults->json(), 'Another adult on the account is not given the plan\'s people.');
        $this->assertArrayNotHasKey('invitations', (array) $adults->json());
        $list = $this->callOperation('GET', '/api/v1/memberships', headers: $asAdmin)->assertStatus(200);
        foreach ((array) $list->json('items') as $row) {
            $this->assertArrayNotHasKey('people', (array) $row, 'A row of the list leaves out what the read alone gives.');
        }
    }

    public function test_every_operation_with_another_person_s_membership_and_by_another_adult_on_the_account_is_not_found(): void
    {
        $family = $this->fixture->family();
        $membership = $family['membership'];
        [, $asPayer] = $this->signedIn(person: $family['payer']);
        $invitation = (string) $this->add($membership, $this->person(18, $this->address()), $asPayer)->assertStatus(200)->json('invitations.0.id');
        [, $asAdult] = $this->signedIn(person: $family['adult']);
        [, $asStranger] = $this->signedIn();
        [, $personal] = $this->signedIn(person: $family['payer'], scope: TokenScope::PersonalToken);
        $minor = $family['minor']->public_id;
        $other = $this->fixture->inGoodStanding($this->fixture->plan(4));
        $unknown = $this->callOperation('POST', '/api/v1/memberships/'.$this->unknownId()->value.'/people', $this->person(), $asStranger)->assertStatus(404)->getContent();

        foreach ([$asAdult, $asStranger] as $caller) {
            $this->assertSame($unknown, $this->add($membership, $this->person(), $caller)->assertStatus(404)->getContent());
            $this->callOperation('DELETE', $this->peoplePath($membership).'/'.$minor, null, $caller)->assertStatus(404);
            $this->callOperation('DELETE', $this->peoplePath($membership).'/'.$family['adult']->public_id, null, $caller)->assertStatus(404);
            $this->callOperation('POST', $this->peoplePath($membership).'/'.$minor.'/setUpLinks', [], $caller)->assertStatus(404);
            $this->callOperation('DELETE', $this->invitationPath($invitation), null, $caller)->assertStatus(404);
            $this->callOperation('GET', $this->invitationPath($invitation), headers: $caller)->assertStatus(403);
        }
        $this->callOperation('DELETE', $this->peoplePath($other).'/'.$minor, null, $asPayer)->assertStatus(404);
        $this->callOperation('DELETE', $this->peoplePath($membership).'/'.$this->people->person()->public_id, null, $asPayer)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->add($membership, $this->person(), $personal)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->assertSame(3, DB::table('household_members')->where('household_id', $family['household']->id)->whereNull('last_day')->count(), 'Nothing refused is written.');
        $this->assertNull($this->invitation($invitation)->canceled_at);
    }

    public function test_no_key_changes_who_is_on_a_plan(): void
    {
        [$membership, , $as] = $this->familyOfOne(2);
        $invitation = (string) $this->add($membership, $this->person(18, $this->address()), $as)->assertStatus(200)->json('invitations.0.id');
        [, $admin] = $this->signedIn([Permission::SystemIntegrationKeyManage, Permission::ReportsPersonalDataExport, ...self::ADMIN]);
        $ask = static fn (array $permissions): array => ['name' => 'Key '.bin2hex(random_bytes(4)), 'permissions' => $permissions, 'expiresAt' => now()->addDays(30)->utc()->format('Y-m-d\\TH:i:s\\Z')];

        $this->callOperation('POST', '/api/v1/integrationKeys', $ask([Permission::MembersHouseholdManage->value]), $admin)->assertStatus(422)->assertJsonPath('error.code', 'personOnlyPermission');
        $made = $this->callOperation('POST', '/api/v1/integrationKeys', $ask([Permission::MembersMembershipView->value]), $admin)->assertStatus(201);
        // A key given the permission before it was a person's alone.
        DB::transaction(function () use ($made): void {
            $stored = $this->stored(IntegrationKey::class)->where('public_id', $made->json('integrationKey.id'))->sole();
            $stored->permissions = [Permission::MembersMembershipView->value, Permission::MembersHouseholdManage->value];
            $stored->save();
        });
        $key = ['MH-Integration-Key' => (string) $made->json('key')];

        $this->callOperation('DELETE', $this->invitationPath($invitation), null, $key)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertNull($this->invitation($invitation)->canceled_at);
    }

    public function test_a_repeat_with_the_same_key_adds_one_person(): void
    {
        [$membership, , $as] = $this->familyOfOne();
        $key = ['Idempotency-Key' => 'add-'.$this->ids->next()->value];

        $first = $this->add($membership, $this->person(), [...$as, ...$key])->assertStatus(200);
        $again = $this->add($membership, $this->person(), [...$as, ...$key])->assertStatus(200);

        $this->assertSame($first->json('people'), $again->json('people'));
        $this->assertCount(1, $this->callOperation('GET', '/api/v1/memberships/'.$membership->public_id, headers: $as)->json('people'));
    }

    /**
     * Run the set-up link jobs queued for a person, as the worker would.
     *
     * @param  string  $personId  The person's public id.
     */
    private function sendSetUpLinks(string $personId): void
    {
        foreach ($this->queued(SendSetUpLink::class) as $job) {
            if ($job->personId === $personId) {
                $this->actors->actingAs(FakeActorContext::job('queuedJob:sendSetUpLink'), function () use ($job): bool {
                    $this->app->call([$job, 'handle']);

                    return true;
                });
            }
        }
    }

    /**
     * Writes counted by {@see writesOf()}, less one row of a record table and the audit entry it makes.
     *
     * @param  array<string, int>  $writes  The writes.
     * @param  string  $table  The record table.
     * @return array<string, int>
     */
    private static function lessOneRecord(array $writes, string $table): array
    {
        foreach (['insert into '.$table, 'insert into audit_entries', 'insert into audit_sensitive_values'] as $write) {
            $writes[$write] = ($writes[$write] ?? 0) - 1;
            if ($writes[$write] === 0) {
                unset($writes[$write]);
            }
        }

        return $writes;
    }

    /**
     * The row keys of the guardians tied to a person, whether or not their date of birth is on record yet.
     *
     * @param  Person  $person  The person.
     * @return list<int>
     */
    private function guardiansOf(Person $person): array
    {
        return array_values(array_map(intval(...), $this->stored(Guardianship::class)->where('person_id', $person->id)->pluck('guardian_person_id')->all()));
    }

    /**
     * How many rows each table of the ledger holds.
     *
     * @return array<string, int>
     */
    private function ledgerRows(): array
    {
        $rows = [];
        foreach (self::LEDGER_TABLES as $table) {
            $rows[$table] = DB::table($table)->count();
        }

        return $rows;
    }
}
