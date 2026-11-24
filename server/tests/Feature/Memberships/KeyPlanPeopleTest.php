<?php

declare(strict_types=1);

namespace Tests\Feature\Memberships;

use App\Contracts\People\Households;
use App\Contracts\People\PersonRecords;
use App\Enums\Catalogue\Permission;
use App\Models\Memberships\MembershipInvitation;
use App\Models\People\HouseholdMember;
use App\Models\People\Person;
use App\Services\Audit\MigrationWindow;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\IntegrationKeys\MadeKey;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Tests\Support\IntegrationKeys\KeyActorChecks;
use Tests\Support\IntegrationKeys\KeyColumnChecks;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * An integration key manages the people on a plan (docs/design.md MEM-2, D271, API-22, AUD-1): a key given
 * the permission invites an adult, once for one press, and the invitation names the key and no person, as
 * does the place it is taken up into once it is accepted; a child it adds is placed in the key's name. Each
 * is the key's in the audit trail. An address of the key's maker is refused as the caller's own. It cancels
 * an invitation, takes a person off and asks for a set-up link as an admin does, recording nothing. A key
 * without the permission is refused and nothing changes. A person's acts name the person, and so do those by
 * a personal token and by the frontend's key beside a person's token. Until the migrations that keep the key
 * have run, a key is refused and a person's act is taken.
 */
final class KeyPlanPeopleTest extends PlanPeopleTestCase
{
    public function test_a_key_invites_an_adult_once_and_the_invitation_and_the_place_it_is_taken_up_into_name_the_key(): void
    {
        $this->freezeTime();
        [$membership] = $this->familyOfOne();
        $made = KeysAlone::make($this->app, $this->people, self::ADMIN);
        $headers = KeysAlone::headers($made);
        $email = $this->address();

        $first = $this->add($membership, $this->person(18, $email), $headers)->assertStatus(200)->assertHeader('Cache-Control', 'no-store');
        $this->assertSame($first->json(), $this->add($membership, $this->person(18, $email), $headers)->assertStatus(200)->json(), 'The repeat answers the first.');

        $invitation = $this->stored(MembershipInvitation::class)->where('membership_id', $membership->id)->sole();
        $this->assertSame([null, $made->key->id], [$invitation->invited_by_person_id, $invitation->invited_by_integration_key_id]);
        KeyActorChecks::assertActorIsTheKey($this, $invitation->public_id, $made);
        KeyColumnChecks::assertHeld($this, $this->app, 'membership_invitations', $invitation->id, 'invited', $this->people->person()->id);

        $this->callOperationFromRead('PUT', $this->invitationPath($invitation->public_id).'/response', ['response' => 'accepted', 'dateOfBirth' => '1990-01-01'], $this->linkToken($invitation->public_id))->assertStatus(200)->assertJsonPath('state', 'accepted');

        $taken = $this->stored(MembershipInvitation::class)->whereKey($invitation->id)->sole();
        $this->assertNotNull($taken->person_id);
        $place = $this->placeOf($taken->person_id);
        $this->assertSame([null, $made->key->id], [$place->added_by_person_id, $place->added_by_integration_key_id], 'The place names whoever invited them.');
        KeyColumnChecks::assertHeld($this, $this->app, 'household_members', $place->id, 'added', $this->people->person()->id);
    }

    public function test_a_key_places_a_child_and_the_place_names_the_key(): void
    {
        $this->freezeTime();
        [$membership] = $this->familyOfOne();
        $made = KeysAlone::make($this->app, $this->people, self::ADMIN);

        $answer = $this->add($membership, $this->person(), KeysAlone::headers($made))->assertStatus(200)->assertJsonCount(1, 'people');

        $child = $this->stored(Person::class)->where('public_id', $answer->json('people.0.person.id'))->sole();
        $place = $this->placeOf($child->id);
        $this->assertSame([null, $made->key->id], [$place->added_by_person_id, $place->added_by_integration_key_id]);
        KeyActorChecks::assertActorIsTheKey($this, $place->public_id, $made);
    }

