<?php

declare(strict_types=1);

namespace Tests\Feature\SignIn;

use App\Contracts\People\SignInAddressConfirmations;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\Clients\ChangeClientRequest;
use App\Http\Requests\People\ChangePersonRequest;
use App\Http\Requests\SignIn\ChangeSignInAddressForPersonRequest;
use App\Models\SignIn\Client;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Api\GuardedWrites;
use Tests\Support\IntegrationKeys\KeyActsTestCase;
use Tests\Support\People\RecordingSignInAddressConfirmations;

/**
 * The writes of sign-in take their record's tag (docs/design.md API-26, API-14, MEM-20), the clock stopped: a
 * client's change and removal take the client's. Each is refused without it and from a tag another's change moved past, with nothing written and
 * no audit entry, and taken from the current one; a change answers the client with its new tag. A weak tag and
 * `*` are refused as malformed. A personal token and an integration key are held to it as a person is, and a key
 * that may manage clients and not see them changes one with no tag, and with a stale one. A change of a person's
 * sign-in address made for them makes an ID check and a request to confirm and changes nothing of the person until
 * it is confirmed, so it takes no tag, and is taken after another field of the person changed.
 *
 * Its tests take seconds, so they are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class SignInTagsTest extends KeyActsTestCase
{
    use GuardedWrites;

    /** What the caller who reads and writes clients and sign-in addresses holds. */
    private const array WRITER = [Permission::SystemClientView, Permission::SystemClientCreate, Permission::SystemClientDelete, Permission::SystemClientEdit, Permission::MembersPersonChangeSignInAddress, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView];

    private RecordingSignInAddressConfirmations $confirmations;

    /** @var ?array<string, string> The headers of the other admin, who changes a record meanwhile. */
    private ?array $other = null;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->confirmations = new RecordingSignInAddressConfirmations;
        $this->app->instance(SignInAddressConfirmations::class, $this->confirmations);
    }

    /**
     * @return list<class-string>
     */
    #[\Override]
    protected function formRequests(): array
    {
        return [ChangeClientRequest::class, ChangeSignInAddressForPersonRequest::class, ChangePersonRequest::class];
    }

    public function test_each_write_of_sign_in_is_refused_without_the_tag_and_from_a_stale_one_and_taken_from_the_current_one(): void
    {
        [, $as] = $this->signedIn(self::WRITER);

        $this->assertRefusedWithoutTag($this->writes(), $as);
        $this->assertStaleRefusedAndCurrentTaken($this->writes(), $as);
    }

    public function test_a_weak_tag_and_any_tag_are_refused_as_malformed(): void
    {
        [, $as] = $this->signedIn(self::WRITER);

        $this->assertWeakAndAnyRefused($this->writes()['changeClient'], $as);
    }

    public function test_a_personal_token_and_an_integration_key_are_held_to_the_tag_as_a_person_is(): void
    {
        [, $token] = $this->withPersonalToken(self::WRITER);
        $key = $this->key([Permission::SystemClientView, Permission::SystemClientCreate, Permission::SystemClientDelete, Permission::SystemClientEdit]);

        $this->assertGuardedFor($this->writes()['changeClient'], $token, 'A personal token');
        $this->assertGuardedFor($this->writes()['changeClient'], ['MH-Integration-Key' => $key->text->text()], 'An integration key');
    }

    public function test_a_key_that_may_manage_clients_and_not_see_them_changes_one_with_no_tag_and_with_a_stale_one(): void
    {
        $blind = ['MH-Integration-Key' => $this->key([Permission::SystemClientCreate, Permission::SystemClientDelete, Permission::SystemClientEdit])->text->text()];
        [, $reader] = $this->signedIn(self::WRITER);

        $this->assertTakenWithoutReading($this->writes()['changeClient'], $blind, $reader);
    }

    public function test_a_change_of_a_persons_sign_in_address_made_for_them_takes_no_tag_as_it_changes_nothing_of_them_until_confirmed(): void
    {
        [, $as] = $this->signedIn(self::WRITER);
        $other = $this->other ??= $this->signedIn([...self::WRITER, Permission::MembersPersonEdit, Permission::MembersPersonSendEmailConfirmationLink])[1];
        $read = '/api/v1/people/'.$this->people->withSignIn()->public_id;
        $asked = count($this->confirmations->asked);
        $this->callOperation('PATCH', $read, ['displayName' => 'Renamed '.bin2hex(random_bytes(3))], $this->withTagOf($read, $other))->assertStatus(200);

        $this->callOperation('POST', $read.'/changeSignInAddress', ['newAddress' => 'new-'.bin2hex(random_bytes(4)).'@example.org', 'idTypeSeen' => 'Passport'], $as)->assertStatus(202);
        $this->assertSame($asked + 1, count($this->confirmations->asked));
    }

    /**
     * Each guarded write of sign-in, on a record of its own.
     *
     * @return array<string, array{record: \Closure(): string, write: \Closure(string, array<string, string>): TestResponse<Response>, meanwhile: \Closure(string): void, stored: \Closure(string): mixed}>
     */
    private function writes(): array
    {
        $other = $this->other ??= $this->signedIn([...self::WRITER, Permission::MembersPersonEdit, Permission::MembersPersonSendEmailConfirmationLink])[1];
        $client = fn (): string => '/api/v1/clients/'.$this->callers->client()['client']->public_id;
        $renameClient = function (string $read) use ($other): void {
            $this->callOperation('PATCH', $read, ['name' => 'Renamed '.bin2hex(random_bytes(3))], $this->withTagOf($read, $other))->assertStatus(200);
        };
        $storedClient = static fn (string $read): array => (array) DB::table((new Client)->getTable())->where('public_id', basename($read))->first();

        return [
            'changeClient' => ['record' => $client, 'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('PATCH', $read, ['name' => 'Changed client'], $headers), 'meanwhile' => $renameClient, 'stored' => $storedClient],
            'removeClient' => ['record' => $client, 'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('DELETE', $read, headers: $headers), 'meanwhile' => $renameClient, 'stored' => $storedClient],
        ];
    }
}
