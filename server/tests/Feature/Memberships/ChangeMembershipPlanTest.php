<?php

declare(strict_types=1);

namespace Tests\Feature\Memberships;

use App\Contracts\Memberships\Memberships;
use App\Contracts\Pricing\PriceQuotes;
use App\Contracts\Pricing\PriceRequest;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerAdjustmentType;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\Memberships\PlanChangeState;
use App\Enums\Memberships\PlanTerm;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Enums\Payments\PaymentsChargeState;
use App\Jobs\Memberships\ApplyScheduledPlanChanges;
use App\Jobs\Memberships\SendPlanChangeNotice;
use App\Models\Ledger\Credit;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPlanChange;
use App\Models\Memberships\Plan;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\Audit\MigrationWindow;
use App\Services\Billing\BillingDays;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use App\Services\Ledger\PaidLineHandlers;
use App\Services\Memberships\MembershipPlanChanges;
use App\Services\Memberships\MembershipPlans;
use App\Services\Memberships\MembershipReferenceHolder;
use App\Services\Memberships\PlanChangeNotices;
use App\Services\Memberships\PlanChangePaidLines;
use App\Services\Memberships\PlanService;
use App\Support\ActedBy;
use App\Support\Billing\BillingDay;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\LineTerm;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\PricedLine;
use App\Support\Memberships\Money;
use App\Support\Memberships\NewMembership;
use App\Support\Memberships\NewPlan;
use App\Support\Memberships\PlanChange;
use App\Support\Payments\ChargeFollowUps;
use App\Support\People\PersonMerge;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Feature\Billing\BillingTestCase;
use Tests\Feature\Billing\MembershipTermDays;
use Tests\Support\FakeActorContext;
use Tests\Support\IntegrationKeys\KeyColumnChecks;
use Tests\Support\IntegrationKeys\KeysAlone;
use Tests\Support\Memberships\ShownPlanChange;