    public function test_a_key_is_refused_its_makers_own_address(): void
    {
        $this->freezeTime();
        [$membership] = $this->familyOfOne();
        $made = KeysAlone::make($this->app, $this->people, self::ADMIN);
        $makersAddress = $this->app->make(PersonRecords::class)->email($this->makerOf($made))?->value;
        $this->assertIsString($makersAddress);

        $this->add($membership, $this->person(18, $makersAddress), KeysAlone::headers($made))->assertStatus(400)->assertJsonPath('error.code', 'malformed')
            ->assertJsonPath('error.fields.email', 'Give the person\'s own email address, not yours.');
        $this->assertSame(0, $this->stored(MembershipInvitation::class)->where('membership_id', $membership->id)->count(), 'Nobody is invited.');
        $this->add($membership, $this->person(18, $this->address()), KeysAlone::headers($made))->assertStatus(200);
    }

    public function test_a_key_cancels_an_invitation_takes_a_person_off_and_asks_for_a_set_up_link_as_an_admin_does(): void
    {
        $this->freezeTime();
        [$membership, , $payerHeaders] = $this->familyOfOne();
        $made = KeysAlone::make($this->app, $this->people, self::ADMIN);
        $invited = $this->add($membership, $this->person(18, $this->address()), $payerHeaders)->assertStatus(200);
        $invitationId = (string) $invited->json('invitations.0.id');
        $first = (string) $this->add($membership, $this->person(), $payerHeaders)->assertStatus(200)->json('people.0.person.id');
        $second = (string) $this->add($membership, $this->person(), $payerHeaders)->assertStatus(200)->json('people.1.person.id');
        $links = count($this->setUpLinksQueued());

        $this->cancelInvitation($invitationId, KeysAlone::headers($made))->assertStatus(204);
        $this->callOperationFromRead('POST', $this->peoplePath($membership).'/'.$second.'/sendSetUpLink', ['email' => $this->address()], KeysAlone::headers($made))->assertStatus(200);
        $this->callOperationFromRead('DELETE', $this->peoplePath($membership).'/'.$first, null, KeysAlone::headers($made))->assertStatus(200);

        $this->assertNotNull($this->invitation($invitationId)->canceled_at, 'The invitation is canceled.');
        $this->assertCount($links + 1, $this->setUpLinksQueued(), 'One link is asked for.');
        $this->assertNotNull($this->placeOf($this->stored(Person::class)->where('public_id', $first)->sole()->id, false)->last_day, 'The person is taken off.');
    }

