<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Items\ItemPriceTerm;
use App\Enums\Items\ItemTakenBy;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\Payments\PaymentsChargeState;
use App\Enums\SignIn\SignInFactor;
use App\Jobs\Items\SendRecurringItemNotice;
use App\Models\Items\RecurringItem;
use App\Models\Items\RecurringItemPeriod;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceAdjustment;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Models\Recovery\RecoveryCase;
use App\Services\Items\RecurringItemNotices;
use App\Services\Items\RecurringItemReader;
use App\Services\Ledger\LedgerReader;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Api\StandardRefusals;
use App\Support\Items\ItemTake;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\PricedLine;
use App\Support\Memberships\Money;
use App\Support\Permissions\RoleDefinition;
use App\Support\Permissions\StartingRoles;
use App\Support\Refusal;
use Database\Fixtures\RecurringItemFixture;
use Illuminate\Support\Facades\DB;

/**
 * Taking an extra item (docs/design.md SVC-2, SVC-3, SVC-12; decision 11 of the plan): takeItem
 * holds a free unit for the member at once and orders the charge of the days up to the next billing day to
 * the saved method of the person who pays; a repeat with the same key takes nothing more; the charge
 * recorded paid records the span; a charge that fails undoes the take, frees the unit and voids the line,
 * with no case opened; a take refused part way leaves no holding, invoice, charge, job or hook; a take
 * priced at nothing orders no charge; an admin of a household another person pays for charges the payer's
 * method only where their roles manage the matter of the line the take makes, a fee's for a price paid
 * once, as paying the same line asks (PAY-19); a take at a price paid once whose charge fails voids its
 * line with no case opened; and the operation answers what it declares.
 */
final class TakeItemTest extends RecurringItemsTestCase
{
    public function test_a_member_takes_an_item_its_unit_is_held_and_its_charge_is_ordered_once(): void
    {
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $item = $this->items->item(yearly: 3650);
        $first = $this->items->unit($item);
        $term = $this->yearly($item);
        $headers = [...$as, 'Idempotency-Key' => 'take-'.$this->unknownId()->value];
        $path = '/api/v1/people/'.$member->public_id.'/recurringItems/take';
        $body = $this->shownTake($member->public_id, ['itemPriceId' => $term->public_id], $headers);

        $response = $this->callOperation('POST', $path, $body, $headers)->assertStatus(202)->assertHeader('Cache-Control', 'no-store');

        $this->assertSame(['recurringItem', 'charge'], array_keys((array) $response->json()));
        $response->assertJsonPath('recurringItem.holder.id', $member->public_id)->assertJsonPath('recurringItem.payer.id', $member->public_id)
            ->assertJsonPath('recurringItem.unit.id', $first->public_id)->assertJsonPath('recurringItem.state', 'active')->assertJsonPath('recurringItem.paidThrough', null)
            ->assertJsonPath('charge.state', 'ordered')->assertJsonPath('charge.payer.id', $member->public_id);
        $this->assertGreaterThan(0, $response->json('charge.amount.amount'));
        $this->assertLessThanOrEqual(3650, $response->json('charge.amount.amount'));
        $this->callOperation('POST', $path, $body, $headers)->assertStatus(202)->assertJsonPath('recurringItem.id', $response->json('recurringItem.id'));
        $this->assertSame(1, $this->stored(RecurringItem::class)->where('holder_person_id', $member->id)->count());
        $this->assertSame(1, $this->stored(Charge::class)->where('person_id', $member->id)->count());
        $this->assertTrue($this->stored(Charge::class)->where('person_id', $member->id)->sole()->payer_present);
        $this->assertSame(0, $this->callOperation('GET', '/api/v1/items/'.$item->public_id)->json('freeUnits'), 'The unit is held from the moment the charge is ordered.');

        $this->work();

        $holding = $this->stored(RecurringItem::class)->where('public_id', $response->json('recurringItem.id'))->sole();
        $period = $this->stored(RecurringItemPeriod::class)->where('recurring_item_id', $holding->id)->sole();
        $this->assertSame($this->fixture->day(0), $period->starts_on);
        $this->assertSame(1, $this->hooksOfHolding('recurringItem.started', $holding->public_id));
        $this->assertSame(0, $this->hooksOfHolding('recurringItem.renewed', $holding->public_id));
        $this->callOperation('GET', '/api/v1/recurringItems/'.$holding->public_id, headers: $as)->assertStatus(200)
            ->assertJsonPath('state', 'active')->assertJsonPath('paidThrough', $period->ends_on)->assertHeader('Cache-Control', 'no-store');
        $this->assertContains(RecurringItemNotices::UNIT_ASSIGNED, $this->noticesFor($holding->public_id));
    }

