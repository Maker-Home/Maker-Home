<?php

declare(strict_types=1);

namespace Tests\Feature\IntegrationKeys;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\IntegrationKeys\ChangeIntegrationKeyRequest;
use App\Http\Requests\IntegrationKeys\SetIntegrationKeyAllowedNetworksRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Api\GuardedWrites;
use Tests\Support\IntegrationKeys\KeyActsTestCase;

/**
 * The writes of an integration key take the key's tag (docs/design.md API-26, API-22, SEC-29), the clock
 * stopped: its change, its revocation, and the setting and clearing of its networks are each refused without it and from a tag another's change moved
 * past, with nothing written and no audit entry, and taken from the current one, answering the key with its new
 * tag, a revoked key included, which stays on record. A weak tag and `*` are refused as invalidArgument. A personal
 * token and an integration key are held to it as a person is, and a key that may manage keys and not see them
 * changes one with no tag, and with a stale one.
 *
 * Its tests take seconds, so they are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class IntegrationKeyTagsTest extends KeyActsTestCase
{
    use GuardedWrites;

    /** What the caller who reads and writes keys holds. */
    private const array WRITER = [Permission::SystemIntegrationKeyView, Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace];

    /** @var ?array<string, string> The headers of the other admin, who changes a key meanwhile. */
    private ?array $other = null;

    /**
     * @return list<class-string>
     */
    #[\Override]
    protected function formRequests(): array
    {
        return [ChangeIntegrationKeyRequest::class, SetIntegrationKeyAllowedNetworksRequest::class];
    }

    public function test_each_write_of_a_key_is_refused_without_the_tag_and_from_a_stale_one_and_taken_from_the_current_one(): void
    {
        [, $as] = $this->signedIn(self::WRITER);

        $this->assertRefusedWithoutTag($this->writes(), $as);
        $this->assertStaleRefusedAndCurrentTaken($this->writes(), $as);
    }

    public function test_a_weak_tag_and_any_tag_are_refused_as_malformed(): void
    {
        [, $as] = $this->signedIn(self::WRITER);

        $this->assertWeakAndAnyRefused($this->writes()['changeIntegrationKey'], $as);
    }

    public function test_a_personal_token_and_an_integration_key_are_held_to_the_tag_as_a_person_is(): void
    {
        [, $token] = $this->withPersonalToken(self::WRITER);
        $key = $this->key(self::WRITER);

        $this->assertGuardedFor($this->writes()['changeIntegrationKey'], $token, 'A personal token');
        $this->assertGuardedFor($this->writes()['changeIntegrationKey'], ['MH-Integration-Key' => $key->text->text()], 'An integration key');
    }

    public function test_a_key_that_may_manage_keys_and_not_see_them_changes_one_with_no_tag_and_with_a_stale_one(): void
    {
        $blind = ['MH-Integration-Key' => $this->key([Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace])->text->text()];
        [, $reader] = $this->signedIn(self::WRITER);

        $this->assertTakenWithoutReading($this->writes()['changeIntegrationKey'], $blind, $reader);
    }

    /**
     * Each guarded write of a key, on a key of its own.
     *
     * @return array<string, array{record: \Closure(): string, write: \Closure(string, array<string, string>): TestResponse<Response>, meanwhile: \Closure(string): void, stored: \Closure(string): mixed}>
     */
    private function writes(): array
    {
        $other = $this->other ??= $this->signedIn(self::WRITER)[1];
        $key = fn (): string => '/api/v1/integrationKeys/'.$this->key([])->key->public_id;
        $rename = function (string $read) use ($other): void {
            $this->callOperation('PATCH', $read, ['name' => 'Renamed '.bin2hex(random_bytes(3))], $this->withTagOf($read, $other))->assertStatus(200);
        };
        $stored = static fn (string $read): array => (array) DB::table('integration_keys')->where('public_id', basename($read))->first();

        return [
            'changeIntegrationKey' => ['record' => $key, 'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('PATCH', $read, ['name' => 'Changed key'], $headers), 'meanwhile' => $rename, 'stored' => $stored],
            'revokeIntegrationKey' => ['record' => $key, 'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('DELETE', $read, headers: $headers), 'meanwhile' => $rename, 'stored' => $stored],
            'setIntegrationKeyAllowedNetworks' => ['record' => $key, 'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('PUT', $read.'/allowedNetworks', ['buildingNetwork' => true, 'ranges' => []], $headers), 'meanwhile' => $rename, 'stored' => $stored],
            'clearIntegrationKeyAllowedNetworks' => ['record' => $key, 'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('DELETE', $read.'/allowedNetworks', headers: $headers), 'meanwhile' => $rename, 'stored' => $stored],
        ];
    }
}
