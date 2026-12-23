<?php

declare(strict_types=1);

namespace Tests\Feature\Pricing;

use App\Enums\Catalogue\Permission;
use App\Models\Pricing\DiscountCode;
use App\Services\Pricing\DiscountCodes;
use App\Support\Pricing\DiscountCodeChange;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * readDiscountCodeNeighbors (ADM-1, PAY-17): a code's place in the list of discount codes,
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
}
