<?php

declare(strict_types=1);

namespace Tests\Feature\InstructorPay;

use App\Enums\Catalogue\Permission;
use App\Enums\InstructorPay\InstructorEarningType;
use App\Models\InstructorPay\InstructorEarning;
use App\Models\People\Person;
use App\Services\Audit\MigrationWindow;
use App\Services\InstructorPay\PayArrangementTables;
use App\Services\InstructorPay\TaughtEventReader;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;

/**
 * What an instructor reads of their own pay (docs/design.md INS-7, INS-1, INS-2, INS-5, INS-6): what waits
 * for approval, what is due and what was paid in a year, each by currency, a payment of another year left
 * out; and the classes they taught in a year, the latest first, with their own times for a class paid by
 * the hours taught and never another instructor's, none for a class not timed, a class with no arrangement
 * listed too, and what their lines for each come to. A person reads their own; another person is answered
 * as not found; a caller with the permission to view instructor pay reads anyone's. A page is read in a
 * fixed number of statements. Pay is told, so the clock is stopped and each protection has its test.
 */
final class InstructorOwnPayTest extends InstructorOwnPayTestCase
{
    public function test_the_summary_adds_up_what_waits_what_is_due_and_what_was_paid_in_the_year(): void
    {
        $teacher = $this->people->withSignIn();
        $this->taughtLine($teacher, 1000, approved: false);
        $this->taughtLine($teacher, 2000);
        [, $paidNow] = $this->taughtLine($teacher, 3000);
        [, $paidBefore] = $this->taughtLine($teacher, 4000);
        [, $voided] = $this->taughtLine($teacher, 8000);
        [, $treasurerAs] = $this->treasurer();
        $year = (int) substr($this->today(), 0, 4);
        $this->record($teacher, [$paidNow], $treasurerAs)->assertStatus(201);
        $this->record($teacher, [$paidBefore], $treasurerAs, ['paidOn' => sprintf('%04d-12-31', $year - 1)])->assertStatus(201);
        $voidedId = (string) $this->record($teacher, [$voided], $treasurerAs)->assertStatus(201)->json('id');
        $this->voidPayment($voidedId, $treasurerAs)->assertStatus(201);
        $currency = $this->money(0)->currency;
        $as = $this->asInstructor($teacher);

        $read = $this->callOperation('GET', '/api/v1/people/'.$teacher->public_id.'/instructorPay', headers: $as)->assertStatus(200);
        $this->assertStringContainsString('no-store', (string) $read->headers->get('Cache-Control'));
        $this->assertSame([['amount' => 1000, 'currency' => $currency]], ApiTestCase::withoutTags($read->json('waiting')));
        $this->assertSame([['amount' => 2000 + 8000, 'currency' => $currency]], ApiTestCase::withoutTags($read->json('due')), 'A line whose payment is voided is due again.');
        $this->assertSame([['amount' => 3000, 'currency' => $currency]], ApiTestCase::withoutTags($read->json('paidInYear')), 'A payment of last year is left out of this year\'s.');
        $this->callOperation('GET', '/api/v1/people/'.$teacher->public_id.'/instructorPay?year='.($year - 1), headers: $as)->assertStatus(200)
            ->assertJsonPath('paidInYear', [['amount' => 4000, 'currency' => $currency]]);
        $this->callOperation('GET', '/api/v1/people/'.$teacher->public_id.'/instructorPay?year='.($year - 2), headers: $as)->assertStatus(200)
            ->assertJsonPath('paidInYear', [])->assertJsonPath('waiting', [['amount' => 1000, 'currency' => $currency]]);
        $this->callOperation('GET', '/api/v1/people/'.$teacher->public_id.'/instructorPay?year=last', headers: $as)->assertStatus(400)->assertJsonPath('error.code', 'malformed');
    }

