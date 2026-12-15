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
use Illuminate\Testing\TestResponse;

/**
 * The operations on discount codes (docs/design.md PAY-17, R187): listDiscountCodes and readDiscountCode
 * under the permission to view them, createDiscountCode and changeDiscountCode under the permission to
 * manage them, and releaseDiscountCodeClaim under the permission to manage them with a recent reauthentication, each
 * answered as it declares, refusing a field it does not declare and an id it does not know, a person the
 * caller may not view among them. What a code
 * takes off is never changed; it can be ended at once and is never begun again; its uses are counted from
 * its claims that count, and read with them.
 */
final class DiscountCodeOperationsTest extends PricingTestCase
{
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

    public function test_a_code_for_a_person_the_caller_may_not_view_is_answered_as_an_id_that_names_nobody_and_nothing_is_written(): void
    {
        [, $as] = $this->signedIn([Permission::MoneyDiscountCodeCreate, Permission::MoneyDiscountCodeEdit, Permission::MoneyDiscountCodeClaimDelete]);
        $member = $this->people->person();
        $code = $this->pricing->shareCode();
        $before = DB::table('discount_codes')->count();
        $made = fn (string $personId): TestResponse => $this->callOperationFromRead('POST', '/api/v1/discountCodes', ['code' => 'FOR-'.bin2hex(random_bytes(4)), 'words' => 'Off', 'shareOffMillionths' => 1, 'forPersonId' => $personId], $as);
        $changed = fn (string $personId): TestResponse => $this->callOperationFromRead('PATCH', '/api/v1/discountCodes/'.$code->public_id, ['forPersonId' => $personId], $as);

        foreach (['making a code' => $made, 'changing a code' => $changed] as $what => $call) {
            $out = $call($member->public_id);
            $none = $call($this->unknownId()->value);
            $out->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['forPersonId']]]);
            $this->assertSame([$none->getStatusCode(), $none->json()], [$out->getStatusCode(), $out->json()], "{$what}: a person out of reach is answered as an id that names nobody.");
        }
        $this->assertSame($before, DB::table('discount_codes')->count());
        $this->assertNull($this->stored(DiscountCode::class)->whereKey($code->id)->firstOrFail()->for_person_id);
    }

    public function test_a_code_ended_now_is_refused_at_the_next_quote_and_claim_and_never_begun_again(): void
    {
        [$payer] = $this->signedIn();
        $code = $this->pricing->shareCode();
        [, $as] = $this->signedIn([Permission::MoneyDiscountCodeCreate, Permission::MoneyDiscountCodeEdit, Permission::MoneyDiscountCodeClaimDelete]);
        $path = '/api/v1/discountCodes/'.$code->public_id;
        $this->assertIsArray($this->quote($code->code));

        $this->callOperationFromRead('PATCH', $path, ['endNow' => false], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['endNow']]]);
        $ended = $this->callOperationFromRead('PATCH', $path, ['endNow' => true], $as)->assertStatus(200);
        $endedAt = $ended->json('endedAt');
        $this->assertIsString($endedAt);
        $entry = DB::table('audit_entries')->where('record_type', 'discountCode')->where('record_public_id', $code->public_id)->where('action', 'updated')->sole();
        $this->assertSame('changeDiscountCode', $entry->operation_id);

        $quoted = $this->quote($code->code);
        $this->assertInstanceOf(Refusal::class, $quoted);
        $this->assertSame(RefusalCode::CodeRefused, $quoted->code);
        $claimed = DB::transaction(fn (): object => $this->app->make(DiscountRedemptions::class)->claim($code->code, $payer, $this->order(), $this->fixture->day(0)));
        $this->assertInstanceOf(Refusal::class, $claimed);

        $this->travel(1)->minutes();
        $this->callOperationFromRead('PATCH', $path, ['endNow' => true, 'endsOn' => $this->fixture->day(30), 'startsOn' => $this->fixture->day(0)], $as)->assertStatus(200)->assertJsonPath('endedAt', $endedAt);
        $this->callOperationFromRead('PATCH', $path, ['endNow' => false], $as)->assertStatus(400);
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
        [, $as] = $this->signedIn([Permission::MoneyDiscountCodeCreate, Permission::MoneyDiscountCodeEdit, Permission::MoneyDiscountCodeClaimDelete]);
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

        $this->callOperationFromRead('PATCH', $path, ['endNow' => true], $as)->assertStatus(200);
        $agree($first, true, 'after the code is ended');

        $claim = $this->stored(DiscountRedemption::class)->where('order_reference', $second->reference)->sole();
        $this->callOperationFromRead('DELETE', '/api/v1/discountCodeClaims/'.$claim->public_id, null, $as)->assertStatus(200);
        $agree($second, false, 'after a release');
    }

    public function test_a_code_is_read_with_its_claims_that_stand_and_whether_each_counts(): void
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

        $read = $this->callOperation('GET', '/api/v1/discountCodes/'.$code->public_id, headers: $as)->assertStatus(200);

        $read->assertJsonPath('uses', 1);
        $claims = (array) $read->json('claims');
        $this->assertSame([$dead->reference, $live->reference], array_column($claims, 'orderReference'), 'The newest first.');
        $this->assertSame([false, true], array_column($claims, 'counts'));
        $this->assertSame(['id', 'etag', 'discountCodeId', 'payerId', 'orderType', 'orderReference', 'counts', 'claimedAt', 'releasedAt'], array_keys($claims[0]));
        $this->assertSame([$code->public_id, $payer->public_id, 'registration', null], [$claims[0]['discountCodeId'], $claims[0]['payerId'], $claims[0]['orderType'], $claims[0]['releasedAt']]);
    }

    public function test_every_claim_of_a_code_is_listed_by_cursor_past_one_page_and_one_orders_claim_is_found_by_its_reference(): void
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
    }

    public function test_the_claims_list_is_refused_an_unknown_code_an_undeclared_field_a_made_up_cursor_and_a_caller_without_the_permission(): void
    {
        $code = $this->pricing->shareCode();
        [, $as] = $this->signedIn([Permission::MoneyDiscountCodeView, Permission::MoneyDiscountCodeClaimView]);
        [, $other] = $this->signedIn();
        $path = '/api/v1/discountCodes/'.$code->public_id.'/claims';

        $this->callOperation('GET', '/api/v1/discountCodes/'.$this->unknownId()->value.'/claims', headers: $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('GET', "{$path}?counts=false", headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['counts']]]);
        $this->callOperation('GET', "{$path}?cursor=notOneThisListGave", headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['cursor']]]);
        $this->callOperation('GET', $path)->assertStatus(401);
        $this->callOperation('GET', $path, headers: $other)->assertStatus(403)->assertJsonPath('error.permission', 'money.discountCodeClaim.view');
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
        $this->assertSame([$admin->public_id, 'releaseDiscountCodeClaim'], [$entry->actor_person_id, $entry->operation_id]);
        $this->callOperation('GET', '/api/v1/discountCodes/'.$code->public_id, headers: $as)->assertJsonPath('uses', 0)->assertJsonPath('claims', []);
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

    public function test_codes_are_seen_and_made_only_under_their_permissions_with_a_full_token(): void
    {
        $code = $this->pricing->shareCode();
        [, $viewer] = $this->signedIn([Permission::MoneyDiscountCodeView, Permission::MoneyDiscountCodeClaimView]);
        [, $nobody] = $this->signedIn();

        $this->callOperation('GET', '/api/v1/discountCodes/'.$code->public_id, headers: $viewer)->assertStatus(200)->assertJsonPath('code', $code->code);
        $this->callOperation('GET', '/api/v1/discountCodes/'.$code->public_id, headers: $nobody)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/discountCodes')->assertStatus(401);
        $this->callOperationFromRead('POST', '/api/v1/discountCodes', ['code' => 'VIEWER-MADE', 'words' => 'Off', 'shareOffMillionths' => 1], $viewer)->assertStatus(403);
        $this->callOperationFromRead('PATCH', '/api/v1/discountCodes/'.$code->public_id, ['words' => 'Changed'], $viewer)->assertStatus(403);
        $this->assertSame(0, DB::table('discount_codes')->where('code', 'VIEWER-MADE')->count());
    }

    public function test_an_unknown_code_is_not_found_and_a_read_takes_no_field(): void
    {
        [, $as] = $this->signedIn([Permission::MoneyDiscountCodeView, Permission::MoneyDiscountCodeClaimView, Permission::MoneyDiscountCodeCreate, Permission::MoneyDiscountCodeEdit, Permission::MoneyDiscountCodeClaimDelete]);
        $code = $this->pricing->shareCode();

        $unknown = $this->callOperation('GET', '/api/v1/discountCodes/'.$this->unknownId()->value, headers: $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->assertSame($unknown->getContent(), $this->callOperation('GET', '/api/v1/discountCodes/notAnId', headers: $as)->assertStatus(404)->getContent());
        $this->callOperationFromRead('PATCH', '/api/v1/discountCodes/'.$this->unknownId()->value, ['words' => 'Gone'], $as)->assertStatus(404);
        $this->callOperation('GET', '/api/v1/discountCodes/'.$code->public_id.'?detail=all', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['detail']]]);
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
