<?php

declare(strict_types=1);

namespace Tests\Feature\InstructorPay;

use App\Enums\Catalogue\Permission;
use App\Enums\InstructorPay\InstructorEarningType;
use App\Models\Events\Event;
use App\Models\InstructorPay\InstructorEarning;
use App\Models\InstructorPay\InstructorEarningApproval;
use App\Models\InstructorPay\InstructorPayment;
use App\Models\InstructorPay\InstructorPaymentLine;
use App\Models\People\Person;
use App\Services\InstructorPay\InstructorPaymentAnswers;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The treasurer records a payment made to an instructor outside the system (docs/design.md INS-6, P6, P7,
 * API-4): the lines it covers are paid, in the list of every line and in the instructor's own, its amount is
 * their total, and it is read in the list of payments, in the instructor's own and alone. Each refusal
 * changes nothing; a repeat with the same key answers the first payment and records one; a line below
 * nothing is netted against the others, and a payment of nothing or less is refused; what each instructor
 * is owed is grouped by instructor and currency, and says whether it can be paid. Recording asks a recent
 * reauthentication, and a caller without the permission to see instructor pay reads none of it. Money is
 * recorded, so the clock is stopped and each protection has its test.
 */
final class InstructorPaymentOperationsTest extends InstructorPaymentsTestCase
{
    public function test_a_payment_is_recorded_its_lines_paid_in_both_lists_and_its_amount_their_total(): void
    {
        $teacher = $this->people->withSignIn();
        [, $first] = $this->taughtLine($teacher, 5000);
        [, $second] = $this->taughtLine($teacher, 3000);
        [$treasurer, $as] = $this->treasurer();

        $made = $this->record($teacher, [$first, $second], $as)->assertStatus(201)
            ->assertJsonPath('instructor.id', $teacher->public_id)->assertJsonPath('method', 'check')->assertJsonPath('reference', '1042')
            ->assertJsonPath('paidOn', $this->today())->assertJsonPath('note', 'Handed over at the shop.')
            ->assertJsonPath('amount.amount', 8000)->assertJsonPath('recordedBy.id', $treasurer->public_id)->assertJsonPath('void', null)
            ->assertJsonPath('earnings.0.id', $first->public_id)->assertJsonPath('earnings.0.status', 'paid')->assertJsonPath('earnings.1.status', 'paid');
        $this->assertStringContainsString('no-store', (string) $made->headers->get('Cache-Control'));
        $paymentId = (string) $made->json('id');
        $this->assertSame($paymentId, $made->json('earnings.0.payment.id'));
        $this->assertSame($this->today(), $made->json('earnings.1.payment.paidOn'));

        $payment = $this->stored(InstructorPayment::class)->where('public_id', $paymentId)->sole();
        $this->assertSame([$treasurer->id, null], [$payment->recorded_by_person_id, $payment->recorded_by_integration_key_id]);
        $this->assertSame([$first->id, $second->id], array_map(intval(...), $this->stored(InstructorPaymentLine::class)->where('instructor_payment_id', $payment->id)->orderBy('id')->pluck('instructor_earning_id')->all()));
        $this->assertSame('paid', $this->readLine($first)['status']);
        [, $mine] = $this->signedIn(person: $teacher);
        $own = (array) $this->callOperation('GET', '/api/v1/people/'.$teacher->public_id.'/instructorEarnings?status=paid', headers: $mine)->assertStatus(200)->json('items');
        $this->assertSame([$first->public_id, $second->public_id], array_column($own, 'id'));
        $this->callOperation('GET', '/api/v1/people/'.$teacher->public_id.'/instructorEarnings?status=approved', headers: $mine)->assertStatus(200)->assertJsonCount(0, 'items');
        $listed = (array) $this->callOperation('GET', '/api/v1/instructorPayments?personId='.$teacher->public_id, headers: $as)->assertStatus(200)->json('items');
        $this->assertSame([$paymentId], array_column($listed, 'id'));
        $this->callOperation('GET', '/api/v1/instructorEarnings?personId='.$teacher->public_id.'&status=paid', headers: $as)->assertStatus(200)->assertJsonCount(2, 'items');
        $this->callOperation('GET', '/api/v1/instructorPayments/'.$paymentId, headers: $as)->assertStatus(200)->assertJsonPath('amount.amount', 8000)->assertJsonCount(2, 'earnings');
        $this->callOperation('GET', '/api/v1/instructorPayments?paidFrom='.$this->today().'&paidUntil='.$this->today().'&personId='.$teacher->public_id, headers: $as)->assertStatus(200)->assertJsonCount(1, 'items');
        $this->callOperation('GET', '/api/v1/instructorPayments?paidUntil=2000-01-01&personId='.$teacher->public_id, headers: $as)->assertStatus(200)->assertJsonCount(0, 'items');
        $entry = DB::table('audit_entries')->where('record_public_id', $paymentId)->orderByDesc('sequence')->first();
        $this->assertNotNull($entry);
        $this->assertSame(['person', $treasurer->public_id], [$entry->actor_type, $entry->actor_person_id]);
    }

