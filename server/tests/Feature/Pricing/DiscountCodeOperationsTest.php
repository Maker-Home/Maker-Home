<?php

declare(strict_types=1);

namespace Tests\Feature\Pricing;

use App\Contracts\People\PersonMerger;
use App\Contracts\Pricing\PriceQuotes;
use App\Contracts\Pricing\PriceRequest;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Pricing\ClaimingOrderType;
use App\Models\People\Person;
use App\Models\Pricing\DiscountCode;
use App\Models\Pricing\DiscountRedemption;
use App\Services\Pricing\DiscountRedemptions;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\PricedLine;
use App\Support\Memberships\Money;
use App\Support\Pricing\ClaimingOrder;
use App\Support\Pricing\ClaimingOrders;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Tests\Support\Database\CountsStatements;

/**
 * The operations on discount codes: listDiscountCodes and readDiscountCode under the permission to view them,
 * createDiscountCode, changeDiscountCode and endDiscountCodeClaim under the permission to manage them, with what a
 * code takes off never changed and its uses counted from its claims (PAY-17, MEM-11).
 */
final class DiscountCodeOperationsTest extends PricingTestCase
{
    use CountsStatements;

    public function test_a_code_is_made_in_capitals_audited_and_answered_as_declared(): void
    {
        [$admin, $as] = $this->signedIn([Permission::MoneyDiscountCodeCreate, Permission::MoneyDiscountCodeEdit, Permission::MoneyDiscountCodeClaimDelete, Permission::MembersPersonView]);
        $member = $this->people->person();
        $typed = 'spring-'.strtolower(bin2hex(random_bytes(4)));

        $response = $this->callOperationFromRead('POST', '/api/v1/discountCodes', ['code' => $typed, 'words' => 'A quarter off', 'lineType' => 'membershipTerm', 'shareOffMillionths' => 250000, 'forPersonId' => $member->public_id, 'usesAllowed' => 3, 'usesPerPerson' => 1, 'endsOn' => $this->fixture->day(30)], $as);

        $response->assertStatus(201);
        $this->assertSame(['id', 'etag', 'code', 'words', 'lineType', 'amountOff', 'shareOffMillionths', 'forPersonId', 'usesAllowed', 'usesPerPerson', 'uses', 'startsOn', 'endsOn', 'endedAt', 'affiliationType', 'appliesByItself', 'createdAt', 'updatedAt'], array_keys((array) $response->json()));
        $response->assertJsonPath('code', strtoupper($typed))->assertJsonPath('lineType', 'membershipTerm')->assertJsonPath('amountOff', null)
            ->assertJsonPath('shareOffMillionths', 250000)->assertJsonPath('forPersonId', $member->public_id)->assertJsonPath('uses', 0)
            ->assertJsonPath('startsOn', $this->fixture->day(0))->assertJsonPath('endsOn', $this->fixture->day(30));
        $entry = DB::table('audit_entries')->where('record_type', 'discountCode')->where('record_public_id', (string) $response->json('id'))->sole();
        $this->assertSame(['created', $admin->public_id, 'createDiscountCode'], [$entry->action, $entry->actor_person_id, $entry->operation_id]);

        $this->callOperationFromRead('POST', '/api/v1/discountCodes', ['code' => strtoupper($typed), 'words' => 'Again', 'shareOffMillionths' => 1], $as)
            ->assertStatus(409)->assertJsonPath('error.code', 'codeTaken')->assertJsonStructure(['error' => ['fields' => ['code']]]);
    }

