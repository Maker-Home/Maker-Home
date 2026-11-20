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
use App\Services\Contract\ContractFiles;
use App\Services\Contract\ContractGenerator;
use App\Services\People\UnavailableSignInAddressConfirmations;
use App\Services\SignInPages\SignInAddressRequests;
use App\Support\ActedBy;
use App\Support\Contract\ContractFrame;
use App\Support\Refusal;
use App\Support\SignInPages\SignInPagesQueue;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;
use Tests\Support\People\RecordingSignInAddressConfirmations;

/**
 * changeSignInAddressForPerson (docs/design.md MEM-20, MEM-21, SEC-16, D119): an admin with the
 * permission records that they checked a photo ID, of what type, and the new address is asked to confirm;
 * once it is confirmed the change is recorded with the address it replaced. Without the type of ID seen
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
        $as = $this->signedIn($this->addressAdmin());

        $this->callOperation('POST', $this->path($person), ['newAddress' => 'new-'.$this->unknownId().'@example.org'], $this->withTagOf('/api/v1/people/'.$person->public_id, $as))
            ->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => ['idTypeSeen']]]);
        $this->callOperation('POST', $this->path($person), ['newAddress' => 'not an address', 'idTypeSeen' => 'Driver license'], $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(400);
        $this->callOperation('POST', $this->path($person), ['newAddress' => 'a@example.org', 'idTypeSeen' => 'Passport', 'photo' => 'x'], $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(400);

        $this->assertSame(0, $this->stored(SignInAddressCheck::class)->where('person_id', $person->id)->count());
        $this->assertSame([], $this->confirmations->asked);
    }

    public function test_with_the_identity_check_the_new_address_is_asked_and_once_confirmed_the_old_address_is_recorded(): void
    {
        $person = $this->asSomeone(fn (): Person => $this->fixture->withSignIn());
        $old = $this->app->make(SignInAddresses::class)->of($person)?->value;
        $checker = $this->addressAdmin();
        $address = 'new-'.$this->unknownId().'@example.org';

        $this->callOperation('POST', $this->path($person), ['newAddress' => $address, 'idTypeSeen' => 'Driver license'], $this->withTagOf('/api/v1/people/'.$person->public_id, $this->signedIn($checker)))->assertStatus(202);

        $check = $this->stored(SignInAddressCheck::class)->where('person_id', $person->id)->firstOrFail();
        $this->assertSame('Driver license', $check->id_type_seen);
        $this->assertSame($checker->id, $check->seen_by_person_id);
        $this->assertSame($address, $check->new_address);
        $this->assertFalse($check->by_system_admin);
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
        $as = [...$this->signedIn($this->addressAdmin()), 'Idempotency-Key' => 'key-'.$this->unknownId()];
        $body = ['newAddress' => 'first-'.$this->unknownId().'@example.org', 'idTypeSeen' => 'Passport'];

        $this->callOperation('POST', $this->path($person), $body, $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(202);
        $this->callOperation('POST', $this->path($person), $body, $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(202);
        $this->callOperation('POST', $this->path($person), [...$body, 'idTypeSeen' => 'State ID'], $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(409)->assertJsonPath('error.code', 'idempotencyKeyReused');

        $this->assertSame(1, $this->stored(SignInAddressCheck::class)->where('person_id', $person->id)->count());
        $this->assertCount(1, $this->confirmations->asked);
    }

    public function test_for_a_person_who_holds_a_role_it_belongs_to_a_system_admin(): void
    {
        $person = $this->staff(Level::View);
        $body = ['newAddress' => 'staff-'.$this->unknownId().'@example.org', 'idTypeSeen' => 'Passport'];

        $this->callOperation('POST', $this->path($person), $body, $this->withTagOf('/api/v1/people/'.$person->public_id, $this->signedIn($this->addressAdmin())))->assertStatus(403)->assertJsonPath('error.code', 'roleHolder');
        $this->assertSame(0, $this->stored(SignInAddressCheck::class)->where('person_id', $person->id)->count());

        $admin = $this->admin();
        $this->give($admin, $this->role([], [Permission::MembersSignInAddressChangeForAnother]));
        $this->callOperation('POST', $this->path($person), $body, $this->withTagOf('/api/v1/people/'.$person->public_id, $this->signedIn($admin)))->assertStatus(202);
        $this->assertSame(1, $this->stored(SignInAddressCheck::class)->where('person_id', $person->id)->count());
    }

    public function test_a_system_admin_naming_their_own_record_is_refused_and_no_check_is_kept(): void
    {
        $admin = $this->admin();
        $this->give($admin, $this->role([], [Permission::MembersSignInAddressChangeForAnother]));
        $this->asSomeone(fn (): mixed => $this->app->make(SignInAddresses::class)->changeOwn($admin, 'own-'.$this->unknownId().'@example.org'));
        $body = ['newAddress' => 'mine-'.$this->unknownId().'@example.org', 'idTypeSeen' => 'Passport'];

        $this->callOperation('POST', $this->path($admin), $body, $this->withTagOf('/api/v1/people/'.$admin->public_id, $this->signedIn($admin)))->assertStatus(422)->assertJsonPath('error.code', 'ownRecord');

        $this->assertSame(0, $this->stored(SignInAddressCheck::class)->where('person_id', $admin->id)->count());
        $this->assertSame([], $this->confirmations->asked);
        $refused = $this->asSomeone(fn (): mixed => $this->app->make(SignInAddresses::class)->recordIdSeen($admin, 'Passport', ActedBy::person($admin), $body['newAddress'], true));
        $this->assertInstanceOf(Refusal::class, $refused, 'The rule is the service\'s, whoever calls it.');
        $this->assertSame('ownRecord', $refused->code->value);
    }

    public function test_it_needs_the_permission_and_a_reauthentication_and_another_person_s_id_answers_as_a_missing_one(): void
    {
        ['guardian' => $guardian, 'minor' => $minor] = $this->asSomeone(fn (): array => $this->fixture->guardianAndMinor());
        $body = ['newAddress' => 'child-'.$this->unknownId().'@example.org', 'idTypeSeen' => 'Passport'];
        $checker = $this->signedIn($this->addressAdmin());

        $child = $this->callOperation('POST', $this->path($minor), $body, $this->withTagOf('/api/v1/people/'.$minor->public_id, $this->signedIn($guardian)))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $missing = $this->callOperation('POST', '/api/v1/people/'.$this->unknownId().'/signInAddressChanges', $body, $this->signedIn($guardian))->assertStatus(403);
        $this->assertSame($missing->json(), $child->json());
        $this->callOperation('POST', '/api/v1/people/'.$this->unknownId().'/signInAddressChanges', $body, $checker)->assertStatus(404);
        $this->reauthentications->given = false;
        $this->callOperation('POST', $this->path($minor), $body, $this->withTagOf('/api/v1/people/'.$minor->public_id, $checker))->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');

        $this->assertSame([], $this->confirmations->asked);
    }

    public function test_a_role_given_between_asking_and_confirming_stops_the_change_unless_a_system_admin_asked(): void
    {
        $person = $this->asSomeone(fn (): Person => $this->fixture->withSignIn());
        $old = $this->app->make(SignInAddresses::class)->of($person)?->value;
        $address = 'later-'.$this->unknownId().'@example.org';
        $this->callOperation('POST', $this->path($person), ['newAddress' => $address, 'idTypeSeen' => 'Passport'], $this->withTagOf('/api/v1/people/'.$person->public_id, $this->signedIn($this->addressAdmin())))->assertStatus(202);
        $this->give($person, $this->role(['members' => Level::View->value]));

        $confirmed = $this->asSomeone(fn (): SignInAddressOutcome|Refusal => $this->app->make(SignInAddresses::class)->changeForAnother($person, $address, $this->confirmations->asked[0]['check']));

        $this->assertInstanceOf(Refusal::class, $confirmed);
        $this->assertSame('roleHolder', $confirmed->code->value);
        $this->assertSame($old, $this->app->make(SignInAddresses::class)->of($person)?->value);

        $admin = $this->admin();
        $this->give($admin, $this->role([], [Permission::MembersSignInAddressChangeForAnother]));
        $this->callOperation('POST', $this->path($person), ['newAddress' => $address, 'idTypeSeen' => 'Passport'], $this->withTagOf('/api/v1/people/'.$person->public_id, $this->signedIn($admin)))->assertStatus(202);
        $byAdmin = $this->asSomeone(fn (): SignInAddressOutcome|Refusal => $this->app->make(SignInAddresses::class)->changeForAnother($person, $address, $this->confirmations->asked[1]['check']));
        $this->assertSame(SignInAddressOutcome::Changed, $byAdmin);
    }

    public function test_through_the_sign_in_pages_binding_the_change_sends_the_confirming_link_to_the_new_address(): void
    {
        $this->app->forgetInstance(SignInAddressConfirmations::class);
        $this->app->singleton(SignInAddressConfirmations::class, SignInAddressRequests::class);
        $person = $this->asSomeone(fn (): Person => $this->fixture->withSignIn());
        $address = 'linked-'.$this->unknownId().'@example.org';

        $this->callOperation('POST', $this->path($person), ['newAddress' => $address, 'idTypeSeen' => 'Passport'], $this->withTagOf('/api/v1/people/'.$person->public_id, $this->signedIn($this->addressAdmin())))->assertStatus(202);

        $check = $this->stored(SignInAddressCheck::class)->where('person_id', $person->id)->firstOrFail();
        $this->assertSame($address, $check->new_address);
        $queue = $this->app->make(SignInPagesQueue::class)->name;
        $payloads = DB::table('jobs')->where('queue', $queue)->pluck('payload')->all();
        $sent = array_filter($payloads, static fn (mixed $payload): bool => is_string($payload) && str_contains($payload, $check->public_id) && str_contains($payload, $address));
        $this->assertCount(1, $sent, 'The link to the new address waits on the queue, naming the check.');
    }

    public function test_the_contract_lists_the_conflicts_its_key_can_answer_and_the_unavailable_its_own_code_can(): void
    {
        $contract = ContractFiles::decode(ContractFiles::encode($this->app->make(ContractGenerator::class)->generate($this->app->make(Router::class)->getRoutes()->getRoutes(), new ContractFrame)));
        $responses = $contract['paths']['/api/v1/people/{personId}/signInAddressChanges']['post']['responses'];

        $this->assertSame(['idempotencyKeyReused', 'idempotencyKeyInFlight'], $responses['409']['x-refusalCodes'] ?? null);
        $this->assertSame(['$ref' => '#/components/responses/unavailable'], ApiTestCase::withoutTags($responses['503'] ?? null), 'Its 503 is the shared answer whose one code is unavailable.');
        $this->assertSame(['unavailable'], $contract['components']['responses']['unavailable']['x-refusalCodes']);
    }

    public function test_until_the_sign_in_pages_can_confirm_an_address_the_change_is_refused_as_unavailable_and_keeps_no_check(): void
    {
        $this->app->forgetInstance(SignInAddressConfirmations::class);
        $this->app->singleton(SignInAddressConfirmations::class, UnavailableSignInAddressConfirmations::class);
        $person = $this->person();

        $this->callOperation('POST', $this->path($person), ['newAddress' => 'later-'.$this->unknownId().'@example.org', 'idTypeSeen' => 'Passport'], $this->withTagOf('/api/v1/people/'.$person->public_id, $this->signedIn($this->addressAdmin())))
            ->assertStatus(503)->assertJsonPath('error.code', 'unavailable');

        $this->assertSame(0, $this->stored(SignInAddressCheck::class)->where('person_id', $person->id)->count());
    }

    /**
     * An admin who holds the permission to change a sign-in address for another, and the members area at
     * view alone, so that they may see the name of the person they change it for (R129).
     */
    private function addressAdmin(): Person
    {
        return $this->staff(Level::View, [Permission::MembersSignInAddressChangeForAnother]);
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