    public function test_each_refusal_changes_nothing(): void
    {
        $teacher = $this->people->withSignIn();
        $other = $this->people->withSignIn();
        [, $approved] = $this->taughtLine($teacher);
        [, $waiting] = $this->taughtLine($teacher, approved: false);
        [, $theirs] = $this->taughtLine($other);
        [, $as] = $this->treasurer();
        $before = $this->stored(InstructorPayment::class)->count();

        $this->assertFieldRefused($this->record($teacher, [], $as), 'malformed', 'earningIds');
        $this->assertFieldRefused($this->record($teacher, [$approved], $as, ['method' => 'card']), 'malformed', 'method');
        $this->assertFieldRefused($this->record($teacher, [$approved], $as, ['reference' => null]), 'malformed', 'reference');
        $this->assertFieldRefused($this->record($teacher, [$approved], $as, ['method' => 'transfer', 'reference' => null]), 'malformed', 'reference');
        $tomorrow = (new \DateTimeImmutable($this->today()))->modify('+1 day')->format('Y-m-d');
        $this->assertFieldRefused($this->record($teacher, [$approved], $as, ['paidOn' => $tomorrow]), 'malformed', 'paidOn');
        $this->assertFieldRefused($this->record($teacher, [$approved], $as, ['colour' => 'red']), 'malformed', 'colour');
        $unknown = $this->unknownId()->value;
        $this->assertFieldRefused($this->record($teacher, [$approved, $unknown], $as), 'unknownReference', 'earningIds.1');
        $this->assertFieldRefused($this->record($teacher, [$approved], $as, ['personId' => $this->unknownId()->value]), 'unknownReference', 'personId');
        [, $blind] = $this->signedIn([Permission::MoneyInstructorEarningView, Permission::MoneyInstructorPaymentView, Permission::MoneyInstructorEarningApprove, Permission::MoneyInstructorPaymentCreate]);
        $outOfReach = $this->record($teacher, [$approved], $blind);
        $this->assertFieldRefused($outOfReach, 'unknownReference', 'personId');
        $none = $this->record($teacher, [$approved], $blind, ['personId' => $this->unknownId()->value]);
        $this->assertSame([$none->getStatusCode(), $none->json()], [$outOfReach->getStatusCode(), $outOfReach->json()], 'An instructor the caller may not view is answered as an id that names nobody.');
        $refused = $this->record($teacher, [$approved, $waiting, $theirs], $as)->assertStatus(409)->assertJsonPath('error.code', 'earningNotPayable')
            ->assertJsonPath('error.message', 'You can only record a payment for approved lines of this instructor that are not paid yet.');
        $this->assertSame(['earningIds.1', 'earningIds.2'], array_keys((array) $refused->json('error.fields')));
        $this->assertSame($before, $this->stored(InstructorPayment::class)->count(), 'Nothing is recorded.');

        $this->record($teacher, [$approved], $as)->assertStatus(201);
        $this->assertFieldRefused($this->record($teacher, [$approved], $as)->assertStatus(409), 'earningNotPayable', 'earningIds.0');
        $this->assertSame($before + 1, $this->stored(InstructorPayment::class)->count(), 'A line paid is not paid twice.');
    }

    public function test_lines_in_two_currencies_are_refused(): void
    {
        $teacher = $this->people->withSignIn();
        [$event, $line] = $this->taughtLine($teacher);
        $other = $this->foreignLine($event, $line);
        [, $as] = $this->treasurer();

        $this->assertFieldRefused($this->record($teacher, [$line, $other], $as), 'malformed', 'earningIds');
        $this->assertSame(0, $this->stored(InstructorPaymentLine::class)->whereIn('instructor_earning_id', [$line->id, $other->id])->count());
    }

    public function test_cash_needs_no_reference_and_a_repeat_with_the_same_key_answers_the_first_payment(): void
    {
        $teacher = $this->people->withSignIn();
        [, $line] = $this->taughtLine($teacher);
        [, $as] = $this->treasurer();
        $key = 'pay-'.$this->unknownId()->value;

        $first = $this->record($teacher, [$line], [...$as, 'Idempotency-Key' => $key], ['method' => 'cash', 'reference' => null])->assertStatus(201)->assertJsonPath('reference', null);
        $again = $this->record($teacher, [$line], [...$as, 'Idempotency-Key' => $key], ['method' => 'cash', 'reference' => null])->assertStatus(201);

        $this->assertSame($first->json('id'), $again->json('id'));
        $this->assertSame(1, $this->stored(InstructorPaymentLine::class)->where('instructor_earning_id', $line->id)->count(), 'Recorded once.');
        $this->freshKeyForEachWrite = false;
        try {
            $this->record($teacher, [$line], $as)->assertStatus(400)->assertJsonPath('error.code', 'idempotencyKeyNeeded');
        } finally {
            $this->freshKeyForEachWrite = true;
        }
    }

