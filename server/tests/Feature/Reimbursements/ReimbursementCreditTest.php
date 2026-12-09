<?php

declare(strict_types=1);

namespace Tests\Feature\Reimbursements;

use App\Contracts\HookAnnouncer;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\InstructorPay\InstructorEarningType;
use App\Enums\Ledger\LedgerOutsideMethod;
use App\Models\InstructorPay\InstructorEarning;
use App\Models\Ledger\Credit;
use App\Models\Ledger\CreditPayoutOrder;
use App\Models\Ledger\CreditVoid;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use App\Services\Reimbursements\ReimbursementRequests;
use App\Support\ActedBy;
use App\Support\Memberships\Money;

/**
 * A reimbursement given as credit, and one paid out to a person who teaches nothing (docs/design.md PAY-5,
 * PAY-75 to PAY-77, P7), in full, since it moves money: an approval as credit writes one credit to the person on
 * the ledger, naming the request, in the one transaction with the approval, and no line; the treasurer changes the
 * way at approval; credit of nothing is refused; a void takes an unspent credit back whole by a row of its own,
 * and is refused once any of it is paid out; a paid-out ask from Billing is a line owed to the person, naming no
 * class, paid by the payment that pays instructors, and a void is refused once it is paid; and only a holder of
 * the permission that approves declines and voids.
 */
final class ReimbursementCreditTest extends ReimbursementRequestsTestCase
{
    public function test_an_approval_as_credit_gives_the_person_credit_naming_the_request_and_writes_no_line(): void
    {
        $member = $this->people->withSignIn();
        $request = $this->asked(null, $member, 3450, 'credit');
        [$treasurer, $as] = $this->treasurer();

        $approved = $this->approve($request, [], $as)->assertStatus(200);

        $stored = $this->request($request->public_id);
        $credit = $this->stored(Credit::class)->whereKey($stored->credit_id)->sole();
        $approved->assertJsonPath('state', 'approved')->assertJsonPath('method', 'credit')->assertJsonPath('credit', $credit->public_id)->assertJsonPath('earning', null)
            ->assertJsonPath('approvedAmount.amount', 3450)->assertJsonPath('paid', false)->assertJsonPath('voidable', true);
        $this->assertSame([$member->id, 3450, ReimbursementRequests::CREDIT_SOURCE_PREFIX.$request->public_id, false], [$credit->payer_person_id, $credit->amount, $credit->source_record, $credit->awaiting_decision]);
        $this->assertNull($stored->earning_id);
        $this->assertSame(0, $this->stored(InstructorEarning::class)->where('person_id', $member->id)->count(), 'No line is owed for credit.');
        $this->assertSame([$treasurer->id, 'approved'], [$stored->ended_by_person_id, $stored->ended_as?->value]);
        $this->assertSame(3450, $this->app->make(LedgerReader::class)->spendableTotal($member), 'The person may spend it.');
        $this->assertSame(1, $this->hooksAbout(HookName::ReimbursementRequestApproved->value, 'reimbursementRequestId', $request->public_id));
    }

