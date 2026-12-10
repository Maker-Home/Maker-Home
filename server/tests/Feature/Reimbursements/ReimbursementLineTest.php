<?php

declare(strict_types=1);

namespace Tests\Feature\Reimbursements;

use App\Enums\Catalogue\Permission;
use App\Enums\InstructorPay\InstructorEarningType;
use App\Models\Events\Event;
use App\Models\InstructorPay\InstructorEarning;
use App\Models\InstructorPay\InstructorEarningApproval;
use App\Models\People\Person;
use App\Services\Memberships\MembershipDays;
use App\Services\Reports\ReportDefinitions;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * The step from a reimbursement request on a class to a line paid out (docs/design.md PAY-75 to PAY-77, PAY-79,
 * P6, P7), in full, since it moves money: an approval writes one `reimbursement` line, approved as made, for the amount asked
 * or another amount not below nothing with a reason, in the same transaction; a request answered once is
 * refused every other answer; the working out of what an instructor earned, and the treasurer's figure, read pay
 * alone and leave a reimbursement line as it is; a payment covers reimbursement lines beside pay; a void writes
 * the negating line, refused while the line is paid; a key acts as the treasurer does; the treasurer approves
 * their own; and the reports keep reimbursements apart from earnings.
 */
final class ReimbursementLineTest extends ReimbursementRequestsTestCase
{
    public function test_an_approval_writes_one_reimbursement_line_approved_for_the_amount_asked(): void
    {
        [$event, $teacher] = $this->teachingClass();
        $request = $this->asked($event, $teacher, 4250);
        [$treasurer, $as] = $this->treasurer();

        $approved = $this->approve($request, [], $as)->assertStatus(200);

        $stored = $this->request($request->public_id);
        $line = $this->stored(InstructorEarning::class)->whereKey($stored->earning_id)->sole();
        $approved->assertJsonPath('state', 'approved')->assertJsonPath('approvedAmount.amount', 4250)->assertJsonPath('earning', $line->public_id)->assertJsonPath('reason', null);
        $this->assertSame([InstructorEarningType::Reimbursement, 4250, $teacher->id, $event->id, null, null, $treasurer->id, false], [$line->type, $line->amount, $line->person_id, $line->event_id, $line->corrects_earning_id, $line->reason, $line->made_by_person_id, $line->worked_out]);
        $this->assertSame($treasurer->id, $this->stored(InstructorEarningApproval::class)->where('instructor_earning_id', $line->id)->sole()->approved_by_person_id, 'Approved as it is written.');
        $this->assertSame([$treasurer->id, 'approved'], [$stored->ended_by_person_id, $stored->ended_as?->value]);
        $this->assertSame('reimbursement', $this->readLine($line)['type'], 'The line reads its type.');
    }