    public function test_a_line_below_nothing_is_netted_and_a_payment_of_nothing_or_less_is_refused(): void
    {
        $teacher = $this->people->withSignIn();
        [, $paid] = $this->taughtLine($teacher, 5000);
        [, $as] = $this->treasurer();
        $this->record($teacher, [$paid], $as)->assertStatus(201);
        $refund = $this->setTo($paid, 4000, $as)->assertStatus(201)->assertJsonPath('amount.amount', -1000)->assertJsonPath('status', 'approved');
        $below = $this->stored(InstructorEarning::class)->where('public_id', $refund->json('id'))->sole();
        $zero = $this->setTo($below, 4000, $as)->assertStatus(201)->assertJsonPath('amount.amount', 0);
        $nothing = $this->stored(InstructorEarning::class)->where('public_id', $zero->json('id'))->sole();

        $this->record($teacher, [$below], $as)->assertStatus(409)->assertJsonPath('error.code', 'nothingOwed');
        $this->record($teacher, [$nothing], $as)->assertStatus(409)->assertJsonPath('error.code', 'nothingOwed');
        $due = $this->dueOf($teacher, $as);
        $this->assertSame([-1000, false, [$below->public_id]], [$due[0]['amount']['amount'], $due[0]['payable'], array_column($due[0]['earnings'], 'id')], 'A line of nothing is never owed.');

        [, $next] = $this->taughtLine($teacher, 2500);
        $due = $this->dueOf($teacher, $as);
        $this->assertSame([1500, true], [$due[0]['amount']['amount'], $due[0]['payable']]);
        $this->record($teacher, [$below, $next], $as)->assertStatus(201)->assertJsonPath('amount.amount', 1500);
        $this->assertSame([], $this->dueOf($teacher, $as));
    }

    public function test_payments_due_are_grouped_by_instructor_and_currency_by_name(): void
    {
        $later = $this->people->withSignIn();
        $later->display_name = 'Zed Payee '.$this->unknownId()->value;
        $this->saveName($later);
        $sooner = $this->people->withSignIn();
        $sooner->display_name = 'Abe Payee '.$this->unknownId()->value;
        $this->saveName($sooner);
        [, $one] = $this->taughtLine($later, 1000);
        [, $two] = $this->taughtLine($later, 2000);
        [, $three] = $this->taughtLine($sooner, 4000);
        $this->taughtLine($sooner, 9000, approved: false);
        [, $as] = $this->treasurer();

        $items = array_values(array_filter((array) $this->callOperation('GET', '/api/v1/instructorPaymentsDue', headers: $as)->assertStatus(200)->json('items'), static fn (array $item): bool => in_array($item['instructor']['id'], [$later->public_id, $sooner->public_id], true)));

        $this->assertSame([$sooner->public_id, $later->public_id], array_column(array_column($items, 'instructor'), 'id'), 'By name.');
        $this->assertSame([4000, 3000], array_column(array_column($items, 'amount'), 'amount'), 'A line that waits is not owed yet.');
        $this->assertSame([[$three->public_id], [$one->public_id, $two->public_id]], array_map(static fn (array $item): array => array_column($item['earnings'], 'id'), $items));
        $this->assertSame([true, true], array_column($items, 'payable'));
    }

