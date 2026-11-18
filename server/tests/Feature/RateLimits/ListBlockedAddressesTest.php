<?php

declare(strict_types=1);

namespace Tests\Feature\RateLimits;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;

/**
 * The operation listBlockedAddresses (docs/design.md SEC-7, API-5): the blocks that hold now, the newest
 * first, a page at a time; one that has ended is not listed.
 */
final class ListBlockedAddressesTest extends RateLimitsTestCase
{
    public function test_the_blocks_that_hold_are_listed_newest_first_a_page_at_a_time_and_not_stored(): void
    {
        [$adminId, $as] = $this->person();
        $this->permissions->hold($adminId, Permission::SystemAddressBlock);
        $this->permissions->hold($adminId, Permission::SystemRateLimitView);
        $older = $this->ownAddress();
        $first = $this->ownAddress();
        $second = $this->ownIpv6Prefix().'::/64';
        $ending = $this->ownAddress();
        // The oldest of the test's own, so that a page of three has a next page whatever else is there.
        $this->callOperation('POST', '/api/v1/blockedAddresses', ['range' => $older, 'reason' => 'Older.'], $as)->assertStatus(201);
        $this->callOperation('POST', '/api/v1/blockedAddresses', ['range' => $first, 'reason' => 'First.'], $as)->assertStatus(201);
        $this->callOperation('POST', '/api/v1/blockedAddresses', ['range' => $second, 'reason' => 'Second.'], $as)->assertStatus(201);
        $this->callOperation('POST', '/api/v1/blockedAddresses', ['range' => $ending, 'reason' => 'Soon over.', 'endsAt' => now()->addMinutes(5)->format('Y-m-d\TH:i:sP')], $as)->assertStatus(201);

        $page = $this->callOperation('GET', '/api/v1/blockedAddresses?limit=3', headers: $as);

        $page->assertStatus(200);
        $this->assertSame('no-store', $page->headers->get('Cache-Control'));
        $this->assertSame(['items', 'nextCursor'], array_keys((array) $page->json()));
        $this->assertSame([$ending, $second, $first], array_column((array) $page->json('items'), 'range'));
        $this->assertSame(['id', 'range', 'reason', 'blockedByPersonId', 'createdAt', 'endsAt'], array_keys((array) $page->json('items.0')));
        $this->assertIsString($page->json('nextCursor'));
        $this->assertSame($older, $this->callOperation('GET', '/api/v1/blockedAddresses?limit=1&cursor='.urlencode((string) $page->json('nextCursor')), headers: $as)->json('items.0.range'));
        $next = $this->callOperation('GET', '/api/v1/blockedAddresses?limit=1&cursor='.urlencode((string) $this->callOperation('GET', '/api/v1/blockedAddresses?limit=1', headers: $as)->json('nextCursor')), headers: $as);
        $this->assertSame($second, $next->json('items.0.range'));

        $this->travel(6)->minutes();
        $this->assertSame([$second, $first], array_column((array) $this->callOperation('GET', '/api/v1/blockedAddresses?limit=2', headers: $as)->json('items'), 'range'));
    }

    public function test_an_undeclared_input_field_and_a_cursor_it_did_not_give_are_refused(): void
    {
        [$adminId, $as] = $this->person();
        $this->permissions->hold($adminId, Permission::SystemRateLimitView);

        $this->callOperation('GET', '/api/v1/blockedAddresses?range=1.2.3.4', headers: $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['range']]]);
        $this->callOperation('GET', '/api/v1/blockedAddresses?cursor=madeUp', headers: $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['cursor']]]);
    }

    public function test_the_operation_refuses_what_its_declarations_refuse(): void
    {
        [, $as] = $this->person();
        [$memberId, $personal] = $this->person(TokenScope::PersonalToken);
        $this->permissions->hold($memberId, Permission::SystemRateLimitView);

        $this->callOperation('GET', '/api/v1/blockedAddresses')->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        $this->callOperation('GET', '/api/v1/blockedAddresses', headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/blockedAddresses', headers: $personal)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
    }
}
