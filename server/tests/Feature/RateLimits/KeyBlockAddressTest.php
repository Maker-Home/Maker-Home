<?php

declare(strict_types=1);

namespace Tests\Feature\RateLimits;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\BlockedAddresses\BlockAddressRequest;
use App\Http\Requests\PagedListRequest;
use App\Models\RateLimits\BlockedAddress;
use App\Services\Audit\MigrationWindow;
use App\Services\RateLimits\BlockedAddresses;
use App\Support\IntegrationKeys\MadeKey;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\IntegrationKeys\KeyActsTestCase;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * An integration key blocks an address (docs/design.md SEC-63, API-22, AUD-1): a key given the permission
 * to block addresses blocks one, and the block names the key and no person, with the key as its audit
 * entry's actor. The key is given only to a reader who may see integration keys. A key without the
 * permission is refused. A person's block names the person, and so does one by a personal token and one
 * by the frontend's key beside a person's token. Until the migration that keeps the key has run, a key is
 * refused and a person's block is taken. The check holds a block to exactly one who made it.
 */
final class KeyBlockAddressTest extends KeyActsTestCase
{
    /**
     * The form requests the operations of this test bind.
     *
     * @return list<class-string>
     */
    #[\Override]
    protected function formRequests(): array
    {
        return [BlockAddressRequest::class, PagedListRequest::class];
    }

    public function test_a_key_blocks_an_address_and_the_block_names_the_key_and_no_person(): void
    {
        $made = $this->blockKey();

        $response = $this->block(KeysAlone::headers($made))->assertStatus(201)->assertJsonPath('blockedByPersonId', null);

        $block = $this->stored(BlockedAddress::class)->where('public_id', $response->json('id'))->sole();
        $this->assertSame([null, $made->key->id], [$block->blocked_by_person, $block->blocked_by_integration_key_id]);
        $this->assertActorIsTheKey($block->public_id, $made);
    }

    public function test_the_key_is_given_only_to_a_reader_who_may_see_integration_keys(): void
    {
        $made = $this->blockKey();
        $id = (string) $this->block(KeysAlone::headers($made))->assertStatus(201)->json('id');
        [, $seeing] = $this->signedIn([Permission::SystemBlockedAddressView, Permission::SystemSecurityEventView, Permission::SystemIntegrationKeyView]);
        $unseeing = KeysAlone::headers($this->key([Permission::SystemBlockedAddressView, Permission::SystemSecurityEventView]));

        $this->assertSame($made->key->public_id, $this->listed($id, $seeing)['blockedByIntegrationKey']['id'] ?? null);
        $this->assertSame($made->key->public_id, $this->listed($id, $unseeing)['blockedByIntegrationKey']['id'] ?? null, 'A caller who may not read keys is given the key that blocked it.');
    }

    public function test_a_key_without_the_permission_is_refused_and_nothing_is_blocked(): void
    {
        $made = $this->key([Permission::SystemBlockedAddressView, Permission::SystemSecurityEventView]);

        $this->block(KeysAlone::headers($made))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');

        $this->assertSame(0, $this->stored(BlockedAddress::class)->where('blocked_by_integration_key_id', $made->key->id)->count());
    }

    public function test_a_person_a_personal_token_and_the_frontends_key_beside_a_persons_token_each_name_the_person(): void
    {
        [$admin, $as] = $this->signedIn([Permission::SystemBlockedAddressCreate, Permission::SystemBlockedAddressDelete]);
        [$owner, $token] = $this->withPersonalToken([Permission::SystemBlockedAddressCreate, Permission::SystemBlockedAddressDelete]);
        [$beside, $besideHeaders] = $this->besideFrontendKey([Permission::SystemBlockedAddressCreate, Permission::SystemBlockedAddressDelete]);

        $byPerson = (string) $this->block($as)->assertStatus(201)->assertJsonPath('blockedByPersonId', $admin->public_id)->json('id');
        $byToken = (string) $this->block($token)->assertStatus(201)->json('id');
        $byFrontend = (string) $this->block($besideHeaders)->assertStatus(201)->json('id');

        $this->assertSame([$admin->public_id, null], $this->blockedBy($byPerson));
        $this->assertSame([$owner->public_id, null], $this->blockedBy($byToken));
        $this->assertSame([$beside->public_id, null], $this->blockedBy($byFrontend));
    }

    public function test_while_the_column_is_pending_a_key_is_refused_and_a_persons_block_is_taken(): void
    {
        $made = $this->blockKey();
        [$admin, $as] = $this->signedIn([Permission::SystemBlockedAddressCreate, Permission::SystemBlockedAddressDelete]);

        $this->whileColumnIsPending('blocked_addresses', 'blocked_by_integration_key_id', [BlockedAddresses::class], function () use ($made, $as, $admin): void {
            $this->assertUnavailable($this->block(KeysAlone::headers($made)));
            $byPerson = (string) $this->block($as)->assertStatus(201)->json('id');

            $this->assertSame($admin->public_id, $this->stored(BlockedAddress::class)->where('public_id', $byPerson)->sole()->blocked_by_person);
        });
    }

    public function test_the_check_holds_a_block_to_exactly_one_who_made_it(): void
    {
        $made = $this->blockKey();
        $id = (string) $this->block(KeysAlone::headers($made))->assertStatus(201)->json('id');
        $person = $this->people->person();

        foreach ([['blocked_by_person' => $person->public_id], ['blocked_by_integration_key_id' => null]] as $broken) {
            DB::beginTransaction();
            try {
                $this->app->make(MigrationWindow::class)->during(static function () use ($id, $broken): void {
                    DB::table('blocked_addresses')->where('public_id', $id)->update($broken);
                });
                $this->fail('The check refuses a block by both, or by nobody.');
            } catch (QueryException $refused) {
                $this->assertStringContainsString('blocked_addresses_one_blocked_by', $refused->getMessage());
            } finally {
                DB::rollBack();
            }
        }
    }

    /**
     * A key given the permission to block addresses.
     */
    private function blockKey(): MadeKey
    {
        return $this->key([Permission::SystemBlockedAddressCreate, Permission::SystemBlockedAddressDelete]);
    }

    /**
     * Block an address of the documentation range, none the test calls from, through the API.
     *
     * @param  array<string, string>  $headers  The headers.
     * @return TestResponse<Response>
     */
    private function block(array $headers): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/blockedAddresses', ['range' => '198.51.100.'.random_int(1, 254), 'reason' => 'Probing the sign-in pages.'], $headers);
    }

    /**
     * A block as the list gives it to a reader, found by its id across the pages.
     *
     * @param  string  $id  The block's public id.
     * @param  array<string, string>  $headers  The reader's headers.
     * @return array<string, mixed>
     */
    private function listed(string $id, array $headers): array
    {
        $cursor = null;
        do {
            $page = $this->callOperation('GET', '/api/v1/blockedAddresses?limit=100'.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $headers)->assertStatus(200);
            foreach ((array) $page->json('items') as $item) {
                if (is_array($item) && ($item['id'] ?? null) === $id) {
                    return $item;
                }
            }
            $next = $page->json('nextCursor');
            $cursor = is_string($next) ? $next : null;
        } while ($cursor !== null);
        $this->fail('The block is listed.');
    }

    /**
     * Who a block records as having made it: the person's public id and the key.
     *
     * @param  string  $id  The block's public id.
     * @return array{0: ?string, 1: ?int}
     */
    private function blockedBy(string $id): array
    {
        $block = $this->stored(BlockedAddress::class)->where('public_id', $id)->sole();

        return [$block->blocked_by_person, $block->blocked_by_integration_key_id];
    }
}