    public function test_recording_asks_a_recent_reauthentication_and_a_role_that_sees_money_records_none(): void
    {
        $teacher = $this->people->withSignIn();
        [, $line] = $this->taughtLine($teacher);
        [, $as] = $this->treasurer();
        [, $viewer] = $this->signedIn([Permission::MoneyInstructorEarningView, Permission::MoneyInstructorPaymentView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $this->reauthentications->given = false;

        $this->record($teacher, [$line], $as)->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->reauthentications->given = true;
        $this->record($teacher, [$line], $viewer)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');

        $this->assertSame(0, $this->stored(InstructorPaymentLine::class)->where('instructor_earning_id', $line->id)->count());
    }

    public function test_a_person_reads_their_own_payments_and_not_anothers(): void
    {
        $teacher = $this->people->withSignIn();
        $other = $this->people->withSignIn();
        [, $mine] = $this->taughtLine($teacher);
        [, $theirs] = $this->taughtLine($other);
        [, $as] = $this->treasurer();
        $own = (string) $this->record($teacher, [$mine], $as)->assertStatus(201)->json('id');
        $another = (string) $this->record($other, [$theirs], $as)->assertStatus(201)->json('id');
        [, $self] = $this->signedIn(person: $teacher);

        $listed = $this->callOperation('GET', '/api/v1/people/'.$teacher->public_id.'/instructorPayments', headers: $self)->assertStatus(200);
        $this->assertSame([$own], array_column((array) $listed->json('items'), 'id'));
        $this->assertStringContainsString('no-store', (string) $listed->headers->get('Cache-Control'));
        $this->callOperation('GET', '/api/v1/instructorPayments/'.$own, headers: $self)->assertStatus(200)->assertJsonPath('instructor.id', $teacher->public_id);
        $this->callOperation('GET', '/api/v1/people/'.$other->public_id.'/instructorPayments', headers: $self)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/people/'.$this->unknownId()->value.'/instructorPayments', headers: $self)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/instructorPayments/'.$another, headers: $self)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/instructorPayments/'.$this->unknownId()->value, headers: $self)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        [, $token] = $this->signedInWithPersonalToken(person: $teacher);
        $this->callOperation('GET', '/api/v1/people/'.$teacher->public_id.'/instructorPayments', headers: $token)->assertStatus(200)->assertJsonCount(1, 'items');
    }

    public function test_a_caller_who_may_not_see_instructor_pay_is_refused_each_read(): void
    {
        $teacher = $this->people->withSignIn();
        [, $line] = $this->taughtLine($teacher);
        [, $as] = $this->treasurer();
        $paymentId = (string) $this->record($teacher, [$line], $as)->assertStatus(201)->json('id');
        [, $member] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView], person: $this->member(null));

        $this->callOperation('GET', '/api/v1/instructorPayments', headers: $member)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/instructorPaymentsDue', headers: $member)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/instructorPayments/'.$paymentId, headers: $member)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/people/'.$teacher->public_id.'/instructorPayments', headers: $member)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    public function test_a_page_of_payments_and_what_is_owed_are_read_in_as_many_statements_however_many(): void
    {
        $teacher = $this->people->withSignIn();
        $lines = [];
        foreach ([1, 2, 3, 4] as $index) {
            [, $lines[]] = $this->taughtLine($teacher, 1000 * $index);
        }
        [, $as] = $this->treasurer();
        $payments = [];
        foreach ($lines as $line) {
            $payments[] = $this->stored(InstructorPayment::class)->where('public_id', $this->record($teacher, [$line], $as)->assertStatus(201)->json('id'))->sole();
        }
        $answers = $this->app->make(InstructorPaymentAnswers::class);
        $answers->of([$payments[0]]);

        $this->assertSame($this->statementsOf(static fn (): array => $answers->of([$payments[0]])), $this->statementsOf(static fn (): array => $answers->of($payments)));
        $this->taughtLine($this->people->withSignIn(), 700);
        $fewer = $this->statementsOf(static fn (): array => $answers->due());
        $this->taughtLine($this->people->withSignIn(), 800);
        $this->taughtLine($teacher, 900);
        $this->assertSame($fewer, $this->statementsOf(static fn (): array => $answers->due()));
    }

    /**
     * Read what the treasurer's list of what is owed holds for one instructor.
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
     * An approved correction of the instructor's class in another currency than the line's, written past the
     * part's writer, which never makes one.
     *
     * @param  Event  $event  The class.
     * @param  InstructorEarning  $line  The instructor's line of it.
     */
    private function foreignLine(Event $event, InstructorEarning $line): InstructorEarning
    {
        [$treasurer] = $this->treasurer();

        return DB::transaction(static function () use ($event, $line, $treasurer): InstructorEarning {
            $other = new InstructorEarning(['person_id' => $line->person_id, 'event_id' => $event->id, 'type' => InstructorEarningType::Correction, 'amount' => 500, 'currency' => $line->currency === 'EUR' ? 'USD' : 'EUR', 'corrects_earning_id' => $line->id, 'reason' => 'A sample bonus.', 'made_by_person_id' => $treasurer->id, 'worked_out' => false]);
            $other->save();
            new InstructorEarningApproval(['instructor_earning_id' => $other->id, 'approved_by_person_id' => $treasurer->id])->save();

            return $other;
        });
    }

    /**
     * Save a person's new display name through the audit path.
     *
     * @param  Person  $person  The person.
     */
    private function saveName(Person $person): void
    {
        DB::transaction(static fn (): bool => $person->save());
    }

    /**
     * That a refusal has a code and names a field.
     *
     * @param  TestResponse<Response>  $response  The answer.
     * @param  string  $code  The code.
     * @param  string  $field  The field.
     */
    private function assertFieldRefused(TestResponse $response, string $code, string $field): void
    {
        $response->assertJsonPath('error.code', $code);
        $this->assertArrayHasKey($field, (array) $response->json('error.fields'), (string) $response->getContent());
    }
}