/**
 * previewMembershipPlanChange, changeMembershipPlan and removeMembershipPlanChange (docs/design.md MEM-7,
 * PAY-38 to PAY-44, D306, SEC-10): a member moves up only. A move to a dearer plan is one invoice of two
 * lines, charged at once, and the plan changes when the charge succeeds; a declined charge leaves the plan,
 * voids every line and leaves no debt, credit or case. Monthly to yearly is a move up, charged at once for a
 * whole year from today, which becomes the billing day. A move down is an admin's, at the end of the paid
 * term with nothing given back, scheduled and removable until then, or now with what it gives back left as
 * credit; the member asking one is refused. A change that waits is removed by whoever may ask for one, the
 * holder, or the payer of a household's membership, with their tokens, and an admin or a key, and by nobody else. The credit follows the present term's line as it stands and never
 * passes the old plan's price, and the preview equals the invoice to the minor unit.
 * A key alone changes a plan with one charge, both naming the key, is refused without the permission to charge, and is refused while its column is pending.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class ChangeMembershipPlanTest extends BillingTestCase
{
    /** What an admin who changes a plan for a member holds, with the classes that read the answer whole. */
    private const array ADMIN = [Permission::MembersMembershipCancel, Permission::MembersMembershipReactivate, Permission::MembersMembershipPlanChangeCreate, Permission::MembersMembershipPlanChangeDelete, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::MembersPersonView];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->make(PaidLineHandlers::class)->register(InvoiceLineType::PlanChangeCharge, fn (): PlanChangePaidLines => $this->app->make(PlanChangePaidLines::class));
        $this->app->make(ChargeFollowUps::class)->add(PaymentsChargeOrigin::MembershipChange, function (Charge $charge): void {
            $this->app->make(MembershipPlanChanges::class)->chargeEnded($charge);
        });
    }

    #[Group('slow')]
    public function test_a_move_up_paid_is_one_invoice_of_two_lines_the_plan_is_new_at_once_and_the_next_renewal_is_at_the_new_price(): void
    {
        ['payer' => $payer, 'membership' => $membership, 'from' => $regular, 'to' => $family, 'start' => $start, 'last' => $last, 'today' => $today] = $this->upgrade();
        [, $as] = $this->signedIn(person: $payer);
        [$credit, $charge, $due] = $this->expected($start, $last, $today, 2500, 4000);

        $preview = $this->callOperationFromRead('POST', $this->previews($membership), ['planId' => $family->public_id], $as);

        $preview->assertStatus(200)->assertJsonPath('direction', 'up')->assertJsonPath('takesEffect', 'now')->assertJsonPath('effectiveOn', $today)
            ->assertJsonPath('atTermEnd', null)->assertJsonPath('now', null)
            ->assertJsonPath('fromPlan.id', $regular->public_id)->assertJsonPath('toPlan.id', $family->public_id)
            ->assertJsonPath('price.total.amount', $due)->assertJsonPath('price.lines.0.type', 'planChangeCredit')->assertJsonPath('price.lines.0.total.amount', -$credit)
            ->assertJsonPath('price.lines.1.type', 'planChangeCharge')->assertJsonPath('price.lines.1.total.amount', $charge)
            ->assertJsonPath('renewalOn', MembershipTermDays::after($last, 1))->assertJsonPath('renewalPrice.amount', 4000);
        $this->assertSame('no-store', $preview->headers->get('Cache-Control'));
        $this->assertSame(0, $this->stored(MembershipPlanChange::class)->where('membership_id', $membership->id)->count(), 'A preview writes nothing.');
        $this->assertStringContainsString((string) (self::days($today, $last)), (string) $preview->json('price.lines.0.words'), 'Each line states its days.');
        $this->assertStringEndsWith('at $25.00 a month', (string) $preview->json('price.lines.0.words'), 'Each line states the price it was worked from, as an amount is written.');
        $this->assertStringEndsWith('at $40.00 a month', (string) $preview->json('price.lines.1.words'));

        $made = $this->callOperationFromRead('POST', $this->changes($membership), $this->shown($membership, ['planId' => $family->public_id, 'effectiveOn' => $today]), $as);

        $made->assertStatus(202)->assertJsonPath('state', 'pending')->assertJsonPath('effectiveOn', $today)->assertJsonPath('membershipId', $membership->public_id);
        $this->assertSame([], $this->reauthentications->asked, 'The payer is asked no reauthentication.');
        $this->assertSame($regular->public_id, $this->read($membership, $as)->assertJsonPath('pendingPlanChange.state', 'pending')->json('plan.id'), 'The plan stays until the charge succeeds.');
        $invoice = $this->stored(Invoice::class)->where('public_id', $made->json('invoiceId'))->sole();
        $this->assertSame(LedgerInvoiceType::PlanChange, $invoice->type);
        $lines = $this->stored(InvoiceLine::class)->where('invoice_id', $invoice->id)->orderBy('position')->get();
        $this->assertSame([[InvoiceLineType::PlanChangeCredit, -$credit], [InvoiceLineType::PlanChangeCharge, $charge]], $lines->map(static fn (InvoiceLine $line): array => [$line->type, $line->amount])->all());
        $chargeRow = $this->stored(Charge::class)->where('public_id', $made->json('chargeId'))->sole();
        $this->assertSame([$due, PaymentsChargeOrigin::MembershipChange], [$chargeRow->amount, $chargeRow->origin], 'The charge is the invoice\'s total and the preview\'s.');

        $this->work();

        $read = $this->read($membership, $as)->assertJsonPath('plan.id', $family->public_id)->assertJsonPath('pendingPlanChange', null)->assertJsonPath('paidThrough', $last);
        $this->assertSame('good', $read->json('standing'));
        $change = $this->stored(MembershipPlanChange::class)->where('public_id', $made->json('id'))->sole();
        $this->assertSame([PlanChangeState::Applied, $today], [$change->state, $change->effective_on]);
        $this->assertEquals([['planChangeId' => $change->public_id, 'membershipId' => $membership->public_id, 'personId' => $payer->public_id, 'fromPlanId' => $regular->public_id, 'toPlanId' => $family->public_id, 'effectiveOn' => $today]], ApiTestCase::withoutTags($this->planChanged($membership)));

        $renewalDay = MembershipTermDays::after($last, 1);
        $this->onDay($renewalDay);
        $this->runHour();
        [$renewal] = $this->renewals($payer);
        $line = $this->stored(InvoiceLine::class)->where('invoice_id', $renewal->id)->sole();
        $this->assertSame([4000, $renewalDay], [$line->amount, $line->term_starts_on], 'The next renewal is at the new price, on the billing day as it was.');
    }

    public function test_a_payers_personal_token_moves_their_plan_up_with_one_charge_made_under_the_token(): void
    {
        ['payer' => $payer, 'membership' => $membership, 'to' => $family, 'today' => $today] = $this->upgrade();
        [, $token, $tokenId] = $this->signedInWithPersonalToken(person: $payer);
        $headers = [...$token, 'Idempotency-Key' => 'change-'.$this->unknownId()->value];

        $body = $this->shown($membership, ['planId' => $family->public_id, 'effectiveOn' => $today]);
        $made = $this->callOperationFromRead('POST', $this->changes($membership), $body, $headers)->assertStatus(202);
        $this->callOperationFromRead('POST', $this->changes($membership), $body, $headers)->assertStatus(202)->assertJsonPath('id', $made->json('id'));

        $this->assertSame(1, $this->stored(Charge::class)->where('person_id', $payer->id)->where('origin', PaymentsChargeOrigin::MembershipChange->value)->count());
        $this->assertSame([$tokenId], $this->madeInSessions((string) $made->json('chargeId')));
        $this->assertSame([$tokenId], $this->madeInSessions((string) $made->json('id')));
        $this->work();
        $this->assertSame($family->public_id, $this->read($membership, $token)->json('plan.id'));
    }

    public function test_a_payers_personal_token_narrowed_moves_their_plan_up_only_with_moneys_changing(): void
    {
        ['payer' => $payer, 'membership' => $membership, 'to' => $family, 'today' => $today] = $this->upgrade();
        $members = $this->callers->withPersonalToken($payer, [TokenScope::MembersChange])['headers'];
        $paying = $this->callers->withPersonalToken($payer, [TokenScope::MembersChange, TokenScope::MoneyChange])['headers'];
        $body = ['planId' => $family->public_id, 'effectiveOn' => $today];

        $this->callOperationFromRead('POST', $this->changes($membership), $this->shown($membership, $body), [...$members, 'Idempotency-Key' => 'change-'.$this->unknownId()->value])->assertStatus(403)
            ->assertJsonPath('error.code', 'scopeExcludes')->assertJsonPath('error.message', 'This token was not given Money: read and change. Make a new token that includes it.');
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $payer->id)->where('origin', PaymentsChargeOrigin::MembershipChange->value)->count());
        $this->callOperationFromRead('POST', $this->changes($membership), $this->shown($membership, $body), [...$paying, 'Idempotency-Key' => 'change-'.$this->unknownId()->value])->assertStatus(202);
        $this->assertSame(1, $this->stored(Charge::class)->where('person_id', $payer->id)->where('origin', PaymentsChargeOrigin::MembershipChange->value)->count());
    }

    public function test_a_move_up_declined_leaves_the_plan_voids_every_line_and_leaves_no_debt_credit_or_case_and_a_second_change_waits(): void
    {
        ['payer' => $payer, 'membership' => $membership, 'from' => $regular, 'to' => $family, 'today' => $today] = $this->upgrade('neverWorks');
        [, $as] = $this->signedIn(person: $payer);
        $credits = $this->stored(Credit::class)->where('payer_person_id', $payer->id)->count();

        $made = $this->callOperationFromRead('POST', $this->changes($membership), $this->shown($membership, ['planId' => $family->public_id, 'effectiveOn' => $today]), $as)->assertStatus(202);
        $this->callOperationFromRead('POST', $this->changes($membership), $this->shown($membership, ['planId' => $this->planOf(PlanTerm::Monthly, 1000)->public_id, 'effectiveOn' => MembershipTermDays::after($today, 1)]), $as)
            ->assertStatus(409)->assertJsonPath('error.code', 'planChangeWaiting');
        $this->callOperationFromRead('DELETE', $this->changes($membership).'/'.$made->json('id'), null, $as)->assertStatus(409)->assertJsonPath('error.code', 'paymentUnderWay');
        [, $admin] = $this->signedIn(self::ADMIN);
        $this->callOperationFromRead('DELETE', $this->changes($membership).'/'.$made->json('id'), null, $admin)->assertStatus(409)->assertJsonPath('error.code', 'paymentUnderWay');

        $this->work();

        $this->assertSame(PaymentsChargeState::Failed, $this->stored(Charge::class)->where('public_id', $made->json('chargeId'))->sole()->state);
        $this->read($membership, $as)->assertJsonPath('plan.id', $regular->public_id)->assertJsonPath('pendingPlanChange', null);
        $this->assertSame(PlanChangeState::Failed, $this->stored(MembershipPlanChange::class)->where('public_id', $made->json('id'))->sole()->state);
        $invoice = $this->stored(Invoice::class)->where('public_id', $made->json('invoiceId'))->sole();
        $reader = $this->app->make(LedgerReader::class);
        $figures = $reader->figures(array_map(static fn (InvoiceLine $line): int => $line->id, $reader->linesOf($invoice)));
        $this->assertCount(2, $figures);
        foreach ($figures as $line) {
            $this->assertTrue($line->void, 'Every line is void.');
            $this->assertSame(0, $line->owed());
        }
        $this->assertSame($credits, $this->stored(Credit::class)->where('payer_person_id', $payer->id)->count(), 'No credit is left.');
        $balance = $reader->balance($payer);
        $this->assertSame([0, 0], [$balance->owed->amount, $balance->inCredit->amount], 'No debt and no credit is left.');
        $this->assertSame([], $this->cases->opened, 'No recovery case is opened.');
        $this->assertSame([], $this->planChanged($membership));
        $this->assertSame([$made->json('id')], $this->planChangeNoticesQueued(), 'The payer is told.');

        $this->sendPlanChangeNotices();
        $told = array_values(array_filter($this->notifier->sent, static fn (array $sent): bool => $sent['key'] === PlanChangeNotices::FAILED));
        $this->assertCount(1, $told);
        $this->assertSame($payer->id, $told[0]['target']->recipient->person?->id);
        $this->assertSame('The card was declined. Save another card to try again.', $told[0]['target']->parameters['reason']);
        $this->callOperationFromRead('POST', $this->previews($membership), ['planId' => $family->public_id], $as)->assertStatus(200)->assertJsonPath('takesEffect', 'now');
    }

    public function test_a_move_up_spends_the_payers_credit_first_and_charges_the_rest(): void
    {
        ['payer' => $payer, 'membership' => $membership, 'to' => $family, 'start' => $start, 'last' => $last, 'today' => $today] = $this->upgrade();
        [, $as] = $this->signedIn(person: $payer);
        [, , $due] = $this->expected($start, $last, $today, 2500, 4000);
        $this->assertGreaterThan(300, $due);
        $this->assertInstanceOf(Credit::class, DB::transaction(fn (): mixed => $this->app->make(Ledger::class)->giveCredit($payer, new Money(300, 'USD'), 'A sample credit.')));

        $this->callOperationFromRead('POST', $this->previews($membership), ['planId' => $family->public_id], $as)->assertStatus(200)
            ->assertJsonPath('price.total.amount', $due)->assertJsonPath('creditApplied.amount', 300)->assertJsonPath('amountDue.amount', $due - 300);
        $this->callOperationFromRead('POST', $this->changes($membership), ['planId' => $family->public_id, 'effectiveOn' => $today, 'expectedTotal' => ['amount' => $due, 'currency' => 'USD']], $as)
            ->assertStatus(409)->assertJsonPath('error.code', 'priceChanged')->assertJsonPath('error.total.amount', $due - 300);
        $made = $this->callOperationFromRead('POST', $this->changes($membership), $this->shown($membership, ['planId' => $family->public_id, 'effectiveOn' => $today]), $as)->assertStatus(202);

        $this->assertSame($due - 300, $this->stored(Charge::class)->where('public_id', $made->json('chargeId'))->sole()->amount);
        $this->assertSame(0, $this->app->make(LedgerReader::class)->spendableTotal($payer));
        $this->work();
        $this->read($membership, $as)->assertJsonPath('plan.id', $family->public_id);
    }

    public function test_a_move_up_the_credit_covers_is_applied_at_once_with_no_charge(): void
    {
        ['payer' => $payer, 'membership' => $membership, 'to' => $family, 'today' => $today] = $this->upgrade();
        [, $as] = $this->signedIn(person: $payer);
        $this->assertInstanceOf(Credit::class, DB::transaction(fn (): mixed => $this->app->make(Ledger::class)->giveCredit($payer, new Money(10000, 'USD'), 'A sample credit.')));

        $made = $this->callOperationFromRead('POST', $this->changes($membership), $this->shown($membership, ['planId' => $family->public_id, 'effectiveOn' => $today]), $as)->assertStatus(202)
            ->assertJsonPath('state', 'applied')->assertJsonPath('chargeId', null);

        $this->read($membership, $as)->assertJsonPath('plan.id', $family->public_id);
        $this->assertSame(0, $this->app->make(LedgerReader::class)->view($this->stored(Invoice::class)->where('public_id', $made->json('invoiceId'))->sole())->owed());
    }

    public function test_a_move_up_whose_charge_fails_gives_the_credit_it_spent_back(): void
    {
        ['payer' => $declined, 'membership' => $other, 'to' => $dearer, 'today' => $day] = $this->upgrade('neverWorks');
        [, $theirs] = $this->signedIn(person: $declined);
        $this->assertInstanceOf(Credit::class, DB::transaction(fn (): mixed => $this->app->make(Ledger::class)->giveCredit($declined, new Money(300, 'USD'), 'A sample credit.')));
        $this->callOperationFromRead('POST', $this->changes($other), $this->shown($other, ['planId' => $dearer->public_id, 'effectiveOn' => $day]), $theirs)->assertStatus(202);
        $this->assertSame(0, $this->app->make(LedgerReader::class)->spendableTotal($declined));
        $this->work();

        $this->assertSame(300, $this->app->make(LedgerReader::class)->spendableTotal($declined), 'The credit spent comes back.');
        $this->read($other, $theirs)->assertJsonPath('pendingPlanChange', null);
    }

    public function test_the_credit_is_nothing_for_a_term_a_code_paid_whole_and_the_preview_equals_the_invoice(): void
    {
        ['payer' => $payer, 'membership' => $membership, 'to' => $family, 'start' => $start, 'last' => $last, 'today' => $today] = $this->upgrade('succeeded', 0);
        [, $as] = $this->signedIn(person: $payer);
        [, $charge] = $this->expected($start, $last, $today, 0, 4000);

        $preview = $this->callOperationFromRead('POST', $this->previews($membership), ['planId' => $family->public_id], $as)->assertStatus(200);
        $made = $this->callOperationFromRead('POST', $this->changes($membership), $this->shown($membership, ['planId' => $family->public_id, 'effectiveOn' => $today]), $as)->assertStatus(202);

        $this->assertSame(0, $preview->json('price.lines.0.total.amount'), 'Nothing was paid, so nothing is credited.');
        $this->assertSame($charge, $preview->json('price.total.amount'));
        $invoice = $this->stored(Invoice::class)->where('public_id', $made->json('invoiceId'))->sole();
        $this->assertSame($preview->json('price.total.amount'), $this->app->make(LedgerReader::class)->view($invoice)->total(), 'The preview equals the invoice to the minor unit.');
    }

    public function test_the_credit_follows_what_stands_of_a_term_half_given_back_and_never_passes_the_old_plan_s_price(): void
    {
        ['payer' => $payer, 'membership' => $membership, 'to' => $family, 'start' => $start, 'last' => $last, 'today' => $today, 'term' => $term] = $this->upgrade();
        [, $as] = $this->signedIn(person: $payer);
        $termLine = $this->stored(InvoiceLine::class)->where('invoice_id', $term->id)->sole();
        $this->actors->actingAs(FakeActorContext::person(), fn (): mixed => $this->ledger()->adjust($term, $termLine, LedgerAdjustmentType::Void, 1250, 'Half given back.', ActedBy::system()));
        [$credit] = $this->expected($start, $last, $today, 1250, 4000);

        $this->callOperationFromRead('POST', $this->previews($membership), ['planId' => $family->public_id], $as)->assertStatus(200)->assertJsonPath('price.lines.0.total.amount', -$credit);

        $dearer = $this->upgrade('succeeded', 9000);
        [, $asOther] = $this->signedIn(person: $dearer['payer']);
        [$capped] = $this->expected($dearer['start'], $dearer['last'], $dearer['today'], 2500, 4000);
        $this->callOperationFromRead('POST', $this->previews($dearer['membership']), ['planId' => $dearer['to']->public_id], $asOther)->assertStatus(200)
            ->assertJsonPath('price.lines.0.total.amount', -$capped);
    }

    public function test_a_member_asking_a_move_down_is_refused_and_moves_nothing(): void
    {
        ['payer' => $payer, 'membership' => $membership, 'today' => $today] = $this->upgrade();
        [, $as] = $this->signedIn(person: $payer);
        $smaller = $this->planOf(PlanTerm::Monthly, 1500);
        $yearly = $this->planOf(PlanTerm::Yearly, 27000);
        $ledger = $this->ledgerCounts();

        $this->callOperationFromRead('POST', $this->previews($membership), ['planId' => $smaller->public_id], $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        foreach (['termEnd', 'now'] as $way) {
            $this->callOperationFromRead('POST', $this->changes($membership), $this->shown($membership, ['planId' => $smaller->public_id, 'takesEffect' => $way, 'effectiveOn' => $today]), $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        }
        $this->callOperationFromRead('POST', $this->changes($membership), $this->shown($membership, ['planId' => $yearly->public_id, 'takesEffect' => 'now', 'effectiveOn' => $today]), $as)
            ->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => ['takesEffect']]]);
        $this->callOperationFromRead('POST', $this->changes($membership), $this->shown($membership, ['planId' => $yearly->public_id, 'takesEffect' => 'later', 'effectiveOn' => $today]), $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['takesEffect']]]);

        $this->assertSame($ledger, $this->ledgerCounts(), 'Nothing moves on the ledger.');
        $this->assertSame(0, $this->stored(MembershipPlanChange::class)->where('membership_id', $membership->id)->count());
    }

    #[Group('slow')]
    public function test_an_admin_s_move_down_at_the_end_of_the_paid_term_moves_nothing_on_the_ledger_until_one_renewal_at_the_new_price(): void
    {
        $start = $this->billingToday();
        $billingDay = new BillingDay($start);
        $payer = $this->payer();
        $regular = $this->planOf(PlanTerm::Monthly, 2500);
        $smaller = $this->planOf(PlanTerm::Monthly, 1500);
        $last = MembershipTermDays::lastOf($billingDay, $start);
        $membership = $this->paidMembership($payer, $regular, $start, $last);
        $today = MembershipTermDays::after($start, 5);
        $this->onDay($today);
        [, $as] = $this->signedIn(person: $payer);
        [, $admin] = $this->signedIn(self::ADMIN);
        $renewalDay = MembershipTermDays::after($last, 1);
        $ledger = $this->ledgerCounts();
        [$credit, $charge, $due] = $this->expected($start, $last, $today, 2500, 1500);

        $preview = $this->callOperationFromRead('POST', $this->previews($membership), ['planId' => $smaller->public_id], $admin);

        $preview->assertStatus(200)->assertJsonPath('direction', 'down')->assertJsonPath('takesEffect', null)->assertJsonPath('effectiveOn', $today)
            ->assertJsonPath('atTermEnd', $renewalDay)->assertJsonPath('now.amount.amount', -$due)->assertJsonPath('now.refundTo', 'credit')
            ->assertJsonPath('price.lines.0.total.amount', -$credit)->assertJsonPath('price.lines.1.total.amount', $charge)->assertJsonPath('price.total.amount', $due)
            ->assertJsonPath('renewalPrice.amount', 1500);
        $this->callOperationFromRead('POST', $this->changes($membership), $this->shown($membership, ['planId' => $smaller->public_id, 'effectiveOn' => $renewalDay]), $admin)
            ->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => ['takesEffect']]]);
        $this->callOperationFromRead('POST', $this->changes($membership), $this->shown($membership, ['planId' => $smaller->public_id, 'takesEffect' => 'termEnd', 'effectiveOn' => $today]), $admin)
            ->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => ['effectiveOn']]]);
        $made = $this->callOperationFromRead('POST', $this->changes($membership), $this->shown($membership, ['planId' => $smaller->public_id, 'takesEffect' => 'termEnd', 'effectiveOn' => $renewalDay]), $admin);

        $made->assertStatus(202)->assertJsonPath('state', 'scheduled')->assertJsonPath('effectiveOn', $renewalDay)->assertJsonPath('chargeId', null)->assertJsonPath('invoiceId', null);
        $this->assertSame($ledger, $this->ledgerCounts(), 'Nothing moves on the ledger.');
        $this->read($membership, $as)->assertJsonPath('plan.id', $regular->public_id)->assertJsonPath('pendingPlanChange.id', $made->json('id'))->assertJsonPath('pendingPlanChange.state', 'scheduled');

        $this->onDay($renewalDay);
        $this->runHour();
        $this->runHour();
        $this->applyDue();
        $this->applyDue();

        $renewals = $this->renewals($payer);
        $this->assertCount(1, $renewals, 'One renewal.');
        $line = $this->stored(InvoiceLine::class)->where('invoice_id', $renewals[0]->id)->sole();
        $this->assertSame([1500, $renewalDay], [$line->amount, $line->term_starts_on], 'At the new price, on the billing day as it was.');
        $this->read($membership, $as)->assertJsonPath('plan.id', $smaller->public_id)->assertJsonPath('pendingPlanChange', null);
        $this->assertSame(PlanChangeState::Applied, $this->stored(MembershipPlanChange::class)->where('public_id', $made->json('id'))->sole()->state);
        $this->assertCount(1, $this->planChanged($membership), 'Announced once when the day came.');
        $this->assertSame($regular->id, $this->app->make(MembershipPlans::class)->on($membership, $last)->id, 'The days before stay on the old plan.');
    }

    #[Group('slow')]
    public function test_an_admin_s_move_down_scheduled_is_removed_by_the_admin_and_by_canceling(): void
    {
        $start = $this->billingToday();
        $billingDay = new BillingDay($start);
        $payer = $this->payer();
        $regular = $this->planOf(PlanTerm::Monthly, 2500);
        $smaller = $this->planOf(PlanTerm::Monthly, 1500);
        $last = MembershipTermDays::lastOf($billingDay, $start);
        $membership = $this->paidMembership($payer, $regular, $start, $last);
        [, $as] = $this->signedIn(person: $payer);
        [, $admin] = $this->signedIn(self::ADMIN);
        $renewalDay = MembershipTermDays::after($last, 1);
        $body = ['planId' => $smaller->public_id, 'takesEffect' => 'termEnd', 'effectiveOn' => $renewalDay];
        $made = $this->callOperationFromRead('POST', $this->changes($membership), $this->shown($membership, $body), $admin)->assertStatus(202);

        $kept = $this->callOperationFromRead('DELETE', $this->changes($membership).'/'.$made->json('id'), null, $admin);

        $kept->assertStatus(200)->assertJsonPath('pendingPlanChange', null)->assertJsonPath('plan.id', $regular->public_id);
        $this->assertSame('no-store', $kept->headers->get('Cache-Control'));
        $this->callOperationFromRead('DELETE', $this->changes($membership).'/'.$made->json('id'), null, $admin)->assertStatus(200)->assertJsonPath('pendingPlanChange', null);
        $this->assertSame(PlanChangeState::Removed, $this->stored(MembershipPlanChange::class)->where('public_id', $made->json('id'))->sole()->state);

        $again = $this->callOperationFromRead('POST', $this->changes($membership), $this->shown($membership, $body), $admin)->assertStatus(202);
        $this->callOperationFromRead('POST', '/api/v1/memberships/'.$membership->public_id.'/cancel', null, $as)->assertStatus(200)->assertJsonPath('pendingPlanChange', null);
        $this->assertSame(PlanChangeState::Removed, $this->stored(MembershipPlanChange::class)->where('public_id', $again->json('id'))->sole()->state, 'Canceling removes it.');
        $this->callOperationFromRead('POST', '/api/v1/memberships/'.$membership->public_id.'/reactivate', null, $as)->assertStatus(200);

        $this->onDay($renewalDay);
        $this->runHour();
        [$renewal] = $this->renewals($payer);
        $this->assertSame(2500, $this->stored(InvoiceLine::class)->where('invoice_id', $renewal->id)->sole()->amount);
    }

    #[Group('slow')]
    public function test_a_waiting_change_is_removed_by_the_holder_a_households_payer_a_personal_token_and_a_key_and_by_nobody_else(): void
    {
        [, $admin] = $this->signedIn(self::ADMIN);
        $smaller = $this->planOf(PlanTerm::Monthly, 1500);
        $own = $this->paidHere($this->fixture->inGoodStanding());
        $holder = $this->stored(Person::class)->whereKey($own->person_id)->sole();
        $family = $this->fixture->family();
        $household = $this->paidHere($family['membership']);
        $key = KeysAlone::make($this->app, $this->people, self::ADMIN);
        $schedule = function (Membership $membership, Plan $to) use ($admin): string {
            $body = ['planId' => $to->public_id, 'takesEffect' => 'termEnd', 'effectiveOn' => $this->fixture->day(21)];

            return (string) $this->callOperationFromRead('POST', $this->changes($membership), $this->shown($membership, $body), $admin)->assertStatus(202)->json('id');
        };

        foreach ([
            'the holder' => [$own, $smaller, $this->signedIn(person: $holder)[1]],
            'the holder\'s personal token' => [$own, $smaller, $this->callers->withPersonalToken($holder)['headers']],
            'the household\'s payer' => [$household, $this->smallerFamilyPlan(), $this->signedIn(person: $family['payer'])[1]],
            'a key that may change memberships' => [$own, $smaller, KeysAlone::headers($key)],
        ] as $who => [$membership, $to, $as]) {
            $id = $schedule($membership, $to);
            $removed = $this->callOperationFromRead('DELETE', $this->changes($membership).'/'.$id, null, $as);
            $this->assertSame(200, $removed->getStatusCode(), $who.' removes it: '.$removed->getContent());
            $removed->assertJsonPath('pendingPlanChange', null)->assertHeader('Cache-Control', 'no-store');
            $this->assertSame(PlanChangeState::Removed, $this->stored(MembershipPlanChange::class)->where('public_id', $id)->sole()->state, $who.' removes it.');
        }

        $guardianAndMinor = $this->people->guardianAndMinor();
        $minors = $this->paidHere($this->fixture->inGoodStanding(holder: $guardianAndMinor['minor']));
        $this->fixture->inGoodStanding(holder: $guardianAndMinor['guardian']);
        $otherFamily = $this->fixture->family();
        $waiting = ['own' => $schedule($own, $smaller), 'household' => $schedule($household, $this->smallerFamilyPlan()), 'minor' => $schedule($minors, $smaller)];
        foreach ([
            'another member' => ['own', $own, $this->signedIn()[1]],
            'another household\'s payer' => ['household', $household, $this->signedIn(person: $otherFamily['payer'])[1]],
            'another adult on the plan' => ['household', $household, $this->signedIn(person: $family['adult'])[1]],
            'a guardian, a member, who neither pays nor is covered' => ['minor', $minors, $this->signedIn(person: $guardianAndMinor['guardian'])[1]],
        ] as $who => [$which, $membership, $as]) {
            $this->callOperationFromRead('DELETE', $this->changes($membership).'/'.$waiting[$which], null, $as)->assertStatus(403);
            $this->assertSame(PlanChangeState::Scheduled, $this->stored(MembershipPlanChange::class)->where('public_id', $waiting[$which])->sole()->state, $who.' is refused.');
        }
        $unable = KeysAlone::make($this->app, $this->people, [Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::MembersPersonView]);
        $this->callOperationFromRead('DELETE', $this->changes($own).'/'.$waiting['own'], null, KeysAlone::headers($unable))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame(PlanChangeState::Scheduled, $this->stored(MembershipPlanChange::class)->where('public_id', $waiting['own'])->sole()->state, 'A key that may not change memberships is refused.');
    }

    public function test_a_move_up_whose_plan_price_an_admin_changed_after_the_preview_is_refused_with_the_new_total_and_nothing_is_written(): void
    {
        $this->freezeTime();
        ['payer' => $payer, 'membership' => $membership, 'to' => $family, 'start' => $start, 'last' => $last, 'today' => $today] = $this->upgrade();
        [, $as] = $this->signedIn(person: $payer);
        $shown = $this->callOperationFromRead('POST', $this->previews($membership), ['planId' => $family->public_id], $as)->assertStatus(200)->json('price.total');
        $this->assertInstanceOf(Plan::class, $this->app->make(PlanService::class)->change($family, new PlanChange(price: new Money(5000, self::CURRENCY))));
        [, , $due] = $this->expected($start, $last, $today, 2500, 5000);
        $this->assertNotSame($due, $shown['amount']);
        $key = [...$as, 'Idempotency-Key' => 'change-'.$this->unknownId()->value];
        $before = $this->ledgerCounts();

        $this->callOperationFromRead('POST', $this->changes($membership), ['planId' => $family->public_id, 'effectiveOn' => $today, 'expectedTotal' => $shown], $key)
            ->assertStatus(409)->assertJsonPath('error.code', 'priceChanged')->assertJsonPath('error.total.amount', $due)->assertJsonPath('error.total.currency', self::CURRENCY);
        $this->assertSame($before, $this->ledgerCounts(), 'Nothing is raised or charged.');
        $this->assertSame(0, $this->stored(MembershipPlanChange::class)->where('membership_id', $membership->id)->count(), 'Nothing is changed.');

        $made = $this->callOperationFromRead('POST', $this->changes($membership), ['planId' => $family->public_id, 'effectiveOn' => $today, 'expectedTotal' => ['amount' => $due, 'currency' => self::CURRENCY]], $key)->assertStatus(202)->assertJsonPath('state', 'pending');
        $this->assertSame($due, $this->stored(Charge::class)->where('public_id', $made->json('chargeId'))->sole()->amount, 'The charge is what the server worked out, as sent.');
    }

    public function test_the_amount_shown_is_held_to_the_quote_the_invoice_is_raised_from(): void
    {
        ['payer' => $payer, 'membership' => $membership, 'to' => $family, 'today' => $today] = $this->upgrade();
        // A price rule keyed on what each line is for: it adds 1.00 to a charge for the change itself, which
        // the preview's quote, keyed on the membership, never sees.
        $inner = $this->app->make(PriceQuotes::class);
        $this->app->instance(PriceQuotes::class, new class($inner, $membership->public_id) implements PriceQuotes
        {
            /**
             * @param  PriceQuotes  $inner  The quote it adds to.
             * @param  string  $membershipId  What the preview's lines are for.
             */
            public function __construct(private readonly PriceQuotes $inner, private readonly string $membershipId) {}

            /**
             * Price, adding 1.00 to a charge line for anything but the membership.
             *
             * @param  PriceRequest  $request  What to price.
             * @return list<PricedLine>|Refusal
             */
            #[\Override]
            public function quote(PriceRequest $request): array|Refusal
            {
                $items = array_map(fn (DueItem $item): DueItem => $item->type !== InvoiceLineType::PlanChangeCharge || $item->forId === $this->membershipId ? $item
                    : new DueItem($item->type, $item->forId, $item->words, new Money($item->amount->amount + 100, $item->amount->currency), $item->term, $item->taxClassKey, $item->givesBackTaxes, $item->givesBackClassKey, $item->givesBackLineId, $item->classOfType), $request->items);

                return $this->inner->quote(new PriceRequest($items, $request->onDay, $request->payerPersonId, $request->code, $request->order));
            }
        });
        $this->app->forgetInstance(MembershipPlanChanges::class);
        [, $as] = $this->signedIn(person: $payer);
        $shown = $this->callOperationFromRead('POST', $this->previews($membership), ['planId' => $family->public_id], $as)->assertStatus(200)->json('price.total');
        $key = [...$as, 'Idempotency-Key' => 'change-'.$this->unknownId()->value];
        $before = $this->ledgerCounts();

        $this->callOperationFromRead('POST', $this->changes($membership), ['planId' => $family->public_id, 'effectiveOn' => $today, 'expectedTotal' => $shown], $key)
            ->assertStatus(409)->assertJsonPath('error.code', 'priceChanged')->assertJsonPath('error.total.amount', $shown['amount'] + 100);
        $this->assertSame($before, $this->ledgerCounts(), 'Nothing is raised or charged.');
        $this->assertSame(0, $this->stored(MembershipPlanChange::class)->where('membership_id', $membership->id)->count(), 'Nothing is changed.');

        $made = $this->callOperationFromRead('POST', $this->changes($membership), ['planId' => $family->public_id, 'effectiveOn' => $today, 'expectedTotal' => ['amount' => $shown['amount'] + 100, 'currency' => self::CURRENCY]], $key)->assertStatus(202);
        $this->assertSame($shown['amount'] + 100, $this->stored(Charge::class)->where('public_id', $made->json('chargeId'))->sole()->amount, 'The charge is the invoice\'s, as compared.');
    }

    public function test_a_move_down_sends_nothing_and_a_change_sent_without_the_amount_or_with_another_is_refused(): void
    {
        ['membership' => $membership, 'last' => $last, 'today' => $today] = $this->upgrade();
        [, $admin] = $this->signedIn(self::ADMIN);
        $smaller = $this->planOf(PlanTerm::Monthly, 1500);
        $body = ['planId' => $smaller->public_id, 'takesEffect' => 'termEnd', 'effectiveOn' => MembershipTermDays::after($last, 1)];

        $this->callOperationFromRead('POST', $this->changes($membership), $body, $admin)->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => ['expectedTotal']]]);
        $this->callOperationFromRead('POST', $this->changes($membership), [...$body, 'expectedTotal' => ['amount' => 100, 'currency' => self::CURRENCY]], $admin)
            ->assertStatus(409)->assertJsonPath('error.code', 'priceChanged')->assertJsonPath('error.total.amount', 0);
        $this->callOperationFromRead('POST', $this->changes($membership), ['planId' => $smaller->public_id, 'takesEffect' => 'now', 'effectiveOn' => $today, 'refundAmount' => ['amount' => 0, 'currency' => self::CURRENCY], 'expectedTotal' => ['amount' => 1, 'currency' => self::CURRENCY]], $admin)
            ->assertStatus(409)->assertJsonPath('error.code', 'priceChanged')->assertJsonPath('error.total.amount', 0);
        $this->assertSame(0, $this->stored(MembershipPlanChange::class)->where('membership_id', $membership->id)->count(), 'Nothing is changed.');

        $this->callOperationFromRead('POST', $this->changes($membership), [...$body, 'expectedTotal' => ['amount' => 0, 'currency' => self::CURRENCY]], $admin)->assertStatus(202)->assertJsonPath('state', 'scheduled');
    }

    #[Group('slow')]
    public function test_an_admin_s_move_down_now_is_applied_at_once_and_what_it_gives_back_is_left_as_credit_as_the_preview_said(): void
    {
        ['payer' => $payer, 'membership' => $membership, 'from' => $regular, 'start' => $start, 'last' => $last, 'today' => $today] = $this->upgrade();
        [, $as] = $this->signedIn(person: $payer);
        [, $admin] = $this->signedIn(self::ADMIN);
        $smaller = $this->planOf(PlanTerm::Monthly, 1500);
        [$credit, $charge, $due] = $this->expected($start, $last, $today, 2500, 1500);
        $reader = $this->app->make(LedgerReader::class);
        $before = $reader->balance($payer)->inCredit->amount;

        $preview = $this->callOperationFromRead('POST', $this->previews($membership), ['planId' => $smaller->public_id], $admin)->assertStatus(200);
        $preview->assertJsonPath('now.refundTo', 'credit')->assertJsonPath('now.refundAmount.amount', 0);
        $made = $this->callOperationFromRead('POST', $this->changes($membership), $this->shown($membership, ['planId' => $smaller->public_id, 'takesEffect' => 'now', 'effectiveOn' => $today, 'refundAmount' => ['amount' => 0, 'currency' => self::CURRENCY]]), $admin);

        $made->assertStatus(202)->assertJsonPath('state', 'applied')->assertJsonPath('effectiveOn', $today)->assertJsonPath('chargeId', null)->assertJsonPath('refundOrderId', null);
        $this->assertLessThan(0, $due);
        $invoice = $this->stored(Invoice::class)->where('public_id', $made->json('invoiceId'))->sole();
        $lines = $this->stored(InvoiceLine::class)->where('invoice_id', $invoice->id)->orderBy('position')->get();
        $this->assertSame([[InvoiceLineType::PlanChangeCredit, -$credit], [InvoiceLineType::PlanChangeCharge, $charge]], $lines->map(static fn (InvoiceLine $line): array => [$line->type, $line->amount])->all());
        $this->assertSame($preview->json('price.total.amount'), $reader->view($invoice)->total(), 'The preview equals the invoice to the minor unit.');
        $this->assertSame(-$due, $reader->balance($payer)->inCredit->amount - $before, 'What it gives back is left as credit, to the minor unit.');
        $this->assertSame($preview->json('now.amount.amount'), $reader->balance($payer)->inCredit->amount - $before);
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $payer->id)->where('origin', PaymentsChargeOrigin::MembershipChange->value)->count(), 'Nothing is charged.');
        $this->read($membership, $as)->assertJsonPath('plan.id', $smaller->public_id)->assertJsonPath('pendingPlanChange', null)->assertJsonPath('paidThrough', $last);
        $this->assertCount(1, $this->planChanged($membership));
        $this->assertSame($regular->id, $this->app->make(MembershipPlans::class)->on($membership, MembershipTermDays::after($today, -1))->id);

        $this->onDay(MembershipTermDays::after($last, 1));
        $this->runHour();
        [$renewal] = $this->renewals($payer);
        $this->assertSame(1500, $this->stored(InvoiceLine::class)->where('invoice_id', $renewal->id)->sole()->amount, 'The renewal is at the new price, on the billing day as it was.');
    }

    public function test_ending_a_membership_removes_its_scheduled_change(): void
    {
        [, $admin] = $this->signedIn([Permission::MembersFreeMonthGrantCreate, Permission::MembersFreeMonthGrantDelete, Permission::MembersMembershipCreate, Permission::MembersMembershipEnd, ...self::ADMIN]);
        $membership = $this->paidHere($this->fixture->inGoodStanding());
        $made = $this->callOperationFromRead('POST', $this->changes($membership), $this->shown($membership, ['planId' => $this->planOf(PlanTerm::Monthly, 1500)->public_id, 'takesEffect' => 'termEnd', 'effectiveOn' => $this->fixture->day(21)]), $admin)->assertStatus(202);

        $this->callOperationFromRead('POST', '/api/v1/memberships/'.$membership->public_id.'/end', ['reason' => 'Moved away.'], $admin)->assertStatus(200);

        $this->assertSame(PlanChangeState::Removed, $this->stored(MembershipPlanChange::class)->where('public_id', $made->json('id'))->sole()->state);
    }

    #[Group('slow')]
    public function test_monthly_to_yearly_is_a_move_up_charged_at_once_for_a_year_from_today_which_becomes_the_billing_day(): void
    {
        $start = $this->billingToday();
        $billingDay = new BillingDay($start);
        $payer = $this->payer();
        $monthly = $this->planOf(PlanTerm::Monthly, 2500);
        $yearly = $this->planOf(PlanTerm::Yearly, 27000);
        $last = MembershipTermDays::lastOf($billingDay, $start);
        $membership = $this->paidMembership($payer, $monthly, $start, $last);
        $today = MembershipTermDays::after($start, 3);
        $this->onDay($today);
        [, $as] = $this->signedIn(person: $payer);
        $newDay = new BillingDay($today);
        $yearEnd = MembershipTermDays::lastOfYear($newDay, $today);
        $termDays = self::days($start, $last);
        $credit = intdiv(2500 * self::days($today, $last) + $termDays - 1, $termDays);

        $preview = $this->callOperationFromRead('POST', $this->previews($membership), ['planId' => $yearly->public_id], $as);

        $preview->assertStatus(200)->assertJsonPath('direction', 'up')->assertJsonPath('takesEffect', 'now')->assertJsonPath('effectiveOn', $today)
            ->assertJsonPath('price.lines.0.total.amount', -$credit)->assertJsonPath('price.lines.1.total.amount', 27000)->assertJsonPath('price.total.amount', 27000 - $credit)
            ->assertJsonPath('renewalOn', MembershipTermDays::after($yearEnd, 1))->assertJsonPath('renewalPrice.amount', 27000);
        $made = $this->callOperationFromRead('POST', $this->changes($membership), $this->shown($membership, ['planId' => $yearly->public_id, 'effectiveOn' => $today]), $as)->assertStatus(202)->assertJsonPath('state', 'pending');
        $chargeRow = $this->stored(Charge::class)->where('public_id', $made->json('chargeId'))->sole();
        $this->assertSame(27000 - $credit, $chargeRow->amount, 'The charge is the preview\'s total.');
        $chargeLine = $this->stored(InvoiceLine::class)->where('invoice_id', $this->stored(Invoice::class)->where('public_id', $made->json('invoiceId'))->sole()->id)->where('type', InvoiceLineType::PlanChangeCharge->value)->sole();
        $this->assertSame([$today, $yearEnd], [$chargeLine->term_starts_on, $chargeLine->term_ends_on], 'The charge line is the year from today.');

        $this->work();

        $this->read($membership, $as)->assertJsonPath('plan.id', $yearly->public_id)->assertJsonPath('pendingPlanChange', null)->assertJsonPath('paidThrough', $yearEnd);
        $this->assertSame($today, $this->app->make(BillingDays::class)->forMembership($membership)?->countedFrom, 'Today is the billing day.');
        $this->onDay(MembershipTermDays::after($last, 1));
        $this->runHour();
        $this->assertSame([], $this->renewals($payer), 'Nothing is billed on the old billing day.');

        $renewalDay = MembershipTermDays::after($yearEnd, 1);
        $this->onDay($renewalDay);
        $this->runHour();
        [$renewal] = $this->renewals($payer);
        $line = $this->stored(InvoiceLine::class)->where('invoice_id', $renewal->id)->sole();
        $this->assertSame([27000, $renewalDay, MembershipTermDays::lastOfYear($newDay, $renewalDay)], [$line->amount, $line->term_starts_on, $line->term_ends_on], 'A yearly term from the new billing day.');
    }

    public function test_an_admin_s_move_from_yearly_to_monthly_now_starts_a_month_today_and_leaves_the_rest_as_credit(): void
    {
        $start = $this->billingToday();
        $billingDay = new BillingDay($start);
        $payer = $this->payer();
        $yearly = $this->planOf(PlanTerm::Yearly, 27000);
        $monthly = $this->planOf(PlanTerm::Monthly, 2500);
        $yearEnd = MembershipTermDays::lastOfYear($billingDay, $start);
        $membership = $this->paidMembership($payer, $yearly, $start, $yearEnd);
        $today = MembershipTermDays::after($start, 40);
        $this->onDay($today);
        [, $as] = $this->signedIn(person: $payer);
        [, $admin] = $this->signedIn(self::ADMIN);
        $termDays = self::days($start, $yearEnd);
        $credit = intdiv(27000 * self::days($today, $yearEnd) + $termDays - 1, $termDays);
        $monthEnd = MembershipTermDays::lastOf(new BillingDay($today), $today);
        $reader = $this->app->make(LedgerReader::class);
        $before = $reader->balance($payer)->inCredit->amount;

        $this->callOperationFromRead('POST', $this->previews($membership), ['planId' => $monthly->public_id], $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $preview = $this->callOperationFromRead('POST', $this->previews($membership), ['planId' => $monthly->public_id], $admin);
        $preview->assertStatus(200)->assertJsonPath('direction', 'down')->assertJsonPath('atTermEnd', MembershipTermDays::after($yearEnd, 1))
            ->assertJsonPath('now.amount.amount', $credit - 2500)->assertJsonPath('price.lines.1.total.amount', 2500);
        $made = $this->callOperationFromRead('POST', $this->changes($membership), $this->shown($membership, ['planId' => $monthly->public_id, 'takesEffect' => 'now', 'effectiveOn' => $today, 'refundAmount' => ['amount' => 0, 'currency' => self::CURRENCY]]), $admin);

        $made->assertStatus(202)->assertJsonPath('state', 'applied');
        $this->assertSame($credit - 2500, $reader->balance($payer)->inCredit->amount - $before, 'What it gives back is left as credit.');
        $this->read($membership, $as)->assertJsonPath('plan.id', $monthly->public_id)->assertJsonPath('paidThrough', $monthEnd);
        $this->assertSame($today, $this->app->make(BillingDays::class)->forMembership($membership)?->countedFrom, 'Today is the billing day.');

        $renewalDay = MembershipTermDays::after($monthEnd, 1);
        $this->onDay($renewalDay);
        $this->runHour();
        [$renewal] = $this->renewals($payer);
        $line = $this->stored(InvoiceLine::class)->where('invoice_id', $renewal->id)->sole();
        $this->assertSame([2500, $renewalDay], [$line->amount, $line->term_starts_on], 'A month at the monthly price, from the new billing day.');
    }

    public function test_an_admin_s_move_from_yearly_to_monthly_at_the_end_of_the_paid_term_keeps_the_billing_day(): void
    {
        $start = $this->billingToday();
        $billingDay = new BillingDay($start);
        $payer = $this->payer();
        $yearly = $this->planOf(PlanTerm::Yearly, 27000);
        $monthly = $this->planOf(PlanTerm::Monthly, 2500);
        $yearEnd = MembershipTermDays::lastOfYear($billingDay, $start);
        $membership = $this->paidMembership($payer, $yearly, $start, $yearEnd);
        $this->onDay(MembershipTermDays::after($start, 40));
        [, $admin] = $this->signedIn(self::ADMIN);
        $renewalDay = MembershipTermDays::after($yearEnd, 1);

        $this->callOperationFromRead('POST', $this->changes($membership), $this->shown($membership, ['planId' => $monthly->public_id, 'takesEffect' => 'termEnd', 'effectiveOn' => $renewalDay]), $admin)->assertStatus(202)->assertJsonPath('state', 'scheduled');

        $this->onDay($renewalDay);
        $this->runHour();
        [$renewal] = $this->renewals($payer);
        $line = $this->stored(InvoiceLine::class)->where('invoice_id', $renewal->id)->sole();
        $this->assertSame([2500, $renewalDay, MembershipTermDays::lastOf($billingDay, $renewalDay)], [$line->amount, $line->term_starts_on, $line->term_ends_on], 'A month from the billing day, which did not move.');
        $this->assertSame($start, $this->app->make(BillingDays::class)->forMembership($membership)?->countedFrom);
    }

    public function test_what_is_refused_the_plan_it_is_on_a_plan_not_sold_online_a_plan_too_small_and_a_membership_that_does_not_renew(): void
    {
        $membership = $this->fixture->inGoodStanding();
        $holder = $this->stored(Person::class)->whereKey($membership->person_id)->sole();
        [, $as] = $this->signedIn(person: $holder);
        $onIt = $this->app->make(MembershipPlans::class)->now($membership);
        $hidden = $this->hiddenPlan();

        $this->callOperationFromRead('POST', $this->previews($membership), ['planId' => $onIt->public_id], $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => ['planId']]]);
        $this->callOperationFromRead('POST', $this->previews($membership), ['planId' => $hidden->public_id], $as)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperationFromRead('POST', $this->previews($membership), ['planId' => $this->unknownId()->value], $as)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperationFromRead('POST', $this->previews($membership), ['planId' => $hidden->public_id, 'note' => 'More, please.'], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['note']]]);
        $this->callOperationFromRead('POST', $this->previews($membership), [], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['planId']]]);

        $family = $this->fixture->family();
        [, $asPayer] = $this->signedIn(person: $family['payer']);
        $this->callOperationFromRead('POST', $this->previews($family['membership']), ['planId' => $this->fixture->plan()->public_id], $asPayer)->assertStatus(409)->assertJsonPath('error.code', 'stillDependedOn');

        $this->callOperationFromRead('POST', '/api/v1/memberships/'.$membership->public_id.'/cancel', null, $as)->assertStatus(200);
        $this->callOperationFromRead('POST', $this->previews($membership), ['planId' => $this->fixture->plan()->public_id], $as)->assertStatus(409)->assertJsonPath('error.code', 'notRenewing');
        $grace = $this->fixture->inGrace();
        [, $asGrace] = $this->signedIn(person: $this->stored(Person::class)->whereKey($grace->person_id)->sole());
        $this->callOperationFromRead('POST', $this->previews($grace), ['planId' => $this->fixture->plan()->public_id], $asGrace)->assertStatus(422)->assertJsonPath('error.code', 'notInGoodStanding');
        $this->assertSame(0, $this->stored(MembershipPlanChange::class)->whereIn('membership_id', [$membership->id, $grace->id, $family['membership']->id])->count());
    }

    public function test_an_admin_changes_for_the_payer_with_a_recent_reauthentication_may_choose_any_plan_and_charges_only_with_the_permission_to(): void
    {
        ['payer' => $payer, 'membership' => $membership, 'to' => $family, 'today' => $today] = $this->upgrade();
        [$admin, $as] = $this->signedIn([...self::ADMIN, Permission::MembersFreeMonthGrantCreate, Permission::MembersFreeMonthGrantDelete, Permission::MembersMembershipCreate, Permission::MembersMembershipEnd]);
        $hidden = $this->hiddenPlan(1500);

        $this->callOperationFromRead('POST', $this->previews($membership), ['planId' => $hidden->public_id], $as)->assertStatus(200)->assertJsonPath('direction', 'down');
        $this->reauthentications->given = false;
        $this->callOperationFromRead('POST', $this->changes($membership), $this->shown($membership, ['planId' => $family->public_id, 'effectiveOn' => $today]), $as)->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->reauthentications->given = true;
        $this->callOperationFromRead('POST', $this->changes($membership), $this->shown($membership, ['planId' => $family->public_id, 'effectiveOn' => $today]), $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'money.invoice.pay');
        $this->assertSame(0, $this->stored(MembershipPlanChange::class)->where('membership_id', $membership->id)->count());

        $this->give($admin, [...self::ADMIN, Permission::MembersFreeMonthGrantCreate, Permission::MembersFreeMonthGrantDelete, Permission::MembersMembershipCreate, Permission::MembersMembershipEnd, Permission::MoneyInvoicePay, Permission::MoneyCheckoutCreate]);
        $made = $this->callOperationFromRead('POST', $this->changes($membership), $this->shown($membership, ['planId' => $family->public_id, 'effectiveOn' => $today]), $as)->assertStatus(202);

        $change = $this->stored(MembershipPlanChange::class)->where('public_id', $made->json('id'))->sole();
        $this->assertSame([$admin->id, null], [$change->requested_by_person_id, $change->requested_by_integration_key_id]);
        $this->assertSame($admin->id, $this->stored(Charge::class)->whereKey($change->charge_id)->sole()->ordered_by_person_id);
        $this->assertContains(['recent', 'changeMembershipPlan'], array_map(static fn (array $asked): array => [$asked[0]->value, $asked[1]], $this->reauthentications->asked));
        $this->assertNotSame($payer->id, $admin->id);
    }

    #[Group('slow')]
    public function test_a_key_alone_changes_a_plan_with_one_charge_both_under_the_key_and_is_refused_without_the_permission_to_charge(): void
    {
        ['payer' => $payer, 'membership' => $membership, 'to' => $family, 'today' => $today] = $this->upgrade();
        $unable = KeysAlone::make($this->app, $this->people, [...self::ADMIN, Permission::MembersFreeMonthGrantCreate, Permission::MembersFreeMonthGrantDelete, Permission::MembersMembershipCreate, Permission::MembersMembershipEnd]);
        $made = KeysAlone::make($this->app, $this->people, [...self::ADMIN, Permission::MembersFreeMonthGrantCreate, Permission::MembersFreeMonthGrantDelete, Permission::MembersMembershipCreate, Permission::MembersMembershipEnd, Permission::MoneyInvoicePay, Permission::MoneyCheckoutCreate]);
        $headers = KeysAlone::headers($made);

        $this->callOperationFromRead('POST', $this->changes($membership), $this->shown($membership, ['planId' => $family->public_id, 'effectiveOn' => $today]), KeysAlone::headers($unable))->assertStatus(403)
            ->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'money.invoice.pay');
        $this->assertSame(0, $this->stored(MembershipPlanChange::class)->where('membership_id', $membership->id)->count(), 'Nothing is changed.');
        $body = $this->shown($membership, ['planId' => $family->public_id, 'effectiveOn' => $today]);
        $first = $this->callOperationFromRead('POST', $this->changes($membership), $body, $headers)->assertStatus(202)->assertHeader('Cache-Control', 'no-store');
        $this->callOperationFromRead('POST', $this->changes($membership), $body, $headers)->assertStatus(202)->assertJsonPath('id', $first->json('id'));

        $change = $this->stored(MembershipPlanChange::class)->where('membership_id', $membership->id)->sole();
        $this->assertSame([null, $made->key->id], [$change->requested_by_person_id, $change->requested_by_integration_key_id]);
        $charge = $this->stored(Charge::class)->where('person_id', $payer->id)->where('origin', PaymentsChargeOrigin::MembershipChange->value)->sole();
        $this->assertSame([null, $made->key->id, false], [$charge->ordered_by_person_id, $charge->ordered_by_integration_key_id, $charge->payer_present]);
        foreach ([$change->public_id, $charge->public_id] as $recordId) {
            $entry = DB::table('audit_entries')->where('record_public_id', $recordId)->orderBy('sequence')->first();
            $this->assertNotNull($entry);
            $this->assertSame(['integrationKey', $made->key->public_id, null], [$entry->actor_type, $entry->actor_integration_key_id, $entry->actor_person_id]);
        }
        KeyColumnChecks::assertHeld($this, $this->app, 'membership_plan_changes', $change->id, 'requested', $payer->id);
        KeyColumnChecks::assertHeld($this, $this->app, 'charges', $charge->id, 'ordered', $payer->id);
    }

    public function test_while_the_keys_column_is_pending_a_key_is_refused_and_a_payer_changes_their_plan(): void
    {
        ['payer' => $payer, 'membership' => $membership, 'to' => $family, 'today' => $today] = $this->upgrade();
        $made = KeysAlone::make($this->app, $this->people, [...self::ADMIN, Permission::MembersFreeMonthGrantCreate, Permission::MembersFreeMonthGrantDelete, Permission::MembersMembershipCreate, Permission::MembersMembershipEnd, Permission::MoneyInvoicePay, Permission::MoneyCheckoutCreate]);
        [, $own] = $this->signedIn(person: $payer);
        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('ALTER TABLE membership_plan_changes DROP COLUMN requested_by_integration_key_id');
            });
            $this->app->instance(KeyColumns::class, new KeyColumns($this->app->make(ConnectionResolverInterface::class)));

            $this->callOperationFromRead('POST', $this->changes($membership), $this->shown($membership, ['planId' => $family->public_id, 'effectiveOn' => $today]), KeysAlone::headers($made))->assertStatus(503)
                ->assertJsonPath('error.code', 'unavailable')->assertJsonPath('error.message', "You can't change plans with an integration key until the update finishes.");
            $this->assertSame(0, $this->stored(MembershipPlanChange::class)->where('membership_id', $membership->id)->count());
            $this->callOperationFromRead('POST', $this->changes($membership), $this->shown($membership, ['planId' => $family->public_id, 'effectiveOn' => $today]), $own)->assertStatus(202);
            $this->assertSame($payer->id, $this->stored(MembershipPlanChange::class)->where('membership_id', $membership->id)->sole()->requested_by_person_id);
        } finally {
            DB::rollBack();
        }
    }

    public function test_a_repeat_with_the_same_key_is_one_change_and_a_change_without_a_key_is_refused(): void
    {
        ['payer' => $payer, 'membership' => $membership, 'to' => $family, 'today' => $today] = $this->upgrade();
        [, $as] = $this->signedIn(person: $payer);
        $headers = [...$as, 'Idempotency-Key' => 'change-'.$this->unknownId()->value];

        $body = $this->shown($membership, ['planId' => $family->public_id, 'effectiveOn' => $today]);
        $first = $this->callOperationFromRead('POST', $this->changes($membership), $body, $headers)->assertStatus(202);
        $second = $this->callOperationFromRead('POST', $this->changes($membership), $body, $headers)->assertStatus(202);

        $this->assertSame($first->json('id'), $second->json('id'));
        $this->assertSame(1, $this->stored(MembershipPlanChange::class)->where('membership_id', $membership->id)->count());
        $this->assertSame(1, $this->stored(Charge::class)->where('person_id', $payer->id)->where('origin', PaymentsChargeOrigin::MembershipChange->value)->count());

        $this->freshKeyForEachWrite = false;
        $this->callOperationFromRead('POST', $this->changes($membership), $this->shown($membership, ['planId' => $family->public_id, 'effectiveOn' => $today]), $as)->assertJsonPath('error.code', 'idempotencyKeyNeeded');
    }

    public function test_another_person_s_membership_and_another_adult_on_the_plan_are_refused(): void
    {
        $family = $this->fixture->family();
        $membership = $this->paidHere($family['membership']);
        $bigger = $this->biggerFamilyPlan();
        [, $asAdult] = $this->signedIn(person: $family['adult']);
        [, $asStranger] = $this->signedIn();
        [, $asPayer] = $this->signedIn(person: $family['payer']);
        $body = ['planId' => $bigger->public_id];
        $unknown = '/api/v1/memberships/'.$this->unknownId()->value.'/planChanges/preview';

        $nobody = $this->callOperationFromRead('POST', $unknown, $body, $asStranger)->assertStatus(403);
        foreach ([$asStranger, $asAdult] as $caller) {
            $this->assertSame($nobody->getContent(), $this->callOperationFromRead('POST', $this->previews($membership), $body, $caller)->assertStatus(403)->getContent());
            $this->callOperationFromRead('POST', $this->changes($membership), $this->shown($membership, [...$body, 'effectiveOn' => $this->fixture->day(0)]), $caller)->assertStatus(403);
        }
        [, $admin] = $this->signedIn(self::ADMIN);
        $made = $this->callOperationFromRead('POST', $this->changes($membership), $this->shown($membership, ['planId' => $this->smallerFamilyPlan()->public_id, 'takesEffect' => 'termEnd', 'effectiveOn' => $this->fixture->day(21)]), $admin)->assertStatus(202);
        $removal = $this->changes($membership).'/'.$made->json('id');
        $this->callOperationFromRead('DELETE', $removal, null, $asAdult)->assertStatus(403);
        $this->callOperationFromRead('DELETE', $removal, null, $asStranger)->assertStatus(403);
        $other = $this->fixture->inGoodStanding();
        $this->callOperationFromRead('DELETE', $this->changes($other).'/'.$made->json('id'), null, $admin)->assertStatus(404);
        $this->assertSame(PlanChangeState::Scheduled, $this->stored(MembershipPlanChange::class)->where('public_id', $made->json('id'))->sole()->state);
        $this->read($membership, $asAdult)->assertJsonPath('pendingPlanChange.id', $made->json('id'));
    }

    public function test_a_merge_moves_who_asked_for_a_change_to_the_person_kept(): void
    {
        $membership = $this->paidHere($this->fixture->inGoodStanding());
        $holder = $this->stored(Person::class)->whereKey($membership->person_id)->sole();
        [, $as] = $this->signedIn(person: $holder);
        $made = $this->callOperationFromRead('POST', $this->changes($membership), $this->shown($membership, ['planId' => $this->fixture->plan()->public_id, 'effectiveOn' => $this->fixture->day(0)]), $as)->assertStatus(202)->assertJsonPath('state', 'applied');
        $kept = $this->people->person();

        DB::transaction(function () use ($holder, $kept): void {
            $this->app->make(MembershipReferenceHolder::class)->moveReferences(new PersonMerge($holder, $kept, null));
        });

        $this->assertSame($kept->id, $this->stored(MembershipPlanChange::class)->where('public_id', $made->json('id'))->sole()->requested_by_person_id);
    }

    public function test_a_change_made_at_once_for_nothing_owed_is_applied_with_no_charge(): void
    {
        ['payer' => $payer, 'membership' => $membership, 'today' => $today] = $this->upgrade();
        [, $as] = $this->signedIn(person: $payer);
        $plans = $this->app->make(MembershipPlans::class);
        $nothing = $this->planOf(PlanTerm::Monthly, 2500 + 1);
        $this->callOperationFromRead('POST', $this->previews($membership), ['planId' => $nothing->public_id], $as)->assertStatus(200)->assertJsonPath('direction', 'same')->assertJsonPath('takesEffect', 'now');
        $made = $this->callOperationFromRead('POST', $this->changes($membership), $this->shown($membership, ['planId' => $nothing->public_id, 'effectiveOn' => $today]), $as)->assertStatus(202);

        $this->assertSame('applied', $made->json('state'), 'A difference that rounds to nothing is applied at once.');
        $this->assertNull($made->json('chargeId'));
        $this->assertSame($nothing->id, $plans->now($membership)->id);
    }

    /**
     * A fixture's membership with its present span paid here: a line for its days at its plan's price, paid in
     * cash, so a change of plan gives back out of that line (PAY-42) where a span with no line gives back
     * nothing.
     *
     * @param  Membership  $membership  The fixture's membership, paid from ten days ago through twenty days on.
     */
    private function paidHere(Membership $membership): Membership
    {
        $plan = $this->app->make(MembershipPlans::class)->now($membership);
        $payer = $this->stored(Person::class)->whereKey($membership->payer_person_id)->sole();
        $invoice = $this->ledger()->raise(new NewInvoice($payer, LedgerInvoiceType::Joining, [
            new PricedLine(new DueItem(InvoiceLineType::MembershipTerm, $membership->public_id, 'Present term', new Money($plan->price_amount, self::CURRENCY), new LineTerm($this->fixture->day(-10), $this->fixture->day(20)))),
        ], $this->fixture->day(-10)));
        $this->assertInstanceOf(Invoice::class, $invoice);
        $this->ledgerRows->pay($invoice);

        return $membership;
    }

    /**
     * A member on a plan of 25.00 a month whose first term, from a billing day, was paid, ten days into it,
     * with a plan of 40.00 a month to move to and a saved card whose charges end as a word chooses.
     *
     * @param  string  $word  How the card's charges end.
     * @param  ?int  $paid  What the first term's line was priced at; the plan's price when null.
     * @return array{payer: Person, membership: Membership, from: Plan, to: Plan, start: string, last: string, today: string, term: Invoice}
     */
    private function upgrade(string $word = 'succeeded', ?int $paid = null): array
    {
        $start = $this->billingToday();
        $billingDay = new BillingDay($start);
        $payer = $this->payer($word);
        $from = $this->planOf(PlanTerm::Monthly, 2500);
        $to = $this->planOf(PlanTerm::Monthly, 4000);
        $last = MembershipTermDays::lastOf($billingDay, $start);
        $membership = $this->app->make(Memberships::class)->open(new NewMembership($payer, $from));
        $this->assertInstanceOf(Membership::class, $membership);
        $term = $paid === 0 ? $this->freeTerm($payer, $membership, $start, $last) : $this->firstTerm($payer, $membership, $start, $last, $paid ?? 2500);
        $today = MembershipTermDays::after($start, 10);
        $this->onDay($today);

        return ['payer' => $payer, 'membership' => $membership, 'from' => $from, 'to' => $to, 'start' => $start, 'last' => $last, 'today' => $today, 'term' => $term];
    }

    /**
     * The credit, the charge line and what is due now for a change from one price to another on a day,
     * worked out by the rule here and not by the code under test.
     *
     * @param  string  $start  The term's first day.
     * @param  string  $last  Its last day.
     * @param  string  $today  The day of the change.
     * @param  int  $old  What the old plan's term stands at.
     * @param  int  $new  The new plan's price.
     * @return array{0: int, 1: int, 2: int}
     */
    private function expected(string $start, string $last, string $today, int $old, int $new): array
    {
        $termDays = self::days($start, $last);
        $left = self::days($today, $last);
        $credit = intdiv($old * $left + $termDays - 1, $termDays);
        $difference = $left * ($new - $old);
        // Rounded down, so in the member's favor either way: less paid, or more given back.
        $due = intdiv($difference, $termDays) - ($difference < 0 && $difference % $termDays !== 0 ? 1 : 0);

        return [$credit, $credit + $due, $due];
    }

    /**
     * A first term a code paid whole: its line priced at nothing, which is paid in full as it is raised.
     *
     * @param  Person  $payer  The payer.
     * @param  Membership  $membership  The membership.
     * @param  string  $from  The first day.
     * @param  string  $through  The last day.
     */
    private function freeTerm(Person $payer, Membership $membership, string $from, string $through): Invoice
    {
        $invoice = $this->ledger()->raise(new NewInvoice($payer, LedgerInvoiceType::Joining, [
            new PricedLine(new DueItem(InvoiceLineType::MembershipTerm, $membership->public_id, 'First term', new Money(0, self::CURRENCY), new LineTerm($from, $through))),
        ], $from));
        $this->assertInstanceOf(Invoice::class, $invoice);

        return $invoice;
    }

    /**
     * The hooks of a change of plan announced about a membership, each with its fields.
     *
     * @param  Membership  $membership  The membership.
     * @return list<array<string, mixed>>
     */
    private function planChanged(Membership $membership): array
    {
        $rows = DB::table('hook_outbox')->where('name', HookName::MembershipPlanChanged->value)->whereRaw("ids->>'membershipId' = ?", [$membership->public_id])->orderBy('id')->get();
        $hooks = [];
        foreach ($rows as $row) {
            $ids = json_decode((string) $row->ids, true, 512, JSON_THROW_ON_ERROR);
            $facts = json_decode((string) $row->facts, true, 512, JSON_THROW_ON_ERROR);
            $hooks[] = array_intersect_key([...(is_array($ids) ? $ids : []), ...(is_array($facts) ? $facts : [])], array_flip(['planChangeId', 'membershipId', 'personId', 'fromPlanId', 'toPlanId', 'effectiveOn']));
        }

        return $hooks;
    }

    /**
     * How many days run from one day to another, both counted.
     *
     * @param  string  $from  The first day, `Y-m-d`.
     * @param  string  $to  The last day, `Y-m-d`.
     */
    private static function days(string $from, string $to): int
    {
        return (int) CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) + 1;
    }

    /**
     * A plan of one person that is not sold online.
     *
     * @param  int  $price  Its price.
     */
    private function hiddenPlan(int $price = 3000): Plan
    {
        $plan = $this->app->make(PlanService::class)->create(new NewPlan(
            name: 'Hidden Plan '.$this->ids->next()->value,
            price: new Money($price, self::CURRENCY),
            term: PlanTerm::Monthly,
            peopleCovered: 1,
            gracePeriodSeconds: 7 * Plan::SECONDS_A_DAY,
            needsApproval: false,
            publicCanBuy: false,
        ));
        $this->assertInstanceOf(Plan::class, $plan);

        return $plan;
    }

    /**
     * A plan of four people dearer than the family fixture's.
     */
    private function biggerFamilyPlan(): Plan
    {
        return $this->familyPlan(12000);
    }

    /**
     * A plan of four people cheaper than the family fixture's.
     */
    private function smallerFamilyPlan(): Plan
    {
        return $this->familyPlan(8000);
    }

    /**
     * A monthly plan of four people sold online.
     *
     * @param  int  $price  Its price.
     */
    private function familyPlan(int $price): Plan
    {
        $plan = $this->app->make(PlanService::class)->create(new NewPlan(
            name: 'Family Plan '.$this->ids->next()->value,
            price: new Money($price, self::CURRENCY),
            term: PlanTerm::Monthly,
            peopleCovered: 4,
            gracePeriodSeconds: 7 * Plan::SECONDS_A_DAY,
            needsApproval: false,
            publicCanBuy: true,
        ));
        $this->assertInstanceOf(Plan::class, $plan);

        return $plan;
    }

    /**
     * Read a membership as a caller.
     *
     * @param  Membership  $membership  The membership.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    private function read(Membership $membership, array $as): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/memberships/'.$membership->public_id, headers: $as)->assertStatus(200);
    }

    /**
     * Run the daily job that applies scheduled changes, as the scheduler does.
     */
    private function applyDue(): void
    {
        $this->actors->actingAs(FakeActorContext::job(ApplyScheduledPlanChanges::key()), fn (): mixed => $this->app->call([new ApplyScheduledPlanChanges, 'handle']));
    }

    /**
     * The changes the notice of a failed change is queued about, in the order pushed.
     *
     * @return list<string>
     */
    private function planChangeNoticesQueued(): array
    {
        $ids = [];
        foreach ($this->planChangeNoticeJobs() as $job) {
            $ids[] = $job->planChangeId;
        }

        return $ids;
    }

    /**
     * Work the notices of failed changes that are queued, as the worker would, outside any transaction.
     */
    private function sendPlanChangeNotices(): void
    {
        foreach ($this->planChangeNoticeJobs() as $job) {
            $job->handle($this->app->make(PlanChangeNotices::class));
        }
    }

    /**
     * The jobs that send the notice of a failed change, in the order pushed.
     *
     * @return list<SendPlanChangeNotice>
     */
    private function planChangeNoticeJobs(): array
    {
        $jobs = [];
        foreach (DB::table('jobs')->orderBy('id')->get() as $row) {
            $command = json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR)['data']['command'] ?? '';
            $job = is_string($command) ? unserialize($command, ['allowed_classes' => [SendPlanChangeNotice::class]]) : null;
            if ($job instanceof SendPlanChangeNotice) {
                $jobs[] = $job;
            }
        }

        return $jobs;
    }

    /**
     * How many rows the ledger's tables hold.
     *
     * @return array<string, int>
     */
    private function ledgerCounts(): array
    {
        $rows = [];
        foreach (['invoices', 'invoice_lines', 'invoice_adjustments', 'payments', 'payment_allocations', 'credits', 'charges'] as $table) {
            $rows[$table] = DB::table($table)->count();
        }

        return $rows;
    }

    /**
     * The path of a membership's previews of a change of plan.
     *
     * @param  Membership  $membership  The membership.
     */
    private function previews(Membership $membership): string
    {
        return '/api/v1/memberships/'.$membership->public_id.'/planChanges/preview';
    }

    /**
     * A change's body as the review page sends it, with the total the preview shows now.
     *
     * @param  Membership  $membership  The membership.
     * @param  array<string, mixed>  $body  The plan, and how and when it takes effect.
     * @return array<string, mixed>
     */
    private function shown(Membership $membership, array $body): array
    {
        return ShownPlanChange::body($this->app->make(MembershipPlanChanges::class), $membership, $body);
    }

    /**
     * The path of a membership's changes of plan.
     *
     * @param  Membership  $membership  The membership.
     */
    private function changes(Membership $membership): string
    {
        return '/api/v1/memberships/'.$membership->public_id.'/planChanges';
    }
}
