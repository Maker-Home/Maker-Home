<?php

declare(strict_types=1);

namespace Tests\Feature\Pricing;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Models\Pricing\DiscountCode;
use App\Services\Pricing\DiscountCodes;
use App\Support\Pricing\DiscountCodeChange;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * readDiscountCodeNeighbors (docs/design.md ADM-1, PAY-17): a code's place in the list of discount codes,
 * the newest first, as listing the codes gives it. The codes on either side are those beside it on the
 * list's own pages, an ended one among them, with its place and the list's total, each named by its code;
 * every caller the list answers steps through it, a personal token and an integration key as a person
 * holding the permission does; every caller the list refuses is refused here in the same words and counted
 * the same; and the call is refused for an id that names no code and for a field, since the list takes no
 * filter.
 */
final class ReadDiscountCodeNeighborsTest extends PricingTestCase
{
    public function test_the_codes_on_either_side_are_those_beside_it_on_the_lists_own_pages(): void
    {
        $made = $this->madeCodes(5);
        [, $as] = $this->signedIn([Permission::MoneyDiscountCodeView]);

        $walked = $this->assertStepsAsListed($as, $made, 'a viewer');

        $this->assertSame(array_map(static fn (DiscountCode $code): string => $code->public_id, array_reverse($made)), array_slice($walked, 0, 5), 'The newest first.');
        $second = $this->neighborsOf($made[3], $as)->assertStatus(200);
        $this->assertSame([$made[4]->code, $made[2]->code], [$second->json('previous.name'), $second->json('next.name')], 'A neighbor is named by its code, as the list gives it.');
        $this->assertSame(['etag', 'previous', 'next', 'place', 'totalSize', 'totalSizeIsMore', 'inList'], array_keys((array) $second->json()));
    }

    public function test_an_ended_code_stands_in_the_list_and_is_a_neighbor(): void
    {
        $made = $this->madeCodes(3);
        $ended = $this->app->make(DiscountCodes::class)->change($made[1], new DiscountCodeChange([], endsNow: true));
        $this->assertInstanceOf(DiscountCode::class, $ended);
        [, $as] = $this->signedIn([Permission::MoneyDiscountCodeView]);

        $this->assertStepsAsListed($as, $made, 'an ended code');

        $this->assertSame($made[1]->public_id, $this->neighborsOf($made[2], $as)->json('next.id'));
        $placed = $this->neighborsOf($made[1], $as);
        $this->assertSame([$made[2]->public_id, $made[0]->public_id, 2, true], [$placed->json('previous.id'), $placed->json('next.id'), $placed->json('place'), $placed->json('inList')]);
    }

    public function test_for_every_type_of_caller_the_list_answers_each_codes_neighbors_are_the_rows_beside_it_on_every_page(): void
    {
        $made = $this->madeCodes(4);
        [$viewer, $asViewer] = $this->signedIn([Permission::MoneyDiscountCodeView]);
        $callers = [
            'a role that gives the permission' => $asViewer,
            'a personal token of that person' => $this->signedInWithPersonalToken(person: $viewer)[1],
            'an integration key given the permission' => $this->keyWith([Permission::MoneyDiscountCodeView]),
            'a person who may change codes and view them' => $this->signedIn([Permission::MoneyDiscountCodeView, Permission::MoneyDiscountCodeEdit])[1],
        ];

        foreach ($callers as $who => $headers) {
            $walked = $this->assertStepsAsListed($headers, $made, $who);
            $this->assertSame(array_map(static fn (DiscountCode $code): string => $code->public_id, array_reverse($made)), array_slice($walked, 0, 4), "{$who} steps through the codes the list gives them.");
        }
    }

    public function test_every_caller_the_list_refuses_is_refused_in_the_same_words_and_counted_the_same(): void
    {
        $code = $this->pricing->shareCode();
        [$viewer] = $this->signedIn([Permission::MoneyDiscountCodeView]);
        $narrowed = $this->callers->withPersonalToken($viewer, [TokenScope::MembersRead, TokenScope::RolePowers])['headers'];
        $lapsed = $this->callers->signedIn(null, null, false);
        $this->grantPermissionsTo($lapsed['person'], [Permission::MoneyDiscountCodeView]);
        $callers = [
            'no credential' => [[], 401],
            'a person without the permission' => [$this->signedIn()[1], 403],
            'a person who may only make codes' => [$this->signedIn([Permission::MoneyDiscountCodeCreate])[1], 403],
            'a personal token whose person lacks it' => [$this->signedInWithPersonalToken()[1], 403],
            'an integration key without it' => [$this->keyWith([Permission::MoneyDiscountCodeClaimView]), 403],
            'an admin whose powers are not live' => [$lapsed['headers'], 403],
            'a personal token narrowed to reading members, of a person who holds the permission' => [$narrowed, 403],
        ];

        foreach ($callers as $who => [$headers, $status]) {
            $before = $this->refusalsCounted();
            $listed = $this->callOperation('GET', '/api/v1/discountCodes', headers: $headers)->assertStatus($status);
            $countedByList = $this->refusalsCounted() - $before;
            $placed = $this->neighborsOf($code, $headers)->assertStatus($status);

            $this->assertSame($listed->json('error'), $placed->json('error'), "{$who}: refused as the list refuses them.");
            $this->assertSame(['error'], array_keys((array) $placed->json()), "{$who}: nothing of the list is answered.");
            $this->assertSame($countedByList, $this->refusalsCounted() - $before - $countedByList, "{$who}: counted as the list counts it.");
        }
        $this->neighborsOf($code, $this->signedIn()[1])->assertJsonPath('error.permission', 'money.discountCode.view');
        $this->neighborsOf($code, $narrowed)->assertJsonPath('error.code', 'scopeExcludes');
    }

