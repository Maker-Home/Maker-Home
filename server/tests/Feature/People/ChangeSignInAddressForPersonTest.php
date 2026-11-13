<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Contracts\People\SignInAddressConfirmations;
use App\Contracts\People\SignInAddresses;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\People\SignInAddressOutcome;
use App\Models\People\Person;
use App\Models\People\SignInAddressChange;
use App\Models\People\SignInAddressCheck;
use App\Services\People\UnavailableSignInAddressConfirmations;
use App\Support\Refusal;
use Tests\Support\People\RecordingSignInAddressConfirmations;

/**
 * changeSignInAddressForPerson (docs/design.md MEM-20, MEM-21, SEC-16, D119): a volunteer with the
 * permission records that they checked a photo ID, of what kind, and the new address is asked to confirm;
 * once it is confirmed the change is recorded with the address it replaced. Without the kind of ID seen
 * it is refused, for a person who holds a role it is a system admin's, and a repeat of the call with the
 * same idempotency key is answered with the first answer.
 */
final class ChangeSignInAddressForPersonTest extends PeopleOperationsTestCase
{
    private RecordingSignInAddressConfirmations $confirmations;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->confirmations = new RecordingSignInAddressConfirmations;
        $this->app->instance(SignInAddressConfirmations::class, $this->confirmations);
    }

    public function test_without_the_identity_check_the_change_is_refused_and_nothing_is_kept(): void
    {
        $person = $this->asSomeone(fn (): Person => $this->fixture->withSignIn());
        $as = $this->signedIn($this->volunteer());

        $this->callOperation('POST', $this->path($person), ['newAddress' => 'new-'.$this->unknownId().'@example.org'], $as)
            ->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => ['idKindSeen']]]);
        $this->callOperation('POST', $this->path($person), ['newAddress' => 'not an address', 'idKindSeen' => 'Driver license'], $as)->assertStatus(400);
        $this->callOperation('POST', $this->path($person), ['newAddress' => 'a@example.org', 'idKindSeen' => 'Passport', 'photo' => 'x'], $as)->assertStatus(400);

        $this->assertSame(0, $this->stored(SignInAddressCheck::class)->where('person_id', $person->id)->count());
        $this->assertSame([], $this->confirmations->asked);
    }

    public function test_with_the_identity_check_the_new_address_is_asked_and_once_confirmed_the_old_address_is_recorded(): void
    {
        $person = $this->asSomeone(fn (): Person => $this->fixture->withSignIn());
        $old = $this->app->make(SignInAddresses::class)->of($person)?->value;
        $volunteer = $this->volunteer();
        $address = 'new-'.$this->unknownId().'@example.org';

        $this->callOperation('POST', $this->path($person), ['newAddress' => $address, 'idKindSeen' => 'Driver license'], $this->signedIn($volunteer))->assertStatus(202);

        $check = $this->stored(SignInAddressCheck::class)->where('person_id', $person->id)->firstOrFail();
        $this->assertSame('Driver license', $check->id_kind_seen);
        $this->assertSame($volunteer->id, $check->seen_by_person_id);
        $this->assertCount(1, $this->confirmations->asked);
        $this->assertSame($address, $this->confirmations->asked[0]['address']);
        $this->assertSame($old, $this->app->make(SignInAddresses::class)->of($person)?->value, 'Nothing changes until the new address confirms.');

        $confirmed = $this->asSomeone(fn (): SignInAddressOutcome|Refusal => $this->app->make(SignInAddresses::class)->changeForAnother($person, $address, $this->confirmations->asked[0]['check']));
        $this->assertSame(SignInAddressOutcome::Changed, $confirmed);
        $change = $this->stored(SignInAddressChange::class)->where('person_id', $person->id)->orderByDesc('id')->firstOrFail();
        $this->assertSame($old, $change->previous_address);
        $this->assertSame($address, $change->address);
        $this->assertSame($check->id, $change->sign_in_address_check_id);
    }

    public function test_a_repeat_with_the_same_idempotency_key_is_answered_with_the_first_answer_and_changes_nothing_more(): void
    {
        $person = $this->person();
        $as = [...$this->signedIn($this->volunteer()), 'Idempotency-Key' => 'key-'.$this->unknownId()];
        $body = ['newAddress' => 'first-'.$this->unknownId().'@example.org', 'idKindSeen' => 'Passport'];

        $this->callOperation('POST', $this->path($person), $body, $as)->assertStatus(202);
        $this->callOperation('POST', $this->path($person), $body, $as)->assertStatus(202);
        $this->callOperation('POST', $this->path($person), [...$body, 'idKindSeen' => 'State ID'], $as)->assertStatus(409)->assertJsonPath('error.code', 'idempotencyKeyReused');

        $this->assertSame(1, $this->stored(SignInAddressCheck::class)->where('person_id', $person->id)->count());
        $this->assertCount(1, $this->confirmations->asked);
    }

    public function test_for_a_person_who_holds_a_role_it_belongs_to_a_system_admin(): void
    {
        $person = $this->staff(Level::View);
        $body = ['newAddress' => 'staff-'.$this->unknownId().'@example.org', 'idKindSeen' => 'Passport'];

        $this->callOperation('POST', $this->path($person), $body, $this->signedIn($this->volunteer()))->assertStatus(403)->assertJsonPath('error.code', 'roleHolder');
        $this->assertSame(0, $this->stored(SignInAddressCheck::class)->where('person_id', $person->id)->count());

        $admin = $this->admin();
        $this->give($admin, $this->role([], [Permission::MembersSignInAddressChangeForAnother]));
        $this->callOperation('POST', $this->path($person), $body, $this->signedIn($admin))->assertStatus(202);
        $this->assertSame(1, $this->stored(SignInAddressCheck::class)->where('person_id', $person->id)->count());
    }

    public function test_it_needs_the_permission_and_a_fresh_proof_and_another_person_s_id_answers_as_a_missing_one(): void
    {
        ['guardian' => $guardian, 'minor' => $minor] = $this->asSomeone(fn (): array => $this->fixture->guardianAndMinor());
        $body = ['newAddress' => 'ward-'.$this->unknownId().'@example.org', 'idKindSeen' => 'Passport'];
        $volunteer = $this->signedIn($this->volunteer());

        $ward = $this->callOperation('POST', $this->path($minor), $body, $this->signedIn($guardian))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $missing = $this->callOperation('POST', '/api/v1/people/'.$this->unknownId().'/signInAddressChanges', $body, $this->signedIn($guardian))->assertStatus(403);
        $this->assertSame($missing->json(), $ward->json());
        $this->callOperation('POST', '/api/v1/people/'.$this->unknownId().'/signInAddressChanges', $body, $volunteer)->assertStatus(404);
        $this->proofs->given = false;
        $this->callOperation('POST', $this->path($minor), $body, $volunteer)->assertStatus(403)->assertJsonPath('error.code', 'freshProofNeeded');

        $this->assertSame([], $this->confirmations->asked);
    }

    public function test_until_the_sign_in_pages_can_confirm_an_address_the_change_is_refused_as_unavailable_and_keeps_no_check(): void
    {
        $this->app->forgetInstance(SignInAddressConfirmations::class);
        $this->app->singleton(SignInAddressConfirmations::class, UnavailableSignInAddressConfirmations::class);
        $person = $this->person();

        $this->callOperation('POST', $this->path($person), ['newAddress' => 'later-'.$this->unknownId().'@example.org', 'idKindSeen' => 'Passport'], $this->signedIn($this->volunteer()))
            ->assertStatus(503)->assertJsonPath('error.code', 'unavailable');

        $this->assertSame(0, $this->stored(SignInAddressCheck::class)->where('person_id', $person->id)->count());
    }

    /**
     * A volunteer who holds the permission to change a sign-in address for another, and no role in the
     * members area.
     */
    private function volunteer(): Person
    {
        return $this->staff(Level::None, [Permission::MembersSignInAddressChangeForAnother]);
    }

    /**
     * The operation's path for a person.
     *
     * @param  Person  $person  The person.
     */
    private function path(Person $person): string
    {
        return '/api/v1/people/'.$person->public_id.'/signInAddressChanges';
    }
}
