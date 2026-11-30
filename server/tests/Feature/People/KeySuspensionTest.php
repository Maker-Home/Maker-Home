<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Contracts\People\Suspensions;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\People\SuspendPersonRequest;
use App\Models\People\Person;
use App\Models\People\Suspension;
use App\Services\Audit\MigrationWindow;
use App\Support\IntegrationKeys\MadeKey;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\IntegrationKeys\KeyActsTestCase;
use Tests\Support\IntegrationKeys\KeyColumnChecks;

/**
 * An integration key suspends and reinstates a person (docs/design.md MEM-10, API-22, AUD-1): a key given
 * the permission to suspend people does both, and the suspension names the key as who suspended and who
 * lifted it, and no person, with the key as the audit entries' actor. The key is given only to a reader
 * who may see integration keys. A key without the permission is refused and nothing is written. A
 * person's suspension names the person, and so does one by a personal token and one by the frontend's key
 * beside a person's token. Until the migrations that keep the key have run, a key is refused and a
 * person's suspension is taken. The check holds a suspension to one suspender.
 */
final class KeySuspensionTest extends KeyActsTestCase
{
    /**
     * The form requests the operations of this test bind.
     *
     * @return list<class-string>
     */
    #[\Override]
    protected function formRequests(): array
    {
        return [SuspendPersonRequest::class];
    }