    public function test_the_treasurer_changes_the_way_at_approval_and_credit_of_nothing_is_refused(): void
    {
        $member = $this->people->withSignIn();
        $toCredit = $this->asked(null, $member, 1200);
        $toPaidOut = $this->asked(null, $member, 800, 'credit');
        $toNothing = $this->asked(null, $member, 500, 'credit');
        [, $as] = $this->treasurer();

        $this->approve($toNothing, ['amount' => $this->amount(0), 'reason' => 'Not for the space.'], $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => ['amount.amount']]]);
        $this->approve($toNothing, ['amount' => $this->amount(0), 'reason' => 'Not for the space.', 'method' => 'paidOut'], $as)->assertStatus(200)->assertJsonPath('method', 'paidOut');
        $this->approve($toCredit, ['method' => 'credit'], $as)->assertStatus(200)->assertJsonPath('method', 'credit');
        $this->approve($toPaidOut, ['method' => 'paidOut'], $as)->assertStatus(200)->assertJsonPath('method', 'paidOut')->assertJsonPath('credit', null);

        $this->assertNotNull($this->request($toCredit->public_id)->credit_id);
        $line = $this->stored(InstructorEarning::class)->whereKey($this->request($toPaidOut->public_id)->earning_id)->sole();
        $this->assertSame([InstructorEarningType::Reimbursement, 800, null], [$line->type, $line->amount, $line->event_id], 'A line owed to the person, naming no class.');
    }

    public function test_an_approval_and_its_credit_are_one_transaction(): void
    {
        $member = $this->people->withSignIn();
        $request = $this->asked(null, $member, 2000, 'credit');
        [, $as] = $this->treasurer();
        $real = $this->app->make(HookAnnouncer::class);
        $this->swap(HookAnnouncer::class, new readonly class($real) implements HookAnnouncer
        {
            /**
             * @param  HookAnnouncer  $real  The announcer every other hook goes to.
             */
            public function __construct(private HookAnnouncer $real) {}

            /**
             * Fail the approval's hook, the last write of the approval, and pass every other on.
             *
             * @param  HookName  $hook  The hook.
             * @param  array<string, string|int|bool|null>  $about  What it is about.
             * @param  list<string>  $changedFields  The fields that changed.
             */
            #[\Override]
            public function announce(HookName $hook, array $about, array $changedFields = []): void
            {
                if ($hook === HookName::ReimbursementRequestApproved) {
                    throw new \RuntimeException('Refused in the test, after the credit was written.');
                }
                $this->real->announce($hook, $about, $changedFields);
            }
        });

        $this->approve($request, [], $as)->assertStatus(500);

        $stored = $this->request($request->public_id);
        $this->assertSame([null, null, null], [$stored->ended_as, $stored->credit_id, $stored->approved_amount], 'The approval is undone with the credit.');
        $this->assertSame(0, $this->stored(Credit::class)->where('payer_person_id', $member->id)->count());
    }

    public function test_a_void_takes_an_unspent_credit_back_whole_by_a_row_of_its_own(): void
    {
        $member = $this->people->withSignIn();
        $request = $this->asked(null, $member, 1599, 'credit');
        [$treasurer, $as] = $this->treasurer();
        $this->approve($request, [], $as)->assertStatus(200);
        $credit = $this->stored(Credit::class)->whereKey($this->request($request->public_id)->credit_id)->sole();

        $this->voidRequest($request, $as)->assertStatus(200)->assertJsonPath('state', 'voided')->assertJsonPath('reason', 'Approved twice by mistake.')->assertJsonPath('voidable', false);

        $void = $this->stored(CreditVoid::class)->where('credit_id', $credit->id)->sole();
        $this->assertSame(['Approved twice by mistake.', $treasurer->id, null], [$void->reason, $void->voided_by_person_id, $void->voided_by_integration_key_id]);
        $this->assertSame(1599, $this->stored(Credit::class)->whereKey($credit->id)->sole()->amount, 'Nothing is edited.');
        $this->assertSame(0, $this->app->make(LedgerReader::class)->spendableTotal($member), 'Taken back, it is spent no more.');
        $this->assertSame(0, $this->app->make(LedgerReader::class)->balance($member)->inCredit->amount);
        $this->voidRequest($request, $as)->assertStatus(409)->assertJsonPath('error.code', 'reimbursementRequestEnded');
        $this->assertSame(1, $this->stored(CreditVoid::class)->where('credit_id', $credit->id)->count());
        $this->assertSame(1, $this->hooksAbout(HookName::ReimbursementRequestVoided->value, 'reimbursementRequestId', $request->public_id));
        $this->callOperation('GET', '/api/v1/reimbursementRequests?state=voided&method=credit&personId='.$member->public_id, headers: $as)->assertStatus(200)->assertJsonPath('items.0.id', $request->public_id);
    }

    public function test_a_void_is_refused_once_any_of_the_credit_is_paid_out(): void
    {
        $member = $this->people->withSignIn();
        $request = $this->asked(null, $member, 3000, 'credit');
        [$treasurer, $as] = $this->treasurer();
        $this->approve($request, [], $as)->assertStatus(200);
        $ledger = $this->app->make(Ledger::class);
        $order = $ledger->orderPayout($member, new Money(500, 'USD'), LedgerOutsideMethod::Check, null, ActedBy::person($treasurer));
        $this->assertInstanceOf(CreditPayoutOrder::class, $order);
        $ledger->confirmPayout($order, ActedBy::person($treasurer));

        $this->callOperation('GET', '/api/v1/reimbursementRequests/'.$request->public_id, headers: $as)->assertStatus(200)->assertJsonPath('voidable', false);
        $this->voidRequest($request, $as)->assertStatus(422)->assertJsonPath('error.code', 'notEnoughCredit');

        $this->assertSame(0, $this->stored(CreditVoid::class)->where('credit_id', $this->request($request->public_id)->credit_id)->count());
        $this->callOperation('GET', '/api/v1/reimbursementRequests/'.$request->public_id, headers: $as)->assertJsonPath('state', 'approved');
    }

    public function test_a_person_who_teaches_nothing_is_paid_out_by_the_payment_that_pays_instructors(): void
    {
        $member = $this->people->withSignIn();
        $request = $this->asked(null, $member, 2899);
        [, $as] = $this->treasurer();
        $this->approve($request, [], $as)->assertStatus(200)->assertJsonPath('paid', false)->assertJsonPath('voidable', true);
        $line = $this->stored(InstructorEarning::class)->whereKey($this->request($request->public_id)->earning_id)->sole();

        $due = array_values(array_filter((array) $this->callOperation('GET', '/api/v1/instructorPaymentsDue', headers: $as)->assertStatus(200)->json('items'), static fn (array $item): bool => $item['instructor']['id'] === $member->public_id));
        $this->assertSame([2899, null, $request->public_id], [$due[0]['amount']['amount'], $due[0]['earnings'][0]['event'], $due[0]['earnings'][0]['reimbursementRequest']['id']]);
        $this->record($member, [$line], $as)->assertStatus(201)->assertJsonPath('amount.amount', 2899);

        $this->callOperation('GET', '/api/v1/reimbursementRequests/'.$request->public_id, headers: $as)->assertJsonPath('paid', true)->assertJsonPath('voidable', false);
        $this->voidRequest($request, $as)->assertStatus(409)->assertJsonPath('error.code', 'earningNotPayable');
    }

    public function test_only_a_holder_of_approve_declines_and_voids_and_a_reader_reads(): void
    {
        $member = $this->people->withSignIn();
        $waiting = $this->asked(null, $member);
        $approved = $this->asked(null, $member, 900, 'credit');
        [, $treasurer] = $this->treasurer();
        $this->approve($approved, [], $treasurer)->assertStatus(200);
        [, $reader] = $this->signedIn([Permission::MoneyReimbursementRequestView, Permission::MembersPersonView]);

        $this->callOperation('GET', '/api/v1/reimbursementRequests?onClass=false&personId='.$member->public_id, headers: $reader)->assertStatus(200)->assertJsonCount(2, 'items');
        $this->approve($waiting, [], $reader)->assertStatus(403)->assertJsonPath('error.permission', 'money.reimbursementRequest.approve');
        $this->decline($waiting, $reader)->assertStatus(403)->assertJsonPath('error.permission', 'money.reimbursementRequest.approve');
        $this->voidRequest($approved, $reader)->assertStatus(403)->assertJsonPath('error.permission', 'money.reimbursementRequest.approve');

        $this->assertNull($this->request($waiting->public_id)->ended_as);
        $this->assertSame(0, $this->stored(CreditVoid::class)->where('credit_id', $this->request($approved->public_id)->credit_id)->count());
    }
}
