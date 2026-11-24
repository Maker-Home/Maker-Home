<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Contracts\People\SignInAddressConfirmations;
use App\Contracts\People\SignInAddresses;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\SignIn\ChangeSignInAddressForPersonRequest;
use App\Models\People\Person;
use App\Models\People\SignInAddressCheck;
use App\Support\IntegrationKeys\MadeKey;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\IntegrationKeys\KeyActsTestCase;
use Tests\Support\IntegrationKeys\KeyColumnChecks;
use Tests\Support\IntegrationKeys\KeysAlone;
use Tests\Support\People\RecordingSignInAddressConfirmations;

/**
 * An integration key changes another person's sign-in address (docs/design.md MEM-21, API-22, AUD-1): a
 * key given the permission records the ID check as an admin does, and the check names the key as who saw
 * the ID and no person, with the key as its audit entry's actor; a repeat with the same idempotency key
 * records one check. A key acts within its maker's authority, so it never changes its maker's own
 * address. A key without the permission is refused and nothing is kept. A person's check names the
 * person, and so does one by a personal token and one by the frontend's key beside a person's token.
 * Until the migration that keeps the key has run, a key is refused and a person's change is taken.
 */
final class KeySignInAddressChangeTest extends KeyActsTestCase
{
    private RecordingSignInAddressConfirmations $confirmations;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->confirmations = new RecordingSignInAddressConfirmations;
        $this->app->instance(SignInAddressConfirmations::class, $this->confirmations);
    }

    /**
     * The form requests the operations of this test bind.
     *
     * @return list<class-string>
     */
    #[\Override]
    protected function formRequests(): array
    {
        return [ChangeSignInAddressForPersonRequest::class];
    }

    public function test_a_key_records_the_check_once_and_it_names_the_key_and_no_person(): void
    {
        $made = $this->addressKey();
        $person = $this->people->withSignIn();
        $headers = KeysAlone::headers($made);
        $address = 'new-'.bin2hex(random_bytes(4)).'@example.org';

        $first = $this->change($person, $headers, $address)->assertStatus(202)->assertHeader('Cache-Control', 'no-store');
        $second = $this->change($person, $headers, $address)->assertStatus(202);

        $this->assertSame($first->getContent(), $second->getContent(), 'The repeat answers the first.');
        $check = $this->stored(SignInAddressCheck::class)->where('person_id', $person->id)->sole();
        $this->assertSame([null, $made->key->id], [$check->seen_by_person_id, $check->seen_by_integration_key_id]);
        $this->assertCount(1, $this->confirmations->asked);
        $this->assertActorIsTheKey($check->public_id, $made);
        KeyColumnChecks::assertHeld($this, $this->app, 'sign_in_address_checks', $check->id, 'seen', $person->id);
    }

    public function test_a_key_never_changes_its_makers_own_address_and_changes_another_persons(): void
    {
        // The maker holds a role, so the key holds the global admin permission too, which a change of a
        // role holder's address asks.
        $made = $this->key([Permission::MembersPersonChangeSignInAddress, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::SystemGlobalAdmin]);
        $maker = $this->makerOf($made);
        $other = $this->people->withSignIn();

        $this->change($maker, KeysAlone::headers($made))->assertStatus(422)->assertJsonPath('error.code', 'ownRecord');
        $this->assertSame(0, $this->stored(SignInAddressCheck::class)->where('person_id', $maker->id)->count());
        $this->assertSame([], $this->confirmations->asked);
        $this->change($other, KeysAlone::headers($made))->assertStatus(202);

        $this->assertSame([null, $made->key->id], $this->seenBy($other));
    }

    public function test_a_key_without_the_permission_is_refused_and_nothing_is_kept(): void
    {
        $made = $this->key([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $person = $this->people->withSignIn();

        $this->change($person, KeysAlone::headers($made))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');

        $this->assertSame(0, $this->stored(SignInAddressCheck::class)->where('person_id', $person->id)->count());
    }

    public function test_a_person_a_personal_token_and_the_frontends_key_beside_a_persons_token_each_name_the_person(): void
    {
        $permissions = [Permission::MembersPersonChangeSignInAddress, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView];
        [$admin, $as] = $this->signedIn($permissions);
        [$owner, $token] = $this->withPersonalToken($permissions);
        [$beside, $besideHeaders] = $this->besideFrontendKey($permissions);
        $first = $this->people->withSignIn();
        $second = $this->people->withSignIn();
        $third = $this->people->withSignIn();

        $this->change($first, $as)->assertStatus(202);
        $this->change($second, $token)->assertStatus(202);
        $this->change($third, $besideHeaders)->assertStatus(202);

        $this->assertSame([$admin->id, null], $this->seenBy($first));
        $this->assertSame([$owner->id, null], $this->seenBy($second));
        $this->assertSame([$beside->id, null], $this->seenBy($third));
    }

    public function test_while_the_column_is_pending_a_key_is_refused_and_a_persons_change_is_taken(): void
    {
        $made = $this->addressKey();
        [$admin, $as] = $this->signedIn([Permission::MembersPersonChangeSignInAddress, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $person = $this->people->withSignIn();
        $other = $this->people->withSignIn();

        $this->whileColumnIsPending('sign_in_address_checks', 'seen_by_integration_key_id', [SignInAddresses::class], function () use ($made, $as, $admin, $person, $other): void {
            $this->assertUnavailable($this->change($person, KeysAlone::headers($made)));
            $this->change($other, $as)->assertStatus(202);

            $this->assertSame(0, $this->stored(SignInAddressCheck::class)->where('person_id', $person->id)->count());
            $this->assertSame($admin->id, $this->stored(SignInAddressCheck::class)->where('person_id', $other->id)->sole()->seen_by_person_id);
        });
    }

    /**
     * A key given the permission to change another person's sign-in address.
     */
    private function addressKey(): MadeKey
    {
        return $this->key([Permission::MembersPersonChangeSignInAddress, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
    }

    /**
     * Change a person's sign-in address through the API.
     *
     * @param  Person  $person  The person.
     * @param  array<string, string>  $headers  The headers.
     * @param  ?string  $address  The new address; a new one when null.
     * @return TestResponse<Response>
     */
    private function change(Person $person, array $headers, ?string $address = null): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/people/'.$person->public_id.'/changeSignInAddress', ['newAddress' => $address ?? 'new-'.bin2hex(random_bytes(4)).'@example.org', 'idTypeSeen' => 'Passport'], $headers);
    }

    /**
     * Who a person's ID check records as having seen the ID: the person and the key.
     *
     * @param  Person  $person  The person checked.
     * @return array{0: ?int, 1: ?int}
     */
    private function seenBy(Person $person): array
    {
        $check = $this->stored(SignInAddressCheck::class)->where('person_id', $person->id)->sole();

        return [$check->seen_by_person_id, $check->seen_by_integration_key_id];
    }
}