    public function test_a_correction_below_nothing_is_netted_and_each_currency_is_added_up_apart_in_both_reads(): void
    {
        $teacher = $this->people->withSignIn();
        [$event, $line] = $this->taughtLine($teacher, 5000);
        [, $treasurerAs] = $this->treasurer();
        $this->record($teacher, [$line], $treasurerAs)->assertStatus(201);
        // Set lower after the payment: a correction of -2000, approved and owed back.
        $this->setTo($line, 3000, $treasurerAs)->assertStatus(201);
        [$treasurer] = $this->treasurer();
        $other = $this->money(0)->currency === 'EUR' ? 'GBP' : 'EUR';
        // No class of the organization is priced in another currency, so the line is written past the audit
        // path, in a migration's window.
        DB::transaction(function () use ($teacher, $event, $line, $treasurer, $other): void {
            $this->app->make(MigrationWindow::class)->during(static function () use ($teacher, $event, $line, $treasurer, $other): void {
                DB::table('instructor_earnings')->insert(['public_id' => bin2hex(random_bytes(11)), 'person_id' => $teacher->id, 'event_id' => $event->id, 'type' => InstructorEarningType::Correction->value, 'amount' => 700, 'currency' => $other, 'corrects_earning_id' => $line->id, 'reason' => 'Paid in another currency.', 'made_by_person_id' => $treasurer->id, 'worked_out' => false, 'created_at' => now(), 'updated_at' => now()]);
            });
        });
        $foreign = $this->stored(InstructorEarning::class)->where('event_id', $event->id)->where('currency', $other)->sole();
        $currency = $this->money(0)->currency;
        // Each list is in the order of the currency's code.
        $byCode = static function (array $amounts): array {
            $codes = array_column($amounts, 'currency');
            $sorted = $codes;
            sort($sorted);
            self::assertSame($sorted, $codes);

            return array_column($amounts, 'amount', 'currency');
        };
        $ordered = static function (array $expected): array {
            ksort($expected);

            return $expected;
        };
        $as = $this->asInstructor($teacher);

        $pay = $this->callOperation('GET', '/api/v1/people/'.$teacher->public_id.'/instructorPay', headers: $as)->assertStatus(200);
        $this->assertSame([$currency => -2000], $byCode((array) $pay->json('due')), 'The correction below nothing is due back.');
        $this->assertSame([$other => 700], $byCode((array) $pay->json('waiting')), 'The other currency waits apart.');
        $this->assertSame([$currency => 5000], $byCode((array) $pay->json('paidInYear')));
        $this->approveLine($foreign);
        $pay = $this->callOperation('GET', '/api/v1/people/'.$teacher->public_id.'/instructorPay', headers: $as)->assertStatus(200);
        $this->assertSame($ordered([$currency => -2000, $other => 700]), $byCode((array) $pay->json('due')), 'Each currency is added up apart, never together.');
        $this->assertSame([], $pay->json('waiting'));

        $taught = $this->taughtOf($teacher, $as, $this->yearOf($event));
        $this->assertCount(1, $taught);
        $this->assertSame($ordered([$currency => 3000, $other => 700]), $byCode($taught[0]['earned']), 'The correction is netted in its currency, the other added up apart.');
        $this->assertSame($ordered([$currency => 3000, $other => 700]), $byCode($taught[0]['approved']));
        $this->assertSame([$currency => 5000], $byCode($taught[0]['paid']));
    }

