<?php

declare(strict_types=1);

namespace Tests\Feature\IdentityChecks;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\IdentityChecks\RecordIdentityCheckRequest;
use App\Models\IdentityChecks\IdentityCheck;
use App\Models\People\Person;
use App\Services\IdentityChecks\IdentityChecks;
use App\Services\People\LegalNameLocks;
use App\Support\IntegrationKeys\MadeKey;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\IntegrationKeys\KeyActsTestCase;
use Tests\Support\IntegrationKeys\KeyColumnChecks;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * An integration key records an identity check (docs/design.md MEM-18, CERT-15, API-22, AUD-1): a key given
 * the permission records one, once for a repeat with the same idempotency key, and the check names the
 * key as who recorded it and no person, with the key as its audit entry's actor. A key's check counts as an
 * admin's does: for a certification that requires one and for the lock on the legal name. A key acts
 * within its maker's authority, so it never records its maker's own. The key is given only to a reader who
 * may see integration keys. A key without the permission is refused. A person's check names the person,
 * and so does one by a personal token and one by the frontend's key beside a person's token. Until the
 * migration that keeps the key has run, a key is refused and a person's check is taken.
 */
final class KeyIdentityCheckTest extends KeyActsTestCase
{
    /**
     * The form requests the operations of this test bind.
     *
     * @return list<class-string>
     */
    #[\Override]
    protected function formRequests(): array
    {
        return [RecordIdentityCheckRequest::class];
    }

    public function test_a_key_records_a_check_once_and_it_names_the_key_and_no_person(): void
    {
        $made = $this->checkKey();
        $person = $this->people->person();
        $headers = KeysAlone::headers($made);

        $first = $this->record($person, $headers)->assertStatus(201)->assertHeader('Cache-Control', 'no-store')->assertJsonPath('checkedBy', null);
        $second = $this->record($person, $headers)->assertStatus(201);

        $this->assertSame($first->json('id'), $second->json('id'), 'The repeat answers the first.');
        $check = $this->stored(IdentityCheck::class)->where('person_id', $person->id)->sole();
        $this->assertSame([null, $made->key->id], [$check->checked_by_person_id, $check->checked_by_integration_key_id]);
        $this->assertActorIsTheKey($check->public_id, $made);
        KeyColumnChecks::assertHeld($this, $this->app, 'identity_checks', $check->id, 'checked', $this->people->person()->id);
    }

    public function test_a_keys_check_counts_for_a_certifications_requirement_and_the_lock_on_the_legal_name(): void
    {
        $made = $this->checkKey();
        $person = $this->people->person();
        $unchecked = $this->people->person();

        $this->record($person, KeysAlone::headers($made))->assertStatus(201);

        $this->assertSame([$person->id], array_keys($this->app->make(IdentityChecks::class)->latestOf([$person->id, $unchecked->id])));
        $this->assertTrue($this->app->make(LegalNameLocks::class)->isLocked($person));
        $this->assertFalse($this->app->make(LegalNameLocks::class)->isLocked($unchecked));
    }

    public function test_the_key_is_given_only_to_a_reader_who_may_see_integration_keys(): void
    {
        $made = $this->checkKey();
        $person = $this->people->person();
        $this->record($person, KeysAlone::headers($made))->assertStatus(201);
        [, $seeing] = $this->signedIn([Permission::MembersIdentityCheckCreate, Permission::MembersIdentityCheckView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::SystemIntegrationKeyView]);
        [, $unseeing] = $this->signedIn([Permission::MembersIdentityCheckCreate, Permission::MembersIdentityCheckView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);

        $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/identityChecks', headers: $seeing)->assertStatus(200)
            ->assertJsonPath('items.0.checkedByIntegrationKey.id', $made->key->public_id);
        $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/identityChecks', headers: $unseeing)->assertStatus(200)
            ->assertJsonPath('items.0.checkedByIntegrationKey.id', $made->key->public_id)->assertJsonPath('items.0.checkedBy', null);
    }

    public function test_a_key_never_records_its_makers_own_check_and_records_another_persons(): void
    {
        $made = $this->checkKey();
        $maker = $this->makerOf($made);

        $this->record($maker, KeysAlone::headers($made))->assertStatus(422)->assertJsonPath('error.code', 'ownRecord');
        $this->assertSame(0, $this->stored(IdentityCheck::class)->where('person_id', $maker->id)->count());
        $this->record($this->people->person(), KeysAlone::headers($made))->assertStatus(201);
    }

    public function test_a_key_without_the_permission_is_refused_and_nothing_is_recorded(): void
    {
        $made = $this->key([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $person = $this->people->person();

        $this->record($person, KeysAlone::headers($made))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');

        $this->assertSame(0, $this->stored(IdentityCheck::class)->where('person_id', $person->id)->count());
    }

    public function test_a_person_a_personal_token_and_the_frontends_key_beside_a_persons_token_each_name_the_person(): void
    {
        $permissions = [Permission::MembersIdentityCheckCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView];
        [$admin, $as] = $this->signedIn($permissions);
        [$owner, $token] = $this->withPersonalToken($permissions);
        [$beside, $besideHeaders] = $this->besideFrontendKey($permissions);
        $first = $this->people->person();
        $second = $this->people->person();
        $third = $this->people->person();

        $this->record($first, $as)->assertStatus(201)->assertJsonPath('checkedBy.id', $admin->public_id);
        $this->record($second, $token)->assertStatus(201);
        $this->record($third, $besideHeaders)->assertStatus(201);

        $this->assertSame([$admin->id, null], $this->checkersOf($first));
        $this->assertSame([$owner->id, null], $this->checkersOf($second));
        $this->assertSame([$beside->id, null], $this->checkersOf($third));
    }

    public function test_while_the_column_is_pending_a_key_is_refused_and_a_persons_check_is_taken(): void
    {
        $made = $this->checkKey();
        [$admin, $as] = $this->signedIn([Permission::MembersIdentityCheckCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $person = $this->people->person();
        $other = $this->people->person();

        $this->whileColumnIsPending('identity_checks', 'checked_by_integration_key_id', [], function () use ($made, $as, $admin, $person, $other): void {
            $this->assertUnavailable($this->record($person, KeysAlone::headers($made)));
            $this->record($other, $as)->assertStatus(201);

            $this->assertSame(0, $this->stored(IdentityCheck::class)->where('person_id', $person->id)->count());
            $this->assertSame($admin->id, $this->stored(IdentityCheck::class)->where('person_id', $other->id)->sole()->checked_by_person_id);
        });
    }

    /**
     * A key given the permission to record identity checks.
     */
    private function checkKey(): MadeKey
    {
        return $this->key([Permission::MembersIdentityCheckCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
    }

    /**
     * Record a check of a person's passport through the API.
     *
     * @param  Person  $person  The person.
     * @param  array<string, string>  $headers  The headers.
     * @return TestResponse<Response>
     */
    private function record(Person $person, array $headers): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/people/'.$person->public_id.'/identityChecks', ['documentType' => 'passport'], $headers);
    }

    /**
     * Who a person's check records as having checked: the person and the key.
     *
     * @param  Person  $person  The person checked.
     * @return array{0: ?int, 1: ?int}
     */
    private function checkersOf(Person $person): array
    {
        $check = $this->stored(IdentityCheck::class)->where('person_id', $person->id)->sole();

        return [$check->checked_by_person_id, $check->checked_by_integration_key_id];
    }
}
