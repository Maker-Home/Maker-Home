<?php

declare(strict_types=1);

namespace Tests\Feature\Pricing;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Models\Pricing\DiscountCode;
use App\Services\Pricing\DiscountRedemptions;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;

/**
 * The operations on discount codes (docs/design.md PAY-17, R187): listDiscountCodes and readDiscountCode
 * under the permission to view them, createDiscountCode and changeDiscountCode under the permission to
 * manage them, each answered as it declares, refusing a field it does not declare and an id it does not
 * know. What a code takes off is never changed; its uses are counted from its claims.
 */
final class DiscountCodeOperationsTest extends PricingTestCase
{
    public function test_a_code_is_made_in_capitals_audited_and_answered_as_declared(): void
    {
        [$admin, $as] = $this->signedIn([Permission::MoneyDiscountCodeManage]);
        $member = $this->people->person();
        $typed = 'spring-'.strtolower(bin2hex(random_bytes(4)));

        $response = $this->callOperation('POST', '/api/v1/discountCodes', ['code' => $typed, 'words' => 'A quarter off', 'lineKind' => 'membershipTerm', 'shareOffMillionths' => 250000, 'forPersonId' => $member->public_id, 'usesAllowed' => 3, 'usesPerPerson' => 1, 'endsOn' => $this->fixture->day(30)], $as);

        $response->assertStatus(201);
        $this->assertSame(['id', 'code', 'words', 'lineKind', 'amountOff', 'shareOffMillionths', 'forPersonId', 'usesAllowed', 'usesPerPerson', 'uses', 'startsOn', 'endsOn', 'createdAt', 'updatedAt'], array_keys((array) $response->json()));
        $response->assertJsonPath('code', strtoupper($typed))->assertJsonPath('lineKind', 'membershipTerm')->assertJsonPath('amountOff', null)
            ->assertJsonPath('shareOffMillionths', 250000)->assertJsonPath('forPersonId', $member->public_id)->assertJsonPath('uses', 0)
            ->assertJsonPath('startsOn', $this->fixture->day(0))->assertJsonPath('endsOn', $this->fixture->day(30));
        $entry = DB::table('audit_entries')->where('record_kind', 'discountCode')->where('record_public_id', (string) $response->json('id'))->sole();
        $this->assertSame(['created', $admin->public_id, 'createDiscountCode'], [$entry->action, $entry->actor_person_id, $entry->operation_id]);

        $this->callOperation('POST', '/api/v1/discountCodes', ['code' => strtoupper($typed), 'words' => 'Again', 'shareOffMillionths' => 1], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['code']]]);
    }

    public function test_a_code_takes_off_one_way_in_the_organizations_currency_for_a_person_on_file(): void
    {
        [, $as] = $this->signedIn([Permission::MoneyDiscountCodeManage]);
        $base = ['words' => 'Off'];
        $before = DB::table('discount_codes')->count();

        $this->callOperation('POST', '/api/v1/discountCodes', [...$base, 'code' => 'BOTH-WAYS'], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['shareOffMillionths']]]);
        $this->callOperation('POST', '/api/v1/discountCodes', [...$base, 'code' => 'BOTH-WAYS', 'shareOffMillionths' => 1, 'amountOff' => ['amount' => 500, 'currency' => 'USD']], $as)->assertStatus(400);
        $this->callOperation('POST', '/api/v1/discountCodes', [...$base, 'code' => 'EURO-OFF', 'amountOff' => ['amount' => 500, 'currency' => 'EUR']], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'currencyRefused');
        $this->callOperation('POST', '/api/v1/discountCodes', [...$base, 'code' => 'NOTHING-OFF', 'amountOff' => ['amount' => 0, 'currency' => 'USD']], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['amountOff']]]);
        $this->callOperation('POST', '/api/v1/discountCodes', [...$base, 'code' => 'NOBODY-OFF', 'shareOffMillionths' => 1, 'forPersonId' => $this->unknownId()->value], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperation('POST', '/api/v1/discountCodes', [...$base, 'code' => 'BACKWARD', 'shareOffMillionths' => 1, 'startsOn' => $this->fixture->day(5), 'endsOn' => $this->fixture->day(4)], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['endsOn']]]);
        $this->callOperation('POST', '/api/v1/discountCodes', [...$base, 'code' => 'EXTRA', 'shareOffMillionths' => 1, 'stacks' => true], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['stacks']]]);
        $this->callOperation('POST', '/api/v1/discountCodes', [...$base, 'code' => 'NO SPACES', 'shareOffMillionths' => 1], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['code']]]);
        $this->assertSame($before, DB::table('discount_codes')->count());

        $this->callOperation('POST', '/api/v1/discountCodes', [...$base, 'code' => 'FIVE-'.bin2hex(random_bytes(4)), 'amountOff' => ['amount' => 500, 'currency' => 'USD']], $as)
            ->assertStatus(201)->assertJsonPath('amountOff', ['amount' => 500, 'currency' => 'USD'])->assertJsonPath('shareOffMillionths', null);
    }

    public function test_codes_are_seen_and_made_only_under_their_permissions_with_a_full_token(): void
    {
        $code = $this->pricing->shareCode();
        [, $viewer] = $this->signedIn([Permission::MoneyDiscountCodeView]);
        [, $personal] = $this->signedIn([Permission::MoneyDiscountCodeView], TokenScope::PersonalToken);
        [, $nobody] = $this->signedIn();

        $this->callOperation('GET', '/api/v1/discountCodes/'.$code->public_id, headers: $viewer)->assertStatus(200)->assertJsonPath('code', $code->code);
        $this->callOperation('GET', '/api/v1/discountCodes/'.$code->public_id, headers: $nobody)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/discountCodes/'.$code->public_id, headers: $personal)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->callOperation('GET', '/api/v1/discountCodes')->assertStatus(401);
        $this->callOperation('POST', '/api/v1/discountCodes', ['code' => 'VIEWER-MADE', 'words' => 'Off', 'shareOffMillionths' => 1], $viewer)->assertStatus(403);
        $this->callOperation('PATCH', '/api/v1/discountCodes/'.$code->public_id, ['words' => 'Changed'], $viewer)->assertStatus(403);
        $this->assertSame(0, DB::table('discount_codes')->where('code', 'VIEWER-MADE')->count());
    }

    public function test_an_unknown_code_is_not_found_and_a_read_takes_no_field(): void
    {
        [, $as] = $this->signedIn([Permission::MoneyDiscountCodeView, Permission::MoneyDiscountCodeManage]);
        $code = $this->pricing->shareCode();

        $unknown = $this->callOperation('GET', '/api/v1/discountCodes/'.$this->unknownId()->value, headers: $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->assertSame($unknown->getContent(), $this->callOperation('GET', '/api/v1/discountCodes/notAnId', headers: $as)->assertStatus(404)->getContent());
        $this->callOperation('PATCH', '/api/v1/discountCodes/'.$this->unknownId()->value, ['words' => 'Gone'], $as)->assertStatus(404);
        $this->callOperation('GET', '/api/v1/discountCodes/'.$code->public_id.'?detail=all', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['detail']]]);
    }

    public function test_a_change_sets_the_limits_sent_lifts_one_sent_as_null_and_never_touches_what_it_takes_off(): void
    {
        $code = $this->pricing->shareCode(usesAllowed: 5);
        [, $as] = $this->signedIn([Permission::MoneyDiscountCodeManage]);
        $path = '/api/v1/discountCodes/'.$code->public_id;

        $this->callOperation('PATCH', $path, ['usesAllowed' => null, 'usesPerPerson' => 2, 'endsOn' => $this->fixture->day(0)], $as)->assertStatus(200)
            ->assertJsonPath('usesAllowed', null)->assertJsonPath('usesPerPerson', 2)->assertJsonPath('endsOn', $this->fixture->day(0))
            ->assertJsonPath('shareOffMillionths', 250000)->assertJsonPath('words', 'A sample discount');
        $this->callOperation('PATCH', $path, ['shareOffMillionths' => 900000], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['shareOffMillionths']]]);
        $this->callOperation('PATCH', $path, [], $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->callOperation('PATCH', $path, ['endsOn' => $this->fixture->day(-1)], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['endsOn']]]);
        $this->callOperation('PATCH', $path, ['forPersonId' => $this->unknownId()->value], $as)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperation('PATCH', $path, ['startsOn' => null], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['startsOn']]]);

        $stored = $this->stored(DiscountCode::class)->whereKey($code->id)->firstOrFail();
        $this->assertSame([null, 2, $this->fixture->day(0), 250000], [$stored->uses_allowed, $stored->uses_per_person, $stored->ends_on, $stored->share_off_millionths]);
    }

    public function test_the_codes_are_listed_newest_first_with_their_uses(): void
    {
        $older = $this->pricing->shareCode();
        $newer = $this->pricing->shareCode(usesAllowed: 4);
        $claimed = DB::transaction(fn (): object => $this->app->make(DiscountRedemptions::class)->claim($newer->code, $this->people->person(), 'sampleCharge'.$this->ids->next()->value, $this->fixture->day(0)));
        $this->assertNotInstanceOf(Refusal::class, $claimed);
        [, $as] = $this->signedIn([Permission::MoneyDiscountCodeView]);

        $page = $this->callOperation('GET', '/api/v1/discountCodes?limit=200', headers: $as)->assertStatus(200);

        $this->assertSame(['items', 'nextCursor'], array_keys((array) $page->json()));
        $items = collect((array) $page->json('items'));
        $ids = $items->pluck('id')->all();
        $this->assertLessThan(array_search($older->public_id, $ids, true), array_search($newer->public_id, $ids, true));
        $this->assertSame(1, $items->firstWhere('id', $newer->public_id)['uses']);
        $this->callOperation('GET', '/api/v1/discountCodes?cursor=madeUp', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['cursor']]]);
    }
}