    public function test_the_taught_classes_give_the_persons_own_times_and_never_a_co_instructors(): void
    {
        [$event, $teaching] = $this->taughtClass(2);
        [$mine, $theirs] = $teaching;
        $this->arrange($event, ['type' => 'hourly', 'amount' => $this->amount(3600), 'hours' => 'taught']);
        $meeting = $this->meetings($event)[0];
        $this->travelTo($meeting->starts_at->addMinutes(10));
        $this->callOperationFromRead('POST', '/api/v1/eventMeetings/'.$meeting->public_id.'/timeEntries/'.$theirs->public_id.'/start', headers: $this->asInstructor($theirs))->assertStatus(200);
        $theirStart = now()->toImmutable();
        $this->travelTo($meeting->starts_at->addMinutes(20));
        $this->callOperationFromRead('POST', '/api/v1/eventMeetings/'.$meeting->public_id.'/timeEntries/'.$mine->public_id.'/start', headers: $this->asInstructor($mine))->assertStatus(200);
        $myStart = now()->toImmutable();
        $this->travelBack();
        $this->submitLast($event, $mine);
        $this->freezeTime();
        $this->assertNotSame($theirStart->format(DATE_RFC3339), $myStart->format(DATE_RFC3339));

        $listed = $this->taughtOf($mine, $this->asInstructor($mine), $this->yearOf($event));
        $this->assertCount(1, $listed);
        $this->assertSame([$event->public_id, true], [$listed[0]['event']['id'], $listed[0]['timed']]);
        $this->assertCount(1, $listed[0]['meetings']);
        $this->assertSame($meeting->public_id, $listed[0]['meetings'][0]['meetingId']);
        $this->assertSame($myStart->format(DATE_RFC3339), (new \DateTimeImmutable((string) $listed[0]['meetings'][0]['startedAt']))->format(DATE_RFC3339), 'Their own start.');
        $this->assertNotNull($listed[0]['meetings'][0]['stoppedAt'], 'The submission stopped them.');
        $this->assertSame($meeting->starts_at->format(DATE_RFC3339), (new \DateTimeImmutable((string) $listed[0]['meetings'][0]['scheduledStartsAt']))->format(DATE_RFC3339));
        $theirsListed = $this->taughtOf($theirs, $this->asInstructor($theirs), $this->yearOf($event));
        $this->assertSame($theirStart->format(DATE_RFC3339), (new \DateTimeImmutable((string) $theirsListed[0]['meetings'][0]['startedAt']))->format(DATE_RFC3339), 'The other instructor reads their own start.');
        $currency = $this->money(0)->currency;
        // Started twenty minutes in, stopped by the submission at thirty: ten minutes at 3600 an hour.
        $this->assertSame([[['amount' => 600, 'currency' => $currency]], [], []], ApiTestCase::withoutTags([$listed[0]['earned'], $listed[0]['approved'], $listed[0]['paid']]));
    }

    public function test_a_class_not_timed_has_no_times_and_a_class_with_no_arrangement_is_listed_with_the_totals_by_status(): void
    {
        $teacher = $this->people->withSignIn();
        [$flat, $line] = $this->taughtLine($teacher, 5000);
        $unpaid = $this->aClass();
        $this->teach($unpaid, [$teacher]);
        $this->submitLast($unpaid, $teacher);
        $this->freezeTime();
        [, $treasurerAs] = $this->treasurer();
        $this->record($teacher, [$line], $treasurerAs)->assertStatus(201);
        $currency = $this->money(0)->currency;
        $this->assertSame($this->yearOf($flat), $this->yearOf($unpaid));

        $listed = $this->taughtOf($teacher, $this->asInstructor($teacher), $this->yearOf($flat));
        $this->assertSame([$unpaid->public_id, $flat->public_id], array_map(static fn (array $item): string => $item['event']['id'], $listed), 'The latest submitted first.');
        $this->assertSame([false, []], [$listed[0]['timed'], $listed[0]['earned']], 'A class with no arrangement is listed, with nothing earned.');
        $this->assertFalse($listed[1]['timed']);
        $this->assertSame([null, null], [$listed[1]['meetings'][0]['startedAt'], $listed[1]['meetings'][0]['stoppedAt']], 'A class not timed has no times.');
        $paid = [['amount' => 5000, 'currency' => $currency]];
        $this->assertSame([$paid, $paid, $paid], [$listed[1]['earned'], $listed[1]['approved'], $listed[1]['paid']]);
        $this->assertSame([], $this->taughtOf($teacher, $this->asInstructor($teacher), $this->yearOf($flat) - 1), 'Another year lists none.');
        $submitted = $this->fresh($flat)->attendance_submitted_at;
        $this->assertNotNull($submitted);
        $this->travelTo($submitted);
        $this->assertCount(2, (array) $this->callOperation('GET', '/api/v1/people/'.$teacher->public_id.'/taughtEvents', headers: $this->asInstructor($teacher))->assertStatus(200)->json('items'), 'This year by default.');
    }