    public function test_a_key_suspends_once_and_the_suspension_names_the_key_and_no_person(): void
    {
        $made = $this->key([Permission::MembersPersonSuspend, Permission::MembersPersonReinstate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $person = $this->people->withSignIn();

        $this->suspend($person, $made)->assertStatus(200)->assertHeader('Cache-Control', 'no-store')->assertJsonPath('id', $person->public_id);
        $this->suspend($person, $made)->assertStatus(409)->assertJsonPath('error.code', 'alreadySuspended');

        $suspension = $this->stored(Suspension::class)->where('person_id', $person->id)->sole();
        $this->assertSame([null, $made->key->id], [$suspension->suspended_by_person_id, $suspension->suspended_by_integration_key_id]);
        $this->assertActorIsTheKey($suspension->public_id, $made);
        $this->assertTrue($this->app->make(Suspensions::class)->isSuspended($person));
        KeyColumnChecks::assertHeld($this, $this->app, 'suspensions', $suspension->id, 'suspended', $person->id);
    }

    public function test_a_key_reinstates_and_the_lifted_suspension_names_the_key(): void
    {
        $made = $this->key([Permission::MembersPersonSuspend, Permission::MembersPersonReinstate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $person = $this->people->withSignIn();
        [$admin, $as] = $this->signedIn([Permission::MembersPersonSuspend, Permission::MembersPersonReinstate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $this->suspend($person, $as)->assertStatus(200);

        $this->callOperation('POST', $this->path($person, 'reinstate'), headers: $this->withTagOf('/api/v1/people/'.$person->public_id, $this->headersOf($made)))->assertStatus(200);
        $this->callOperation('POST', $this->path($person, 'reinstate'), headers: $this->withTagOf('/api/v1/people/'.$person->public_id, $this->headersOf($made)))->assertStatus(200);

        $suspension = $this->stored(Suspension::class)->where('person_id', $person->id)->sole();
        $this->assertSame([$admin->id, null], [$suspension->suspended_by_person_id, $suspension->suspended_by_integration_key_id], 'A person\'s suspension names the person.');
        $this->assertSame([null, $made->key->id], [$suspension->lifted_by_person_id, $suspension->lifted_by_integration_key_id]);
        $this->assertActorIsTheKey($suspension->public_id, $made);
        $this->assertFalse($this->app->make(Suspensions::class)->isSuspended($person));
        KeyColumnChecks::assertHeld($this, $this->app, 'suspensions', $suspension->id, 'lifted', $admin->id);
    }

    public function test_the_key_that_suspended_is_given_only_to_a_reader_who_may_see_integration_keys(): void
    {
        $made = $this->key([Permission::MembersPersonSuspend, Permission::MembersPersonReinstate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $person = $this->people->withSignIn();
        $this->suspend($person, $made)->assertStatus(200);
        [, $seeing] = $this->signedIn([Permission::MembersPersonSuspend, Permission::MembersPersonReinstate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::SystemIntegrationKeyView]);
        [, $unseeing] = $this->signedIn([Permission::MembersPersonSuspend, Permission::MembersPersonReinstate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);

        $this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $seeing)->assertStatus(200)
            ->assertJsonPath('suspension.suspendedBy', null)->assertJsonPath('suspension.suspendedByIntegrationKey.id', $made->key->public_id);
        $this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $unseeing)->assertStatus(200)
            ->assertJsonPath('suspension.suspendedBy', null)->assertJsonPath('suspension.suspendedByIntegrationKey.id', $made->key->public_id);
    }

    public function test_a_key_without_the_permission_is_refused_and_nothing_is_written(): void
    {
        $made = $this->key([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $person = $this->people->withSignIn();

        $this->suspend($person, $made)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('POST', $this->path($person, 'reinstate'), headers: $this->withTagOf('/api/v1/people/'.$person->public_id, $this->headersOf($made)))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');

        $this->assertSame(0, $this->stored(Suspension::class)->where('person_id', $person->id)->count());
    }

    public function test_a_person_a_personal_token_and_the_frontends_key_beside_a_persons_token_each_name_the_person(): void
    {
        $permissions = [Permission::MembersPersonSuspend, Permission::MembersPersonReinstate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView];
        [$admin, $as] = $this->signedIn($permissions);
        [$owner, $token] = $this->withPersonalToken($permissions);
        [$beside, $besideHeaders] = $this->besideFrontendKey($permissions);
        $first = $this->people->withSignIn();
        $second = $this->people->withSignIn();
        $third = $this->people->withSignIn();

        $this->suspend($first, $as)->assertStatus(200);
        $this->suspend($second, $token)->assertStatus(200);
        $this->suspend($third, $besideHeaders)->assertStatus(200);
        $this->callOperation('POST', $this->path($first, 'reinstate'), headers: $this->withTagOf('/api/v1/people/'.$first->public_id, $token))->assertStatus(200);

        $this->assertSame([$admin->id, null], $this->suspendersOf($first));
        $this->assertSame([$owner->id, null], $this->suspendersOf($second));
        $this->assertSame([$beside->id, null], $this->suspendersOf($third));
        $lifted = $this->stored(Suspension::class)->where('person_id', $first->id)->sole();
        $this->assertSame([$owner->id, null], [$lifted->lifted_by_person_id, $lifted->lifted_by_integration_key_id]);
    }

    public function test_while_the_columns_are_pending_a_key_is_refused_and_a_persons_suspension_is_taken(): void
    {
        $made = $this->key([Permission::MembersPersonSuspend, Permission::MembersPersonReinstate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        [$admin, $as] = $this->signedIn([Permission::MembersPersonSuspend, Permission::MembersPersonReinstate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $person = $this->people->withSignIn();
        $other = $this->people->withSignIn();

        $this->whileColumnIsPending('suspensions', 'suspended_by_integration_key_id', [Suspensions::class], function () use ($made, $as, $admin, $person, $other): void {
            $this->assertUnavailable($this->suspend($person, $made));
            $this->suspend($other, $as)->assertStatus(200);

            $this->assertSame(0, $this->stored(Suspension::class)->where('person_id', $person->id)->count());
            $this->assertSame($admin->id, $this->stored(Suspension::class)->where('person_id', $other->id)->sole()->suspended_by_person_id);
        });
        $this->suspend($person, $as)->assertStatus(200);
        $this->whileColumnIsPending('suspensions', 'lifted_by_integration_key_id', [Suspensions::class], function () use ($made, $person): void {
            $this->assertUnavailable($this->callOperation('POST', $this->path($person, 'reinstate'), headers: $this->withTagOf('/api/v1/people/'.$person->public_id, $this->headersOf($made))));

            $this->assertTrue($this->app->make(Suspensions::class)->isSuspended($person));
        });
    }

    public function test_the_check_holds_a_suspension_to_one_suspender(): void
    {
        [, $as] = $this->signedIn([Permission::MembersPersonSuspend, Permission::MembersPersonReinstate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $person = $this->people->withSignIn();
        $this->suspend($person, $as)->assertStatus(200);
        $suspension = $this->stored(Suspension::class)->where('person_id', $person->id)->sole();

        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function () use ($suspension): void {
                DB::table('suspensions')->where('id', $suspension->id)->update(['suspended_by_person_id' => null]);
            });
            $this->fail('The check refuses a suspension by nobody.');
        } catch (QueryException $refused) {
            $this->assertStringContainsString('suspensions_one_suspended_by', $refused->getMessage());
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Suspend a person through the API.
     *
     * @param  Person  $person  The person.
     * @param  MadeKey|array<string, string>  $as  The key, or the headers of a person's call.
     * @return TestResponse<Response>
     */
    private function suspend(Person $person, MadeKey|array $as): TestResponse
    {
        return $this->callOperation('POST', $this->path($person, 'suspend'), ['reason' => 'Left the door propped open.'], $this->withTagOf('/api/v1/people/'.$person->public_id, $as instanceof MadeKey ? $this->headersOf($as) : $as));
    }

    /**
     * The headers of a key's call.
     *
     * @param  MadeKey  $made  The key.
     * @return array<string, string>
     */
    private function headersOf(MadeKey $made): array
    {
        return ['MH-Integration-Key' => $made->text->text()];
    }

    /**
     * The path of a custom method on a person.
     *
     * @param  Person  $person  The person.
     * @param  string  $verb  The method: suspend or reinstate.
     */
    private function path(Person $person, string $verb): string
    {
        return '/api/v1/people/'.$person->public_id.'/'.$verb;
    }

    /**
     * Who a person's suspension records as having suspended them: the person and the key.
     *
     * @param  Person  $person  The person suspended.
     * @return array{0: ?int, 1: ?int}
     */
    private function suspendersOf(Person $person): array
    {
        $suspension = $this->stored(Suspension::class)->where('person_id', $person->id)->sole();

        return [$suspension->suspended_by_person_id, $suspension->suspended_by_integration_key_id];
    }
}