    public function test_an_unknown_code_is_not_found_and_the_read_takes_no_field(): void
    {
        $code = $this->pricing->shareCode();
        [, $as] = $this->signedIn([Permission::MoneyDiscountCodeView]);
        $path = '/api/v1/discountCodes/'.$code->public_id.'/neighbors';

        $this->callOperation('GET', '/api/v1/discountCodes/'.$this->unknownId()->value.'/neighbors', headers: $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        foreach (['cursor' => 'abc', 'limit' => '2', 'returnTotalSize' => 'true', 'sort' => 'code'] as $field => $value) {
            $this->callOperation('GET', "{$path}?{$field}={$value}", headers: $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => [$field]]]);
        }
    }

    /**
     * Walk the list from its start, two to a page, until the page that passes the codes given, and hold
     * each of them to its place: the rows on either side, its place, the list's total, and an answer that is
     * not stored. The codes are the newest, so the list starts with them.
     *
     * @param  array<string, string>  $headers  The caller's headers.
     * @param  list<DiscountCode>  $codes  The codes, the oldest first.
     * @param  string  $case  The case, for a failure.
     * @return list<string> The ids the walk passed, in order.
     */
    private function assertStepsAsListed(array $headers, array $codes, string $case): array
    {
        $ours = array_map(static fn (DiscountCode $code): string => $code->public_id, $codes);
        $walked = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', '/api/v1/discountCodes?limit=2'.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $headers)->assertStatus(200);
            $passed = false;
            foreach ((array) $page->json('items') as $item) {
                $id = (string) ((array) $item)['id'];
                $walked[] = $id;
                $passed = $passed || ! in_array($id, $ours, true);
            }
            $next = $page->json('nextCursor');
            $cursor = is_string($next) && ! $passed ? $next : null;
        } while ($cursor !== null);
        $total = (int) $this->callOperation('GET', '/api/v1/discountCodes?limit=1&returnTotalSize=true', headers: $headers)->assertStatus(200)->json('totalSize');
        foreach ($codes as $code) {
            $place = array_search($code->public_id, $walked, true);
            $this->assertIsInt($place, "{$case}: {$code->public_id} is listed.");
            $placed = $this->neighborsOf($code, $headers)->assertStatus(200);
            $this->assertSame($walked[$place - 1] ?? null, $placed->json('previous.id'), "{$case}: before {$code->public_id}.");
            $this->assertSame($walked[$place + 1] ?? null, $placed->json('next.id'), "{$case}: after {$code->public_id}.");
            $this->assertSame([$place + 1, $total, true, false], [$placed->json('place'), $placed->json('totalSize'), $placed->json('inList'), $placed->json('totalSizeIsMore')], "{$case}: the place of {$code->public_id}.");
            $this->assertStringContainsString('no-store', (string) $placed->headers->get('Cache-Control'));
        }

        return $walked;
    }

    /**
     * A code's place.
     *
     * @param  DiscountCode  $code  The code.
     * @param  array<string, string>  $headers  The caller's headers.
     * @return TestResponse<Response>
     */
    private function neighborsOf(DiscountCode $code, array $headers): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/discountCodes/'.$code->public_id.'/neighbors', headers: $headers);
    }

    /**
     * Codes made one after another, so the last is the newest.
     *
     * @param  int  $count  How many.
     * @return list<DiscountCode> The oldest first.
     */
    private function madeCodes(int $count): array
    {
        $made = [];
        for ($i = 0; $i < $count; $i++) {
            $made[] = $this->pricing->shareCode();
        }

        return $made;
    }

    /**
     * An integration key given some permissions, made through the operation by an admin who holds them.
     *
     * @param  list<Permission>  $permissions  What it is given.
     * @return array<string, string> The header that presents it.
     */
    private function keyWith(array $permissions): array
    {
        [, $admin] = $this->signedIn([Permission::SystemIntegrationKeyCreate, ...$permissions]);
        $made = $this->callOperation('POST', '/api/v1/integrationKeys', [
            'name' => 'Key '.$this->ids->next()->value,
            'permissions' => array_map(static fn (Permission $permission): string => $permission->value, $permissions),
            'expiresAt' => $this->fixture->day(30).'T00:00:00Z',
        ], $admin);
        $this->assertSame(201, $made->getStatusCode(), (string) $made->getContent());

        return ['MH-Integration-Key' => (string) $made->json('key')];
    }

    /**
     * Every refusal for a missing permission counted so far (SEC-28).
     */
    private function refusalsCounted(): int
    {
        return (int) DB::table('security_events')->where('type', 'permissionRefused')->sum('count');
    }
}