    public function test_a_code_is_six_characters_at_least(): void
    {
        [, $as] = $this->signedIn([Permission::MoneyDiscountCodeCreate, Permission::MoneyDiscountCodeEdit, Permission::MoneyDiscountCodeClaimDelete]);
        $six = strtoupper(bin2hex(random_bytes(3)));

        $this->callOperationFromRead('POST', '/api/v1/discountCodes', ['code' => substr($six, 0, 5), 'words' => 'Off', 'shareOffMillionths' => 1], $as)
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['code']]]);
        $this->callOperationFromRead('POST', '/api/v1/discountCodes', ['code' => $six, 'words' => 'Off', 'shareOffMillionths' => 1], $as)->assertStatus(201)->assertJsonPath('code', $six);
    }

    public function test_no_code_is_made_for_a_donation_or_a_line_that_gives_money_back(): void
    {
        [, $as] = $this->signedIn([Permission::MoneyDiscountCodeCreate, Permission::MoneyDiscountCodeEdit, Permission::MoneyDiscountCodeClaimDelete]);
        $before = DB::table('discount_codes')->count();

        foreach (['donation', 'planChangeCredit'] as $type) {
            $this->callOperationFromRead('POST', '/api/v1/discountCodes', ['code' => 'TYPE-'.bin2hex(random_bytes(4)), 'words' => 'Off', 'lineType' => $type, 'shareOffMillionths' => 1], $as)
                ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['lineType']]]);
        }
        $this->assertSame($before, DB::table('discount_codes')->count());
        $this->callOperationFromRead('POST', '/api/v1/discountCodes', ['code' => 'TYPE-'.bin2hex(random_bytes(4)), 'words' => 'Off', 'lineType' => 'planChangeCharge', 'shareOffMillionths' => 1], $as)->assertStatus(201);
    }

    public function test_a_code_is_never_made_or_changed_for_a_person_merged_into_another(): void
    {
        [, $as] = $this->signedIn([Permission::MoneyDiscountCodeCreate, Permission::MoneyDiscountCodeEdit, Permission::MoneyDiscountCodeClaimDelete, Permission::MembersPersonView]);
        $kept = $this->people->person();
        $merged = $this->people->person();
        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged));
        $code = $this->pricing->shareCode();
        $before = DB::table('discount_codes')->count();

        $this->callOperationFromRead('POST', '/api/v1/discountCodes', ['code' => 'MERGED-'.bin2hex(random_bytes(4)), 'words' => 'Off', 'shareOffMillionths' => 1, 'forPersonId' => $merged->public_id], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['forPersonId']]]);
        $this->callOperationFromRead('PATCH', '/api/v1/discountCodes/'.$code->public_id, ['forPersonId' => $merged->public_id], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');

        $this->assertSame($before, DB::table('discount_codes')->count());
        $this->assertNull($this->stored(DiscountCode::class)->whereKey($code->id)->firstOrFail()->for_person_id);
        $this->callOperationFromRead('PATCH', '/api/v1/discountCodes/'.$code->public_id, ['forPersonId' => $kept->public_id], $as)->assertStatus(200)->assertJsonPath('forPersonId', $kept->public_id);
    }

    public function test_a_code_ended_now_is_refused_at_the_next_quote_and_claim_and_never_begun_again(): void
    {
        [$payer] = $this->signedIn();
        $code = $this->pricing->shareCode();
        [, $as] = $this->signedIn([Permission::MoneyDiscountCodeCreate, Permission::MoneyDiscountCodeEdit, Permission::MoneyDiscountCodeDelete, Permission::MoneyDiscountCodeClaimDelete]);
        $path = '/api/v1/discountCodes/'.$code->public_id;
        $this->assertIsArray($this->quote($code->code));

        $this->callOperationFromRead('PATCH', $path, ['endNow' => true], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['endNow']]]);
        $ended = $this->callOperationFromRead('DELETE', $path, null, $as)->assertStatus(200);
        $endedAt = $ended->json('endedAt');
        $this->assertIsString($endedAt);
        $entry = DB::table('audit_entries')->where('record_type', 'discountCode')->where('record_public_id', $code->public_id)->where('action', 'updated')->sole();
        $this->assertSame('endDiscountCode', $entry->operation_id);

        $quoted = $this->quote($code->code);
        $this->assertInstanceOf(Refusal::class, $quoted);
        $this->assertSame(RefusalCode::CodeRefused, $quoted->code);
        $claimed = DB::transaction(fn (): object => $this->app->make(DiscountRedemptions::class)->claim($code->code, $payer, $this->order(), $this->fixture->day(0)));
        $this->assertInstanceOf(Refusal::class, $claimed);

        $this->travel(1)->minutes();
        $this->callOperationFromRead('DELETE', $path, null, $as)->assertStatus(200)->assertJsonPath('endedAt', $endedAt);
        $this->callOperationFromRead('PATCH', $path, ['endsOn' => $this->fixture->day(30), 'startsOn' => $this->fixture->day(0)], $as)->assertStatus(200)->assertJsonPath('endedAt', $endedAt);
        $this->assertInstanceOf(Refusal::class, $this->quote($code->code), 'Days given again do not begin it again.');
    }

    public function test_a_limit_lowered_below_the_uses_claimed_leaves_them_and_refuses_the_next(): void
    {
        $code = $this->pricing->shareCode(usesAllowed: 5);
        $redemptions = $this->app->make(DiscountRedemptions::class);
        $first = $this->order();
        foreach ([$first, $this->order()] as $order) {
            $this->assertNotInstanceOf(Refusal::class, DB::transaction(fn (): object => $redemptions->claim($code->code, $this->people->person(), $order, $this->fixture->day(0))));
        }
        [, $as] = $this->signedIn([Permission::MoneyDiscountCodeView, Permission::MoneyDiscountCodeClaimView, Permission::MoneyDiscountCodeCreate, Permission::MoneyDiscountCodeEdit, Permission::MoneyDiscountCodeClaimDelete]);
        $path = '/api/v1/discountCodes/'.$code->public_id;

        $this->callOperationFromRead('PATCH', $path, ['usesAllowed' => 1], $as)->assertStatus(200)->assertJsonPath('uses', 2)->assertJsonPath('usesAllowed', 1);
        $this->assertInstanceOf(Refusal::class, DB::transaction(fn (): object => $redemptions->claim($code->code, $this->people->person(), $this->order(), $this->fixture->day(0))));
        $quoted = $this->quote($code->code);
        $this->assertInstanceOf(Refusal::class, $quoted);
        $this->assertSame(RefusalCode::CodeRefused, $quoted->code);

        $this->callOperationFromRead('PATCH', $path, ['startsOn' => $this->fixture->day(-10), 'endsOn' => $this->fixture->day(-5)], $as)->assertStatus(200)->assertJsonPath('uses', 2);
        $this->assertSame(1, DB::transaction(fn (): int => $redemptions->release($first)));
        $this->callOperation('GET', $path, headers: $as)->assertStatus(200)->assertJsonPath('uses', 1);
    }

    public function test_an_order_holding_a_claim_or_released_from_one_is_answered_alike_by_its_price_and_its_claim(): void
    {
        $code = $this->pricing->shareCode(usesAllowed: 5);
        $redemptions = $this->app->make(DiscountRedemptions::class);
        $payer = $this->people->person();
        [$first, $second] = [$this->order(), $this->order()];
        foreach ([$first, $second] as $order) {
            $this->assertInstanceOf(DiscountRedemption::class, DB::transaction(fn (): object => $redemptions->claim($code->code, $payer, $order, $this->fixture->day(0))));
        }
        [, $as] = $this->signedIn([Permission::MoneyDiscountCodeCreate, Permission::MoneyDiscountCodeEdit, Permission::MoneyDiscountCodeDelete, Permission::MoneyDiscountCodeClaimDelete]);
        $path = '/api/v1/discountCodes/'.$code->public_id;
        $agree = function (ClaimingOrder $order, bool $owed, string $after) use ($code, $redemptions, $payer): void {
            $quoted = $this->quote($code->code, $payer, $order);
            $claimed = DB::transaction(fn (): object => $redemptions->claim($code->code, $payer, $order, $this->fixture->day(0)));
            $this->assertSame([$owed, $owed], [is_array($quoted), $claimed instanceof DiscountRedemption], "The price and the claim disagree {$after}.");
            if (is_array($quoted)) {
                // A quarter of 10.00 is 2.50.
                $this->assertSame(-250, $quoted[0]->adjustments[0]->amount->amount);
            }
        };

        $this->callOperationFromRead('PATCH', $path, ['usesAllowed' => 1], $as)->assertStatus(200);
        $agree($first, true, 'after the limit is lowered');
        $agree($second, true, 'after the limit is lowered');

        $this->callOperationFromRead('DELETE', $path, null, $as)->assertStatus(200);
        $agree($first, true, 'after the code is ended');

        $claim = $this->stored(DiscountRedemption::class)->where('order_reference', $second->reference)->sole();
        $this->callOperationFromRead('DELETE', '/api/v1/discountCodeClaims/'.$claim->public_id, null, $as)->assertStatus(200);
        $agree($second, false, 'after a release');
    }

    public function test_a_change_and_an_end_answer_the_code_alone_whatever_the_caller_may_view(): void
    {
        $code = $this->pricing->shareCode(usesAllowed: 3);
        $this->assertNotInstanceOf(Refusal::class, DB::transaction(fn (): object => $this->app->make(DiscountRedemptions::class)->claim($code->code, $this->people->person(), $this->order(), $this->fixture->day(0))));
        [, $as] = $this->signedIn([Permission::MoneyDiscountCodeEdit, Permission::MoneyDiscountCodeDelete]);
        [, $viewer] = $this->signedIn([Permission::MoneyDiscountCodeView, Permission::MoneyDiscountCodeEdit]);
        $path = '/api/v1/discountCodes/'.$code->public_id;

        $changed = $this->callOperationFromRead('PATCH', $path, ['usesAllowed' => 2], $as)->assertStatus(200)->assertJsonPath('usesAllowed', 2);
        $seen = $this->callOperationFromRead('PATCH', $path, ['usesAllowed' => 3], $viewer)->assertStatus(200);
        $ended = $this->callOperationFromRead('DELETE', $path, null, $as)->assertStatus(200);

        $this->assertArrayNotHasKey('claims', (array) $changed->json(), 'A change answers no claims.');
        $this->assertArrayNotHasKey('claims', (array) $ended->json(), 'Nor does an end.');
        $this->assertArrayNotHasKey('claims', (array) $seen->json(), 'Nor to a caller who may view the code: they are an include of its read.');
    }

    public function test_a_code_is_read_with_its_claims_that_stand_as_an_include_and_whether_each_counts(): void
    {
        $code = $this->pricing->shareCode(usesAllowed: 3);
        $payer = $this->people->person();
        $live = $this->order();
        $dead = $this->order();
        $redemptions = $this->app->make(DiscountRedemptions::class);
        foreach ([$live, $dead] as $order) {
            $this->assertNotInstanceOf(Refusal::class, DB::transaction(fn (): object => $redemptions->claim($code->code, $payer, $order, $this->fixture->day(0))));
        }
        $this->app->make(ClaimingOrders::class)->register(ClaimingOrderType::SessionRegistration, static fn (array $references): array => array_values(array_diff($references, [$dead->reference])));
        [, $as] = $this->signedIn([Permission::MoneyDiscountCodeView, Permission::MoneyDiscountCodeClaimView]);

        $read = $this->callOperation('GET', '/api/v1/discountCodes/'.$code->public_id.'?include=claims', headers: $as)->assertStatus(200);

        $read->assertJsonPath('uses', 1);
        $claims = (array) $read->json('included.claims.items');
        $this->assertSame([$dead->reference, $live->reference], array_column($claims, 'orderReference'), 'The newest first.');
        $this->assertSame([false, true], array_column($claims, 'counts'));
        $this->assertSame(['id', 'etag', 'discountCodeId', 'payerId', 'orderType', 'orderReference', 'counts', 'claimedAt', 'releasedAt'], array_keys($claims[0]));
        $this->assertSame([$code->public_id, $payer->public_id, 'registration', null], [$claims[0]['discountCodeId'], $claims[0]['payerId'], $claims[0]['orderType'], $claims[0]['releasedAt']]);
    }

    public function test_a_page_of_four_codes_each_for_a_person_or_an_affiliation_type_of_its_own_costs_the_statements_of_one(): void
    {
        [, $as] = $this->signedIn([Permission::MoneyDiscountCodeView, Permission::MembersPersonView]);
        // The list is newest first, so a page holds the codes just made alone.
        $page = fn (int $limit): \Closure => fn (): mixed => $this->callOperation('GET', '/api/v1/discountCodes?limit='.$limit, headers: $as)->assertStatus(200);
        foreach (['forPersonId' => fn (): object => $this->pricing->shareCode(forPerson: $this->people->person()), 'affiliationType.id' => fn (): object => $this->pricing->holdersCode($this->pricing->affiliationType())] as $field => $made) {
            $made();
            $page(1)()->assertJsonCount(1, 'items');
            $one = $this->statementCount($page(1));
            foreach (range(2, 4) as $number) {
                $made();
            }

            $this->assertCount(4, array_unique(array_map(static fn (array $item): mixed => data_get($item, $field), (array) $page(4)()->json('items'))), "Four codes, each with a {$field} of its own.");
            $this->assertSame($one, $this->statementCount($page(4)), $field);
        }
    }

    public function test_a_page_of_four_claims_by_four_payers_costs_the_statements_of_one(): void
    {
        $code = $this->pricing->shareCode();
        $redemptions = $this->app->make(DiscountRedemptions::class);
        [, $as] = $this->signedIn([Permission::MoneyDiscountCodeView, Permission::MoneyDiscountCodeClaimView]);
        $page = fn (): mixed => $this->callOperation('GET', '/api/v1/discountCodes/'.$code->public_id.'/claims', headers: $as)->assertStatus(200);
        $claimed = fn (): object => DB::transaction(fn (): object => $redemptions->claim($code->code, $this->people->person(), $this->order(), $this->fixture->day(0)));
        $claimed();
        $page()->assertJsonCount(1, 'items');
        $one = $this->statementCount($page);
        foreach (range(1, 3) as $more) {
            $claimed();
        }

        $page()->assertJsonCount(4, 'items');
        $this->assertSame($one, $this->statementCount($page), 'Four claims, each of a payer and an order of its own, cost what one does.');
    }

    public function test_every_claim_of_a_code_is_listed_by_cursor_past_one_page_one_orders_claim_is_found_by_its_reference_and_the_released_apart(): void
    {
        $code = $this->pricing->shareCode();
        $other = $this->pricing->shareCode();
        $payer = $this->people->person();
        $redemptions = $this->app->make(DiscountRedemptions::class);
        $orders = [$this->order(), $this->order(), $this->order()];
        foreach ([...$orders, $this->order()] as $index => $order) {
            $this->assertInstanceOf(DiscountRedemption::class, DB::transaction(fn (): object => $redemptions->claim(($index < 3 ? $code : $other)->code, $payer, $order, $this->fixture->day(0))));
        }
        $this->assertSame(1, DB::transaction(fn (): int => $redemptions->release($orders[1])));
        $this->app->make(ClaimingOrders::class)->register(ClaimingOrderType::SessionRegistration, static fn (array $references): array => array_values(array_diff($references, [$orders[0]->reference])));
        [, $as] = $this->signedIn([Permission::MoneyDiscountCodeView, Permission::MoneyDiscountCodeClaimView]);
        $path = '/api/v1/discountCodes/'.$code->public_id.'/claims';

        $first = $this->callOperation('GET', "{$path}?limit=2", headers: $as)->assertStatus(200);
        $this->assertSame('no-store', $first->headers->get('Cache-Control'));
        $this->assertSame(['items', 'nextCursor', 'previousCursor'], array_keys((array) $first->json()));
        $cursor = $first->json('nextCursor');
        $this->assertIsString($cursor);
        $second = $this->callOperation('GET', "{$path}?limit=2&cursor=".urlencode($cursor), headers: $as)->assertStatus(200)->assertJsonPath('nextCursor', null);

        $claims = [...(array) $first->json('items'), ...(array) $second->json('items')];
        $this->assertSame([$orders[2]->reference, $orders[1]->reference, $orders[0]->reference], array_column($claims, 'orderReference'), 'The newest first, and no other code\'s.');
        $this->assertSame([true, false, false], array_column($claims, 'counts'), 'A released claim and the claim of an order no longer live do not count.');
        $this->assertSame([false, true, false], array_map(static fn (array $claim): bool => $claim['releasedAt'] !== null, $claims));
        $this->callOperation('GET', "{$path}?orderReference=".urlencode($orders[0]->reference), headers: $as)->assertStatus(200)
            ->assertJsonCount(1, 'items')->assertJsonPath('items.0.orderReference', $orders[0]->reference)->assertJsonPath('items.0.counts', false);
        $this->assertSame([$orders[1]->reference], array_column((array) $this->callOperation('GET', "{$path}?released=true", headers: $as)->assertStatus(200)->json('items'), 'orderReference'), 'Kept to those released, the released claim alone.');
        $this->assertSame([$orders[2]->reference, $orders[0]->reference], array_column((array) $this->callOperation('GET', "{$path}?released=false", headers: $as)->assertStatus(200)->json('items'), 'orderReference'), 'Kept to those not released, the others.');
    }

    public function test_an_admin_releases_a_claim_with_a_recent_reauthentication_and_its_use_is_free_again(): void
    {
        $code = $this->pricing->shareCode(usesAllowed: 1);
        $payer = $this->people->person();
        $redemptions = $this->app->make(DiscountRedemptions::class);
        $claim = DB::transaction(fn (): object => $redemptions->claim($code->code, $payer, $this->order(), $this->fixture->day(0)));
        $this->assertInstanceOf(DiscountRedemption::class, $claim);
        [$admin, $as] = $this->signedIn([Permission::MoneyDiscountCodeView, Permission::MoneyDiscountCodeClaimView, Permission::MoneyDiscountCodeCreate, Permission::MoneyDiscountCodeEdit, Permission::MoneyDiscountCodeClaimDelete]);
        [, $viewer] = $this->signedIn([Permission::MoneyDiscountCodeView, Permission::MoneyDiscountCodeClaimView]);
        $path = '/api/v1/discountCodeClaims/'.$claim->public_id;

        $this->callOperationFromRead('DELETE', $path, headers: $viewer)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->reauthentications->given = false;
        $this->callOperationFromRead('DELETE', $path, headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->reauthentications->given = true;
        $this->callOperationFromRead('DELETE', '/api/v1/discountCodeClaims/'.$this->unknownId()->value, headers: $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperationFromRead('DELETE', $path, ['reason' => 'Stuck'], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['reason']]]);
        $this->assertNull($this->stored(DiscountRedemption::class)->whereKey($claim->id)->firstOrFail()->released_at);

        $released = $this->callOperationFromRead('DELETE', $path, headers: $as)->assertStatus(200)->assertHeader('Cache-Control', 'no-store');

        $released->assertJsonPath('id', $claim->public_id)->assertJsonPath('discountCodeId', $code->public_id)->assertJsonPath('payerId', $payer->public_id)->assertJsonPath('counts', false);
        $this->assertIsString($released->json('releasedAt'));
        $entry = DB::table('audit_entries')->where('record_type', 'discountRedemption')->where('record_public_id', $claim->public_id)->where('action', 'updated')->sole();
        $this->assertSame([$admin->public_id, 'endDiscountCodeClaim'], [$entry->actor_person_id, $entry->operation_id]);
        $this->callOperation('GET', '/api/v1/discountCodes/'.$code->public_id.'?include=claims', headers: $as)->assertJsonPath('uses', 0)->assertJsonPath('included.claims.items', []);
        $this->callOperationFromRead('DELETE', $path, headers: $as)->assertStatus(200)->assertJsonPath('releasedAt', $released->json('releasedAt'));
        $this->assertNotInstanceOf(Refusal::class, DB::transaction(fn (): object => $redemptions->claim($code->code, $this->people->person(), $this->order(), $this->fixture->day(0))));
    }

    public function test_a_code_takes_off_one_way_in_the_organizations_currency_for_a_person_on_file(): void
    {
        [, $as] = $this->signedIn([Permission::MoneyDiscountCodeCreate, Permission::MoneyDiscountCodeEdit, Permission::MoneyDiscountCodeClaimDelete]);
        $base = ['words' => 'Off'];
        $before = DB::table('discount_codes')->count();

        $this->callOperationFromRead('POST', '/api/v1/discountCodes', [...$base, 'code' => 'BOTH-WAYS'], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['shareOffMillionths']]]);
        $this->callOperationFromRead('POST', '/api/v1/discountCodes', [...$base, 'code' => 'BOTH-WAYS', 'shareOffMillionths' => 1, 'amountOff' => ['amount' => 500, 'currency' => 'USD']], $as)->assertStatus(400);
        $this->callOperationFromRead('POST', '/api/v1/discountCodes', [...$base, 'code' => 'EURO-OFF', 'amountOff' => ['amount' => 500, 'currency' => 'EUR']], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'currencyRefused');
        $this->callOperationFromRead('POST', '/api/v1/discountCodes', [...$base, 'code' => 'NOTHING-OFF', 'amountOff' => ['amount' => 0, 'currency' => 'USD']], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['amountOff']]]);
        $this->callOperationFromRead('POST', '/api/v1/discountCodes', [...$base, 'code' => 'NOBODY-OFF', 'shareOffMillionths' => 1, 'forPersonId' => $this->unknownId()->value], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperationFromRead('POST', '/api/v1/discountCodes', [...$base, 'code' => 'BACKWARD', 'shareOffMillionths' => 1, 'startsOn' => $this->fixture->day(5), 'endsOn' => $this->fixture->day(4)], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['endsOn']]]);
        $this->callOperationFromRead('POST', '/api/v1/discountCodes', [...$base, 'code' => 'EXTRA-FIELD', 'shareOffMillionths' => 1, 'stacks' => true], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['stacks']]]);
        $this->callOperationFromRead('POST', '/api/v1/discountCodes', [...$base, 'code' => 'NO SPACES', 'shareOffMillionths' => 1], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['code']]]);
        $this->assertSame($before, DB::table('discount_codes')->count());

        $this->callOperationFromRead('POST', '/api/v1/discountCodes', [...$base, 'code' => 'FIVE-'.bin2hex(random_bytes(4)), 'amountOff' => ['amount' => 500, 'currency' => 'USD']], $as)
            ->assertStatus(201)->assertJsonPath('amountOff', ['amount' => 500, 'currency' => 'USD'])->assertJsonPath('shareOffMillionths', null);
    }

    public function test_a_change_sets_the_limits_sent_lifts_one_sent_as_null_and_never_touches_what_it_takes_off(): void
    {
        $code = $this->pricing->shareCode(usesAllowed: 5);
        [, $as] = $this->signedIn([Permission::MoneyDiscountCodeCreate, Permission::MoneyDiscountCodeEdit, Permission::MoneyDiscountCodeClaimDelete]);
        $path = '/api/v1/discountCodes/'.$code->public_id;

        $this->callOperationFromRead('PATCH', $path, ['usesAllowed' => null, 'usesPerPerson' => 2, 'endsOn' => $this->fixture->day(0)], $as)->assertStatus(200)
            ->assertJsonPath('usesAllowed', null)->assertJsonPath('usesPerPerson', 2)->assertJsonPath('endsOn', $this->fixture->day(0))
            ->assertJsonPath('shareOffMillionths', 250000)->assertJsonPath('words', 'A sample discount');
        $this->callOperationFromRead('PATCH', $path, ['shareOffMillionths' => 900000], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['shareOffMillionths']]]);
        $this->callOperationFromRead('PATCH', $path, [], $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->callOperationFromRead('PATCH', $path, ['endsOn' => $this->fixture->day(-1)], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['endsOn']]]);
        $this->callOperationFromRead('PATCH', $path, ['forPersonId' => $this->unknownId()->value], $as)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperationFromRead('PATCH', $path, ['startsOn' => null], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['startsOn']]]);

        $stored = $this->stored(DiscountCode::class)->whereKey($code->id)->firstOrFail();
        $this->assertSame([null, 2, $this->fixture->day(0), 250000], [$stored->uses_allowed, $stored->uses_per_person, $stored->ends_on, $stored->share_off_millionths]);
    }

    public function test_the_codes_are_listed_newest_first_with_their_uses(): void
    {
        $older = $this->pricing->shareCode();
        $newer = $this->pricing->shareCode(usesAllowed: 4);
        $claimed = DB::transaction(fn (): object => $this->app->make(DiscountRedemptions::class)->claim($newer->code, $this->people->person(), new ClaimingOrder(ClaimingOrderType::SessionRegistration, 'sampleOrder'.$this->ids->next()->value), $this->fixture->day(0)));
        $this->assertNotInstanceOf(Refusal::class, $claimed);
        [, $as] = $this->signedIn([Permission::MoneyDiscountCodeView, Permission::MoneyDiscountCodeClaimView]);

        $page = $this->callOperation('GET', '/api/v1/discountCodes?limit=200', headers: $as)->assertStatus(200);

        $this->assertSame(['items', 'nextCursor', 'previousCursor'], array_keys((array) $page->json()));
        $items = collect((array) $page->json('items'));
        $ids = $items->pluck('id')->all();
        $this->assertLessThan(array_search($older->public_id, $ids, true), array_search($newer->public_id, $ids, true));
        $this->assertSame(1, $items->firstWhere('id', $newer->public_id)['uses']);
        $this->callOperation('GET', '/api/v1/discountCodes?cursor=madeUp', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['cursor']]]);
    }

    /**
     * An order, a registration, no other test uses.
     */
    private function order(): ClaimingOrder
    {
        return new ClaimingOrder(ClaimingOrderType::SessionRegistration, 'sampleOrder'.$this->ids->next()->value);
    }

    /**
     * What a quote of one fee of 10.00 with a code answers.
     *
     * @param  string  $code  The code.
     * @param  ?Person  $payer  Who would pay; null for a payer not on record.
     * @param  ?ClaimingOrder  $order  The order that asks; null for none.
     * @return list<PricedLine>|Refusal
     */
    private function quote(string $code, ?Person $payer = null, ?ClaimingOrder $order = null): array|Refusal
    {
        $item = new DueItem(InvoiceLineType::Fee, 'sample'.$this->ids->next()->value, 'A sample fee', new Money(1000, 'USD'));

        return $this->app->make(PriceQuotes::class)->quote(new PriceRequest([$item], $this->fixture->day(0), $payer?->public_id, $code, $order));
    }
}