    public function test_another_person_is_refused_both_reads_and_a_caller_who_reads_instructor_pay_reads_anyones(): void
    {
        $teacher = $this->people->withSignIn();
        [$event] = $this->taughtLine($teacher, 5000);
        $other = $this->people->withSignIn();
        $this->taughtLine($other, 3000);
        $as = $this->asInstructor($teacher);
        [, $member] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView], person: $this->member(null));
        [, $viewer] = $this->signedIn([Permission::MoneyInstructorEarningView, Permission::MoneyInstructorPaymentView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $year = $this->yearOf($event);

        foreach (['/instructorPay', '/taughtEvents'] as $read) {
            $this->callOperation('GET', '/api/v1/people/'.$other->public_id.$read, headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
            $this->callOperation('GET', '/api/v1/people/'.$this->unknownId()->value.$read, headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
            $this->callOperation('GET', '/api/v1/people/'.$teacher->public_id.$read, headers: $member)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        }
        $this->assertCount(1, $this->taughtOf($teacher, $viewer, $year));
        $this->callOperation('GET', '/api/v1/people/'.$teacher->public_id.'/instructorPay', headers: $viewer)->assertStatus(200)->assertJsonPath('due.0.amount', 5000);
        [, $token] = $this->signedInWithPersonalToken(person: $teacher);
        $this->assertCount(1, $this->taughtOf($teacher, $token, $year));
    }

    public function test_a_page_of_taught_classes_is_read_in_as_many_statements_however_many(): void
    {
        $teacher = $this->people->withSignIn();
        $events = [];
        foreach ([1, 2, 3, 4] as $index) {
            [$events[]] = $this->taughtLine($teacher, 1000 * $index);
        }
        [$timed, $teaching] = $this->taughtClass(2);
        $this->teach($timed, [$teacher, ...$teaching]);
        $this->arrange($timed, ['type' => 'hourly', 'amount' => $this->amount(3600), 'hours' => 'taught']);
        $this->submitLast($timed, $teacher);
        $this->freezeTime();
        $events[] = $this->fresh($timed);
        $reader = $this->app->make(TaughtEventReader::class);
        $two = [$events[0], $events[4]];
        $reader->answers($teacher, $two);

        $this->assertSame($this->statementsOf(static fn (): array => $reader->answers($teacher, $two)), $this->statementsOf(static fn (): array => $reader->answers($teacher, $events)));
    }

    public function test_while_the_migration_is_pending_no_class_is_listed(): void
    {
        $teacher = $this->people->withSignIn();
        [$event] = $this->taughtLine($teacher, 5000);
        $year = $this->yearOf($event);
        $as = $this->asInstructor($teacher);
        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('DROP TABLE event_submitted_pay_arrangements, event_submitted_pay_shares');
            });
            $this->app->instance(PayArrangementTables::class, new PayArrangementTables($this->app->make(ConnectionResolverInterface::class)));

            $this->assertSame([], $this->taughtOf($teacher, $as, $year));
        } finally {
            DB::rollBack();
        }
    }

    /**
     * The classes a person taught in a year, as a caller reads them, every page.
     *
     * @param  Person  $person  The instructor.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  int  $year  The year.
     * @return list<array<string, mixed>>
     */
    private function taughtOf(Person $person, array $as, int $year): array
    {
        /** @var list<array<string, mixed>> */
        return (array) $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/taughtEvents?year='.$year, headers: $as)->assertStatus(200)->json('items');
    }
}