    public function test_a_key_without_the_permission_is_refused_and_nothing_changes_and_a_persons_acts_name_the_person(): void
    {
        $this->freezeTime();
        [$membership, $payer, $payerHeaders] = $this->familyOfOne();
        $unable = KeysAlone::make($this->app, $this->people, [Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $headers = KeysAlone::headers($unable);
        $invitationId = (string) $this->add($membership, $this->person(18, $this->address()), $payerHeaders)->assertStatus(200)->json('invitations.0.id');
        $child = (string) $this->add($membership, $this->person(), $payerHeaders)->assertStatus(200)->json('people.0.person.id');

        $this->add($membership, $this->person(), $headers)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->cancelInvitation($invitationId, $headers)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperationFromRead('POST', $this->peoplePath($membership).'/'.$child.'/sendSetUpLink', ['email' => $this->address()], $headers)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperationFromRead('DELETE', $this->peoplePath($membership).'/'.$child, null, $headers)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');

        $this->assertNull($this->invitation($invitationId)->canceled_at, 'Nothing is canceled.');
        $this->assertSame(2, $this->stored(HouseholdMember::class)->where('household_id', $this->membershipNow($membership)->household_id)->whereNull('last_day')->count(), 'Nobody is added or taken off.');
        $place = $this->placeOf($this->stored(Person::class)->where('public_id', $child)->sole()->id);
        $this->assertSame([$payer->id, null], [$place->added_by_person_id, $place->added_by_integration_key_id], 'The payer\'s child names the payer.');
        $this->assertSame([$payer->id, null], [$this->invitation($invitationId)->invited_by_person_id, $this->invitation($invitationId)->invited_by_integration_key_id]);
    }

    public function test_a_personal_token_and_the_frontends_key_beside_a_persons_token_each_record_the_person(): void
    {
        $this->freezeTime();
        $this->reauthentications->given = true;
        [$owner, $token] = $this->signedInWithPersonalToken(self::ADMIN, KeyActorChecks::withFactor($this->app, $this->people));
        [$beside, $as] = $this->signedIn(self::ADMIN);
        $frontend = [...$as, ...KeyActorChecks::frontendKey($this->app)];

        foreach ([[$token, $owner], [$frontend, $beside]] as [$headers, $person]) {
            [$membership] = $this->familyOfOne();
            $this->add($membership, $this->person(18, $this->address()), $headers)->assertStatus(200);
            $child = (string) $this->add($membership, $this->person(), $headers)->assertStatus(200)->json('people.0.person.id');

            $invitation = $this->stored(MembershipInvitation::class)->where('membership_id', $membership->id)->sole();
            $place = $this->placeOf($this->stored(Person::class)->where('public_id', $child)->sole()->id);
            $this->assertSame([$person->id, null, $person->id, null], [$invitation->invited_by_person_id, $invitation->invited_by_integration_key_id, $place->added_by_person_id, $place->added_by_integration_key_id]);
        }
    }

    public function test_while_the_columns_are_pending_a_key_is_refused_and_a_persons_act_is_taken(): void
    {
        $this->freezeTime();
        [$membership, $payer, $payerHeaders] = $this->familyOfOne();
        $made = KeysAlone::make($this->app, $this->people, self::ADMIN);
        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('ALTER TABLE household_members DROP COLUMN added_by_integration_key_id');
            });
            $this->app->instance(KeyColumns::class, new KeyColumns($this->app->make(ConnectionResolverInterface::class)));
            // The households, made before, keep the columns they found; new ones ask again, as after a deploy.
            $this->app->forgetInstance(Households::class);

            $this->add($membership, $this->person(), KeysAlone::headers($made))->assertStatus(503)->assertJsonPath('error.code', 'unavailable')
                ->assertJsonPath('error.message', "You can't add people to plans with an integration key until the update finishes.");
            $this->add($membership, $this->person(18, $this->address()), KeysAlone::headers($made))->assertStatus(503)->assertJsonPath('error.code', 'unavailable');
            $this->assertSame(0, $this->stored(MembershipInvitation::class)->where('membership_id', $membership->id)->count());
            $child = (string) $this->add($membership, $this->person(), $payerHeaders)->assertStatus(200)->json('people.0.person.id');

            $this->assertSame($payer->id, $this->placeOf($this->stored(Person::class)->where('public_id', $child)->sole()->id)->added_by_person_id);
        } finally {
            DB::rollBack();
        }
    }

    /**
     * A person's place in a household, the one held now unless said otherwise.
     *
     * @param  int  $personKey  The person's row key.
     * @param  bool  $now  Whether it is the place held now, and not the latest one.
     */
    private function placeOf(int $personKey, bool $now = true): HouseholdMember
    {
        $query = $this->stored(HouseholdMember::class)->where('person_id', $personKey);

        return ($now ? $query->whereNull('last_day') : $query->orderByDesc('id'))->firstOrFail();
    }

    /**
     * The person who made a key.
     *
     * @param  MadeKey  $made  The key.
     */
    private function makerOf(MadeKey $made): Person
    {
        $maker = $this->app->make(IntegrationKeyService::class)->makersOf([$made->key])[$made->key->id] ?? null;
        $this->assertInstanceOf(Person::class, $maker);

        return $maker;
    }
}