    public function test_another_amount_than_was_asked_is_approved_with_a_reason_and_below_nothing_or_without_a_reason_is_refused(): void
    {
        [$event, $teacher] = $this->teachingClass();
        $request = $this->asked($event, $teacher, 4250);
        $more = $this->asked($event, $teacher, 4250);
        [, $as] = $this->treasurer();

        $this->approve($request, ['amount' => $this->amount(4251)], $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => ['reason']]]);
        $this->approve($request, ['amount' => $this->amount(-1)], $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->approve($request, ['amount' => $this->amount(2000)], $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => ['reason']]]);
        $this->approve($request, ['amount' => ['amount' => 2000, 'currency' => 'EUR'], 'reason' => 'Half.'], $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->assertNull($this->request($request->public_id)->ended_as, 'Nothing refused changes it.');

        $this->approve($request, ['amount' => $this->amount(2000), 'reason' => 'Half the plywood went to another class.'], $as)->assertStatus(200)
            ->assertJsonPath('approvedAmount.amount', 2000)->assertJsonPath('amount.amount', 4250)->assertJsonPath('reason', 'Half the plywood went to another class.');
        $this->assertSame(2000, $this->stored(InstructorEarning::class)->whereKey($this->request($request->public_id)->earning_id)->sole()->amount);
        $this->approve($more, ['amount' => $this->amount(5240), 'reason' => 'The receipt says 52.40; the ask had a typo.'], $as)->assertStatus(200)
            ->assertJsonPath('approvedAmount.amount', 5240)->assertJsonPath('reason', 'The receipt says 52.40; the ask had a typo.');
        $this->assertSame(5240, $this->stored(InstructorEarning::class)->whereKey($this->request($more->public_id)->earning_id)->sole()->amount, 'More than was asked is approved, as a typo is corrected.');
    }

    public function test_a_request_answered_once_is_refused_every_other_answer(): void
    {
        [$event, $teacher] = $this->teachingClass();
        [, $as] = $this->treasurer();
        $approved = $this->asked($event, $teacher);
        $declined = $this->asked($event, $teacher);
        $this->approve($approved, [], $as)->assertStatus(200);
        $this->decline($declined, $as)->assertStatus(200)->assertJsonPath('state', 'declined')->assertJsonPath('reason', 'The receipt is for a personal purchase.');

        $this->approve($approved, [], $as)->assertStatus(409)->assertJsonPath('error.code', 'reimbursementRequestEnded');
        $this->decline($approved, $as)->assertStatus(409)->assertJsonPath('error.code', 'reimbursementRequestEnded');
        $this->approve($declined, [], $as)->assertStatus(409)->assertJsonPath('error.code', 'reimbursementRequestEnded');
        $this->withdraw($declined, $teacher)->assertStatus(409)->assertJsonPath('error.code', 'reimbursementRequestEnded');
        $this->voidRequest($declined, $as)->assertStatus(409)->assertJsonPath('error.code', 'reimbursementRequestEnded');
        $this->voidRequest($this->asked($event, $teacher), $as)->assertStatus(409)->assertJsonPath('error.code', 'reimbursementRequestEnded');

        $this->assertSame(1, $this->stored(InstructorEarning::class)->where('event_id', $event->id)->where('type', 'reimbursement')->count(), 'One line, of the one approval.');
    }

    public function test_the_working_out_and_the_treasurers_figure_read_pay_alone_and_leave_a_reimbursement_as_it_is(): void
    {
        [$event, $teacher, $refunded] = $this->feeClass();
        $request = $this->asked($event, $teacher, 4250);
        [, $as] = $this->treasurer();
        $this->approve($request, [], $as)->assertStatus(200);
        $reimbursed = $this->stored(InstructorEarning::class)->whereKey($this->request($request->public_id)->earning_id)->sole();
        $this->workEarnings();

        $this->refund($this->paymentOf($refunded), 1000);
        $this->workEarnings();

        $lines = $this->earningsOf($event)[$teacher->id];
        $correction = $lines[count($lines) - 1];
        $this->assertSame([InstructorEarningType::Correction, -1000], [$correction->type, $correction->amount], 'The correction is for the pay difference alone, not the reimbursement.');
        $pay = array_values(array_filter($lines, static fn (InstructorEarning $line): bool => $line->type !== InstructorEarningType::Reimbursement));
        $this->assertSame(1500, array_sum(array_map(static fn (InstructorEarning $line): int => $line->amount, $pay)));

        $this->setTo($lines[0], 2000, $as)->assertStatus(201)->assertJsonPath('amount.amount', 500);
        $this->assertSame(4250, $this->stored(InstructorEarning::class)->whereKey($reimbursed->id)->sole()->amount, 'The reimbursement line stands as written.');
        $this->assertSame([$teacher->id => 2000 + 4250], $this->totalsOf($event), 'The figure is for pay; the reimbursement stands beside it.');
    }

    public function test_a_reimbursement_line_is_never_corrected_by_a_figure_for_pay_and_stays_voidable(): void
    {
        [$event, $teacher] = $this->teachingClass();
        $request = $this->asked($event, $teacher, 1200);
        [, $as] = $this->treasurer();
        $this->approve($request, [], $as)->assertStatus(200);
        $line = $this->stored(InstructorEarning::class)->whereKey($this->request($request->public_id)->earning_id)->sole();

        $this->setTo($line, 5000, $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => ['instructorEarningId']]]);

        $this->assertSame(1, $this->stored(InstructorEarning::class)->where('event_id', $event->id)->count(), 'Nothing is written against it.');
        $this->voidRequest($request, $as)->assertStatus(200)->assertJsonPath('state', 'voided');
    }

    public function test_an_approval_before_attendance_is_submitted_leaves_the_pay_line_to_be_worked_out(): void
    {
        [$event, $teacher] = $this->teachingClass();
        [, $as] = $this->treasurer();
        $this->approve($this->asked($event, $teacher, 1200), [], $as)->assertStatus(200);

        $this->submitLast($event, $teacher);

        $types = array_map(static fn (InstructorEarning $line): array => [$line->type, $line->amount], $this->earningsOf($event)[$teacher->id]);
        $this->assertSame([[InstructorEarningType::Reimbursement, 1200], [InstructorEarningType::Pay, 5000]], $types);
    }

    public function test_a_payment_covers_a_pay_line_and_a_reimbursement_line_and_the_instructors_figures_count_it(): void
    {
        $teacher = $this->people->withSignIn();
        [$event, $payLine] = $this->taughtLine($teacher, 5000);
        [$treasurer, $as] = $this->treasurer();
        $this->approve($this->asked($event, $teacher, 1250), [], $as)->assertStatus(200);
        $reimbursed = $this->stored(InstructorEarning::class)->where('event_id', $event->id)->where('type', 'reimbursement')->sole();

        $due = $this->dueOf($teacher, $as);
        $this->assertSame(6250, $due[0]['amount']['amount']);
        $this->assertContains(['id' => $reimbursed->public_id, 'type' => 'reimbursement'], array_map(static fn (array $line): array => ['id' => $line['id'], 'type' => $line['type']], (array) $due[0]['earnings']));
        $payment = $this->record($teacher, [$payLine, $reimbursed], $as)->assertStatus(201)->assertJsonPath('amount.amount', 6250);

        [, $own] = $this->signedIn(person: $teacher);
        $year = (int) substr($this->today(), 0, 4);
        $pay = $this->callOperation('GET', '/api/v1/people/'.$teacher->public_id.'/instructorPay?year='.$year, headers: $own)->assertStatus(200);
        $this->assertSame([[6250], [1250]], [array_column((array) $pay->json('paidInYear'), 'amount'), array_column((array) $pay->json('reimbursedInYear'), 'amount')]);
        $this->assertSame([], $this->dueOf($teacher, $as), 'Nothing is owed once both are paid.');
        $this->assertNotNull($payment->json('id'));
        $this->assertSame($treasurer->id, $this->stored(InstructorEarningApproval::class)->where('instructor_earning_id', $reimbursed->id)->sole()->approved_by_person_id);
    }

    public function test_a_void_writes_the_negating_line_and_is_refused_while_the_line_is_paid(): void
    {
        $teacher = $this->people->withSignIn();
        [$event] = $this->taughtLine($teacher, 5000);
        [, $as] = $this->treasurer();
        $paid = $this->asked($event, $teacher, 1250);
        $this->approve($paid, [], $as)->assertStatus(200);
        $paidLine = $this->stored(InstructorEarning::class)->whereKey($this->request($paid->public_id)->earning_id)->sole();
        $unpaid = $this->asked($event, $teacher, 800);
        $this->approve($unpaid, [], $as)->assertStatus(200);
        $unpaidLine = $this->stored(InstructorEarning::class)->whereKey($this->request($unpaid->public_id)->earning_id)->sole();
        $paymentId = (string) $this->record($teacher, [$paidLine], $as)->assertStatus(201)->json('id');

        $this->voidRequest($unpaid, $as)->assertStatus(200)->assertJsonPath('state', 'voided')->assertJsonPath('reason', 'Approved twice by mistake.');
        $void = $this->stored(InstructorEarning::class)->where('corrects_earning_id', $unpaidLine->id)->sole();
        $this->assertSame([InstructorEarningType::Reimbursement, -800, 'Approved twice by mistake.'], [$void->type, $void->amount, $void->reason]);
        $this->assertTrue($this->stored(InstructorEarningApproval::class)->where('instructor_earning_id', $void->id)->exists(), 'Approved as it is written.');
        $this->assertSame(800, $this->stored(InstructorEarning::class)->whereKey($unpaidLine->id)->sole()->amount, 'Nothing is edited.');
        $dueIds = array_column(array_merge([], ...array_map(static fn (array $item): array => (array) $item['earnings'], $this->dueOf($teacher, $as))), 'id');
        $this->assertNotContains($unpaidLine->public_id, $dueIds, 'The pair nets to nothing and is owed by neither.');
        $this->assertNotContains($void->public_id, $dueIds);
        $this->record($teacher, [$unpaidLine], $as)->assertStatus(409)->assertJsonPath('error.code', 'earningNotPayable');
        $this->voidRequest($unpaid, $as)->assertStatus(409)->assertJsonPath('error.code', 'reimbursementRequestEnded');

        $this->voidRequest($paid, $as)->assertStatus(409)->assertJsonPath('error.code', 'earningNotPayable')->assertJsonPath('error.message', 'This reimbursement is paid. Void the payment first.');
        $this->callOperation('GET', '/api/v1/reimbursementRequests/'.$paid->public_id, headers: $as)->assertStatus(200)->assertJsonPath('instructorPayment', $paymentId);
        $this->voidPayment($paymentId, $as)->assertStatus(201);
        $this->voidRequest($paid, $as)->assertStatus(200)->assertJsonPath('state', 'voided');
        $this->callOperation('GET', '/api/v1/reimbursementRequests/'.$paid->public_id, headers: $as)->assertStatus(200)->assertJsonPath('instructorPayment', null);
    }

    public function test_a_key_approves_declines_and_voids_named_as_the_key_and_one_without_the_permission_is_refused(): void
    {
        [$event, $teacher] = $this->teachingClass();
        $made = KeysAlone::make($this->app, $this->people, [Permission::MoneyReimbursementRequestView, Permission::MoneyReimbursementRequestApprove, Permission::MembersPersonView]);
        $unable = KeysAlone::make($this->app, $this->people, [Permission::MoneyReimbursementRequestView, Permission::MembersPersonView]);
        $approved = $this->asked($event, $teacher);
        $declined = $this->asked($event, $teacher);

        $this->approve($approved, [], KeysAlone::headers($unable))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->approve($approved, [], KeysAlone::headers($made))->assertStatus(200);
        $this->decline($declined, KeysAlone::headers($made))->assertStatus(200);
        $this->voidRequest($approved, KeysAlone::headers($made))->assertStatus(200);

        $request = $this->request($approved->public_id);
        $line = $this->stored(InstructorEarning::class)->whereKey($request->earning_id)->sole();
        $void = $this->stored(InstructorEarning::class)->where('corrects_earning_id', $line->id)->sole();
        $this->assertSame([null, $made->key->id], [$request->ended_by_person_id, $request->ended_by_integration_key_id]);
        $this->assertSame([[null, $made->key->id], [null, $made->key->id]], [[$line->made_by_person_id, $line->made_by_integration_key_id], [$void->made_by_person_id, $void->made_by_integration_key_id]]);
        $this->assertSame($made->key->id, $this->stored(InstructorEarningApproval::class)->where('instructor_earning_id', $line->id)->sole()->approved_by_integration_key_id);
        $this->assertSame($made->key->id, $this->request($declined->public_id)->ended_by_integration_key_id);
    }

    public function test_the_treasurer_approves_their_own_request_as_anyones(): void
    {
        $event = $this->aClass();
        [$treasurer, $as] = $this->treasurer($this->people->withSignIn());
        $this->teach($event, [$treasurer]);
        $request = $this->asked($event, $treasurer);

        $this->approve($request, [], $as)->assertStatus(200)->assertJsonPath('state', 'approved');

        $this->assertSame($treasurer->id, $this->request($request->public_id)->ended_by_person_id);
    }

    public function test_the_reports_keep_reimbursements_apart_from_earnings(): void
    {
        $teacher = $this->people->withSignIn();
        [$event, $payLine] = $this->taughtLine($teacher, 5000);
        // The class was submitted some days ahead; the reports are read once it is past.
        $this->travelTo(now()->addDays(5));
        [, $as] = $this->treasurer();
        $this->approve($this->asked($event, $teacher, 1250), [], $as)->assertStatus(200);
        $reimbursed = $this->stored(InstructorEarning::class)->where('event_id', $event->id)->where('type', 'reimbursement')->sole();
        $this->record($teacher, [$payLine, $reimbursed], $as)->assertStatus(201);
        $today = $this->today();
        $from = substr($today, 0, 4).'-01-01';
        $submitted = $this->app->make(MembershipDays::class)->dayOf($this->stored(Event::class)->whereKey($event->id)->sole()->attendance_submitted_at ?? now());

        $year = $this->cellsOf('instructorPaidInYear', $from, $today, $teacher)[0];
        $this->assertSame([5000, 1250, 6250], $this->amounts($year, ['pay', 'reimbursements', 'totalPaid']), 'Pay, reimbursements and the total.');
        $class = array_values(array_filter($this->rowsOf('classPay', $submitted, $today), fn (ReportRowValues $row): bool => $row->cells['class'] === $this->titleOf($event)))[0]->cells;
        $this->assertSame([5000, 1250], $this->amounts($class, ['earned', 'reimbursed']));
        $activity = $this->cellsOf('instructorActivity', $submitted, $today, $teacher)[0];
        $this->assertSame([5000, 5000, 5000, 1250], $this->amounts($activity, ['earned', 'approved', 'paid', 'reimbursed']));
    }

    /**
     * What the treasurer's list of what is owed holds for one instructor.
     *
     * @param  Person  $instructor  The instructor.
     * @param  array<string, string>  $as  The caller's headers.
     * @return list<array<string, mixed>>
     */
    private function dueOf(Person $instructor, array $as): array
    {
        $items = (array) $this->callOperation('GET', '/api/v1/instructorPaymentsDue', headers: $as)->assertStatus(200)->json('items');

        /** @var list<array<string, mixed>> */
        return array_values(array_filter($items, static fn (array $item): bool => $item['instructor']['id'] === $instructor->public_id));
    }

    /**
     * The cells of a report's rows about one person.
     *
     * @param  string  $key  The report.
     * @param  string  $from  The first day.
     * @param  string  $to  The last day.
     * @param  Person  $person  The person.
     * @return list<array<string, mixed>>
     */
    private function cellsOf(string $key, string $from, string $to, Person $person): array
    {
        return array_values(array_map(static fn (ReportRowValues $row): array => $row->cells, array_filter($this->rowsOf($key, $from, $to), static fn (ReportRowValues $row): bool => $row->personId?->value === $person->public_id)));
    }

    /**
     * A report's rows, from its definition.
     *
     * @param  string  $key  The report.
     * @param  string  $from  The first day.
     * @param  string  $to  The last day.
     * @return list<ReportRowValues>
     */
    private function rowsOf(string $key, string $from, string $to): array
    {
        $definition = $this->app->make(ReportDefinitions::class)->find($key);
        $this->assertNotNull($definition, $key);

        return $definition->rows(new ReportQuery($from, $to, $this->app->make(MembershipDays::class)->momentOf($to), []), 10000);
    }

    /**
     * Some money cells as their amounts, each checked to be an amount.
     *
     * @param  array<string, mixed>  $cells  The cells.
     * @param  list<string>  $columns  The columns.
     * @return list<int>
     */
    private function amounts(array $cells, array $columns): array
    {
        $amounts = [];
        foreach ($columns as $column) {
            $money = $cells[$column] ?? null;
            $this->assertInstanceOf(Money::class, $money, $column);
            $amounts[] = $money->amount;
        }

        return $amounts;
    }

    /**
     * The title a class is shown by in a report.
     *
     * @param  Event  $event  The class.
     */
    private function titleOf(Event $event): string
    {
        return $this->fresh($event)->title ?? $this->courseOf($event)->name;
    }
}