    public function test_a_members_personal_token_takes_an_item_with_one_charge_made_under_the_token(): void
    {
        $member = $this->member();
        [, $token, $tokenId] = $this->signedInWithPersonalToken(person: $member);
        $item = $this->items->item(yearly: 3650);
        $this->items->unit($item);
        $term = $this->yearly($item);
        $headers = [...$token, 'Idempotency-Key' => 'take-'.$this->unknownId()->value];
        $path = '/api/v1/people/'.$member->public_id.'/recurringItems/take';
        $body = $this->shownTake($member->public_id, ['itemPriceId' => $term->public_id], $headers);

        $response = $this->callOperation('POST', $path, $body, $headers)->assertStatus(202)->assertJsonPath('charge.state', 'ordered');
        $this->callOperation('POST', $path, $body, $headers)->assertStatus(202)->assertJsonPath('charge.id', $response->json('charge.id'));

        $this->assertSame(1, $this->stored(Charge::class)->where('person_id', $member->id)->count());
        $this->assertSame([$tokenId], $this->madeInSessions((string) $response->json('charge.id')));
        $this->assertSame([$tokenId], $this->madeInSessions((string) $response->json('recurringItem.id')));
    }

    public function test_a_personal_token_its_person_narrowed_takes_a_priced_item_only_with_moneys_changing(): void
    {
        $member = $this->member();
        $item = $this->items->item(yearly: 3650);
        $this->items->unit($item);
        $term = $this->yearly($item);
        $path = '/api/v1/people/'.$member->public_id.'/recurringItems/take';
        $members = $this->callers->withPersonalToken($member, [TokenScope::MembersChange])['headers'];
        $paying = $this->callers->withPersonalToken($member, [TokenScope::MembersChange, TokenScope::MoneyChange])['headers'];

        $body = $this->shownTake($member->public_id, ['itemPriceId' => $term->public_id], $paying);
        $this->callOperation('POST', $path, $body, [...$members, 'Idempotency-Key' => 'take-'.$this->unknownId()->value])->assertStatus(403)
            ->assertJsonPath('error.code', 'scopeExcludes')->assertJsonPath('error.message', 'This token was not given Money: read and change. Make a new token that includes it.');
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $member->id)->count());
        $this->callOperation('POST', $path, $body, [...$paying, 'Idempotency-Key' => 'take-'.$this->unknownId()->value])->assertStatus(202)->assertJsonPath('charge.state', 'ordered');
    }

    public function test_who_may_charge_is_asked_of_the_payer_read_under_the_take_s_lock(): void
    {
        $member = $this->member();
        $item = $this->items->item(numbered: false);
        $asked = [];
        $checkedFor = $this->people->person();
        $notToCharge = static function (Person $payer) use (&$asked, $checkedFor): ?Refusal {
            $asked[] = $payer->id;

            return $payer->id === $checkedFor->id ? null : StandardRefusals::permissionMissing(Permission::MoneyInvoicePay);
        };

        $taken = $this->writer()->take(new ItemTake($member, $this->yearly($item), $checkedFor, RecurringItemFixture::shown($this->writer(), $member, $this->yearly($item)), notToCharge: $notToCharge));

        $this->assertInstanceOf(Refusal::class, $taken);
        $this->assertSame('permissionMissing', $taken->code->value, 'The payer read under the lock is not the one the caller may charge.');
        $this->assertSame([$member->id], $asked, 'The check is asked of the payer read under the lock.');
        $this->assertSame(0, $this->stored(RecurringItem::class)->where('holder_person_id', $member->id)->count(), 'Nothing is written.');
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $member->id)->count(), 'Nothing is charged.');
    }

    public function test_who_may_charge_a_gift_given_once_is_asked_of_the_payer_read_under_the_take_s_lock(): void
    {
        $member = $this->member();
        $donation = $this->items->donation(once: 500, monthly: 1500);
        $asked = [];
        $checkedFor = $this->people->person();
        $notToCharge = static function (Person $payer) use (&$asked, $checkedFor): ?Refusal {
            $asked[] = $payer->id;

            return $payer->id === $checkedFor->id ? null : StandardRefusals::permissionMissing(Permission::MoneyInvoicePay);
        };

        $taken = $this->writer()->take(new ItemTake($member, $this->items->term($donation, ItemPriceTerm::Once), $checkedFor, RecurringItemFixture::shown($this->writer(), $member, $this->items->term($donation, ItemPriceTerm::Once)), notToCharge: $notToCharge));

        $this->assertInstanceOf(Refusal::class, $taken);
        $this->assertSame('permissionMissing', $taken->code->value);
        $this->assertSame([$member->id], $asked, 'The check is asked of the payer read under the lock.');
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $member->id)->count(), 'Nothing is charged.');
    }

    public function test_a_charge_that_fails_undoes_the_take_frees_the_unit_and_voids_its_line(): void
    {
        $member = $this->member('neverWorks');
        $item = $this->items->item();
        $unit = $this->items->unit($item);

        $taken = $this->holdings->taken($member, $this->yearly($item));
        $this->assertInstanceOf(Charge::class, $taken->charge);
        $this->assertNotSame([], $this->app->make(RecurringItemReader::class)->heldUnitKeys([$unit->id]));

        $this->work();

        $this->assertSame(PaymentsChargeState::Failed, $this->stored(Charge::class)->whereKey($taken->charge->id)->sole()->state);
        $holding = $this->stored(RecurringItem::class)->whereKey($taken->holding?->id)->sole();
        $this->assertNotNull($holding->undone_at);
        $this->assertSame([], $this->app->make(RecurringItemReader::class)->heldUnitKeys([$unit->id]), 'A take undone frees its unit at once.');
        $this->assertSame(0, $this->stored(RecurringItemPeriod::class)->where('recurring_item_id', $holding->id)->count());
        $invoice = $this->stored(Invoice::class)->where('payer_person_id', $member->id)->sole();
        $line = $this->linesOf($invoice)[0];
        $this->assertSame(1, $this->stored(InvoiceAdjustment::class)->where('invoice_line_id', $line->id)->where('type', 'void')->count());
        $this->assertSame(0, $this->app->make(LedgerReader::class)->view($invoice)->owed(), 'Nothing is owed for a service never held.');
        $this->assertSame(0, DB::table('hook_outbox')->where('name', 'recoveryCase.opened')->whereRaw("ids->>'personId' = ?", [$member->public_id])->count());
        $this->assertSame([], $this->noticesFor($holding->public_id), 'A take undone tells nothing of a take.');
    }

    public function test_a_take_refused_part_way_writes_nothing_and_the_unit_stays_free(): void
    {
        $member = $this->member(null);
        [, $as] = $this->signedIn(person: $member);
        $item = $this->items->item();
        $this->items->unit($item);
        $holdings = $this->stored(RecurringItem::class)->count();
        $invoices = $this->stored(Invoice::class)->where('payer_person_id', $member->id)->count();
        $hooks = DB::table('hook_outbox')->count();
        $jobs = DB::table('jobs')->count();

        $this->callOperation('POST', '/api/v1/people/'.$member->public_id.'/recurringItems/take', $this->shownTake($member->public_id, ['itemPriceId' => $this->yearly($item)->public_id], $as), $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'noSavedMethod');

        $this->assertSame($holdings, $this->stored(RecurringItem::class)->count());
        $this->assertSame($invoices, $this->stored(Invoice::class)->where('payer_person_id', $member->id)->count());
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $member->id)->count());
        $this->assertSame($hooks, DB::table('hook_outbox')->count());
        $this->assertSame($jobs, DB::table('jobs')->count());
        $this->assertSame(1, $this->callOperation('GET', '/api/v1/items/'.$item->public_id)->json('freeUnits'));
    }

    public function test_a_take_priced_at_nothing_orders_no_charge_and_is_paid_at_once(): void
    {
        $member = $this->member(null);
        $item = $this->items->item(yearly: 0, numbered: false);

        $taken = $this->holdings->taken($member, $this->yearly($item));

        $this->assertNull($taken->charge);
        $this->assertNotNull($taken->holding);
        $this->assertSame(0, $this->stored(Invoice::class)->where('payer_person_id', $member->id)->count());
        $this->assertSame(1, $this->stored(RecurringItemPeriod::class)->where('recurring_item_id', $taken->holding->id)->whereNull('invoice_line_id')->count());
        $this->assertSame(1, $this->hooksOfHolding('recurringItem.started', $taken->holding->public_id));
        $this->assertSame([RecurringItemNotices::TAKEN], $this->noticesFor($taken->holding->public_id));
    }

    public function test_who_may_take_and_for_whom(): void
    {
        $item = $this->items->item();
        $this->items->unit($item);
        $this->items->unit($item);
        $term = $this->yearly($item);
        $lapsed = $this->fixture->lapsed();
        $lapsedPerson = $this->stored(Person::class)->whereKey($lapsed->person_id)->sole();
        [, $asLapsed] = $this->signedIn(person: $lapsedPerson);
        $family = $this->fixture->family();
        $this->savedFake($family['payer'], $this->plugin);
        [, $asAdult] = $this->signedIn(person: $family['adult']);
        [, $asPayer] = $this->signedIn(person: $family['payer']);
        $onlyAdmins = $this->yearly($this->items->item(takenBy: ItemTakenBy::AdminsAssign, numbered: false));

        $this->callOperation('POST', '/api/v1/people/'.$lapsedPerson->public_id.'/recurringItems/take', $this->shownTake($lapsedPerson->public_id, ['itemPriceId' => $term->public_id], $asLapsed), $asLapsed)
            ->assertStatus(422)->assertJsonPath('error.code', 'notInGoodStanding');
        $this->callOperation('POST', '/api/v1/people/'.$family['adult']->public_id.'/recurringItems/take', $this->shownTake($family['adult']->public_id, ['itemPriceId' => $term->public_id], $asAdult), $asAdult)
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'money.invoice.pay');
        $this->callOperation('POST', '/api/v1/people/'.$family['adult']->public_id.'/recurringItems/take', $this->shownTake($family['adult']->public_id, ['itemPriceId' => $onlyAdmins->public_id], $asPayer), $asPayer)
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['itemPriceId']]]);
        $this->assertSame(0, $this->stored(RecurringItem::class)->whereIn('holder_person_id', [$lapsedPerson->id, $family['adult']->id])->count());

        $taken = $this->callOperation('POST', '/api/v1/people/'.$family['adult']->public_id.'/recurringItems/take', $this->shownTake($family['adult']->public_id, ['itemPriceId' => $term->public_id], $asPayer), $asPayer)->assertStatus(202)
            ->assertJsonPath('recurringItem.holder.id', $family['adult']->public_id)->assertJsonPath('recurringItem.payer.id', $family['payer']->public_id);
        $charge = $this->stored(Charge::class)->where('public_id', $taken->json('charge.id'))->sole();
        $this->assertSame($family['payer']->id, $charge->person_id);
        $this->assertNull($charge->ordered_by_person_id, 'The payer orders a charge of their own method.');
    }

    public function test_an_admin_of_a_household_another_pays_for_takes_an_item_only_where_their_roles_manage_its_matter(): void
    {
        $item = $this->items->item(numbered: false);
        $term = $this->yearly($item);
        $sessions = $this->fixture->family();
        $this->savedFake($sessions['payer'], $this->plugin);
        $asSessions = $this->holdingStartingRole($sessions['adult'], StartingRoles::EVENTS);
        $membership = $this->fixture->family();
        $this->savedFake($membership['payer'], $this->plugin);
        $asMembership = $this->holdingStartingRole($membership['adult'], StartingRoles::MEMBERSHIP);

        $this->callOperation('POST', '/api/v1/people/'.$sessions['adult']->public_id.'/recurringItems/take', $this->shownTake($sessions['adult']->public_id, ['itemPriceId' => $term->public_id], $asSessions), $asSessions)
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'members.membership.create');
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $sessions['payer']->id)->count(), "Nothing is charged to the payer's method.");
        $this->assertSame(0, $this->stored(RecurringItem::class)->where('holder_person_id', $sessions['adult']->id)->count());

        $this->callOperation('POST', '/api/v1/people/'.$membership['adult']->public_id.'/recurringItems/take', $this->shownTake($membership['adult']->public_id, ['itemPriceId' => $term->public_id], $asMembership), $asMembership)
            ->assertStatus(202)->assertJsonPath('recurringItem.payer.id', $membership['payer']->public_id);
        $this->assertSame(1, $this->stored(Charge::class)->where('person_id', $membership['payer']->id)->count());
    }

    public function test_an_admin_of_a_household_takes_a_price_paid_once_only_where_their_roles_manage_a_fee_as_paying_the_same_line_asks(): void
    {
        $once = $this->items->term($this->items->soldOnce(once: 800), ItemPriceTerm::Once);
        $family = $this->fixture->family();
        $this->savedFake($family['payer'], $this->plugin);
        $asMembership = $this->holdingStartingRole($family['adult'], StartingRoles::MEMBERSHIP);

        $this->callOperation('POST', '/api/v1/people/'.$family['adult']->public_id.'/recurringItems/take', $this->shownTake($family['adult']->public_id, ['itemPriceId' => $once->public_id], $asMembership), $asMembership)
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'money.account.chargeDue');
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $family['payer']->id)->count(), "Nothing is charged to the payer's method.");
        $this->assertSame(0, $this->stored(Invoice::class)->where('payer_person_id', $family['payer']->id)->count());

        $invoice = $this->ledger()->raise(new NewInvoice($family['payer'], LedgerInvoiceType::Checkout, [new PricedLine(new DueItem(InvoiceLineType::Fee, $once->public_id, 'A sticker pack', new Money(800, self::CURRENCY)))], $this->fixture->day(0)));
        $this->assertInstanceOf(Invoice::class, $invoice);
        $this->payInvoiceFromRead($invoice->public_id, [...$asMembership, 'Idempotency-Key' => 'pay-'.$this->unknownId()->value])
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'money.account.chargeDue');
    }

    public function test_a_take_at_a_price_paid_once_whose_charge_fails_voids_its_line_and_opens_no_case(): void
    {
        $member = $this->member('neverWorks');
        $once = $this->items->term($this->items->soldOnce(once: 1200), ItemPriceTerm::Once);
        $held = $this->stored(RecurringItem::class)->count();

        $taken = $this->holdings->taken($member, $once);
        $this->assertNull($taken->holding);
        $this->assertInstanceOf(Charge::class, $taken->charge);

        $this->work();

        $this->assertSame(PaymentsChargeState::Failed, $this->stored(Charge::class)->whereKey($taken->charge->id)->sole()->state);
        $this->assertSame($held, $this->stored(RecurringItem::class)->count());
        $invoice = $this->stored(Invoice::class)->where('payer_person_id', $member->id)->sole();
        $line = $this->linesOf($invoice)[0];
        $this->assertSame(InvoiceLineType::Fee, $line->type);
        $this->assertSame(1, $this->stored(InvoiceAdjustment::class)->where('invoice_line_id', $line->id)->where('type', 'void')->count(), 'The line of a take that failed is voided.');
        $this->assertSame(0, $this->app->make(LedgerReader::class)->view($invoice)->owed(), 'Nothing is owed for an item never had.');
        $this->assertSame(0, DB::table('hook_outbox')->where('name', 'recoveryCase.opened')->whereRaw("ids->>'personId' = ?", [$member->public_id])->count());
        $this->assertSame(0, $this->stored(RecoveryCase::class)->where('payer_person_id', $member->id)->count(), 'No case is opened.');
    }

    public function test_an_admin_takes_nothing_for_a_member_through_the_member_s_own_operation(): void
    {
        $member = $this->member();
        $item = $this->items->item(numbered: false);
        [, $as] = $this->signedIn([Permission::MoneyInvoicePay, Permission::MoneyCheckoutCreate, Permission::MembersPersonView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::MembersRecurringItemCreate]);

        $this->callOperation('POST', '/api/v1/people/'.$member->public_id.'/recurringItems/take', $this->shownTake($member->public_id, ['itemPriceId' => $this->yearly($item)->public_id], $as), $as)->assertStatus(403);

        $this->assertSame(0, $this->stored(RecurringItem::class)->where('holder_person_id', $member->id)->count());
    }

    public function test_another_person_is_refused_an_undeclared_field_is_refused_and_a_key_is_required(): void
    {
        $member = $this->member();
        $item = $this->items->item(numbered: false);
        $term = $this->yearly($item);
        [, $other] = $this->signedIn();
        [, $own] = $this->signedIn(person: $member);

        $refused = $this->callOperation('POST', '/api/v1/people/'.$member->public_id.'/recurringItems/take', $this->shownTake($member->public_id, ['itemPriceId' => $term->public_id], $other), $other)->assertStatus(403);
        $this->assertSame($refused->getContent(), $this->callOperation('POST', '/api/v1/people/'.$this->unknownId()->value.'/recurringItems/take', $this->shownTake($this->unknownId()->value, ['itemPriceId' => $term->public_id], $other), $other)->assertStatus(403)->getContent());
        $this->callOperation('POST', '/api/v1/people/'.$member->public_id.'/recurringItems/previewTake', ['itemPriceId' => $term->public_id], $other)->assertStatus(403);
        $this->callOperation('POST', '/api/v1/people/'.$member->public_id.'/recurringItems/take', $this->shownTake($member->public_id, ['itemPriceId' => $term->public_id, 'unitId' => 'x'], $own), $own)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['unitId']]]);
        $this->freshKeyForEachWrite = false;
        $this->callOperation('POST', '/api/v1/people/'.$member->public_id.'/recurringItems/take', $this->shownTake($member->public_id, ['itemPriceId' => $term->public_id], $own), $own)
            ->assertStatus(400)->assertJsonPath('error.code', 'idempotencyKeyNeeded');
        $this->assertSame(0, $this->stored(RecurringItem::class)->where('holder_person_id', $member->id)->count());
    }

    public function test_a_preview_prices_the_days_up_to_the_next_billing_day_and_writes_nothing(): void
    {
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $item = $this->items->item(yearly: 3650);
        $this->items->unit($item);
        $entries = $this->auditEntries();

        $preview = $this->callOperation('POST', '/api/v1/people/'.$member->public_id.'/recurringItems/previewTake', ['itemPriceId' => $this->yearly($item)->public_id], $as)
            ->assertStatus(200)->assertHeader('Cache-Control', 'no-store');

        $this->assertSame(['startsOn', 'endsOn', 'priceBeforeTax', 'tax', 'total', 'charges', 'freeUnits', 'includedWith', 'creditApplied', 'amountDue'], array_keys((array) $preview->json()));
        $preview->assertJsonPath('startsOn', $this->fixture->day(0))->assertJsonPath('charges', true)->assertJsonPath('freeUnits', 1)->assertJsonPath('total.currency', 'USD');
        $this->assertSame($entries, $this->auditEntries());
        $this->assertSame(0, $this->stored(RecurringItem::class)->where('holder_person_id', $member->id)->count());
    }

    /**
     * The notices of holdings on the job queue about one holding, by key.
     *
     * @param  string  $holdingId  The holding's public id.
     * @return list<string>
     */
    private function noticesFor(string $holdingId): array
    {
        $keys = [];
        foreach (DB::table('jobs')->orderBy('id')->get() as $job) {
            $command = json_decode((string) $job->payload, true, 512, JSON_THROW_ON_ERROR)['data']['command'] ?? '';
            $sent = is_string($command) ? unserialize($command, ['allowed_classes' => [SendRecurringItemNotice::class]]) : null;
            if ($sent instanceof SendRecurringItemNotice && $sent->holdingId === $holdingId) {
                $keys[] = $sent->notice;
            }
        }

        return $keys;
    }

    /**
     * A person signed in with a second factor proven, who holds one starting role, made under a name of the
     * test's own.
     *
     * @param  Person  $person  Who.
     * @param  string  $name  The starting role's name.
     * @return array<string, string> The headers that name them.
     */
    private function holdingStartingRole(Person $person, string $name): array
    {
        $made = $this->callers->signedIn($person);
        $this->app->make(SignInSessionRepository::class)->verifyFactor($made['session'], SignInFactor::AuthenticatorCode);
        $starting = array_values(array_filter(StartingRoles::all(), static fn (RoleDefinition $role): bool => $role->name === $name))[0];
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition($name.' '.$this->ids->next()->value, $starting->permissions));
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->grantRole($person, $role, null, ActedBy::system()));

        return $made['headers'];
    }
}
