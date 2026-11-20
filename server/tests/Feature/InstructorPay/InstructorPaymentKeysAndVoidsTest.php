<?php

declare(strict_types=1);

namespace Tests\Feature\InstructorPay;

use App\Console\Commands\Test\FrontendCredentials;
use App\Enums\Catalogue\Permission;
use App\Models\InstructorPay\InstructorPayment;
use App\Models\InstructorPay\InstructorPaymentLine;
use App\Models\InstructorPay\InstructorPaymentVoid;
use App\Services\Audit\MigrationWindow;
use App\Services\InstructorPay\InstructorEarningReferenceHolder;
use App\Services\InstructorPay\InstructorPayQueue;
use App\Services\InstructorPay\PayArrangementTables;
use App\Support\Audit\AuditPathViolation;
use App\Support\IntegrationKeys\MadeKey;
use App\Support\People\PersonMerge;
use Database\Fixtures\FrontendFixture;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\IntegrationKeys\KeyColumnChecks;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * Who records and voids a payment to an instructor, and what holds it (docs/design.md INS-6, API-22, P7,
 * MEM-14, QUE-3): a key given the permission records and voids one, named as the key, which is shown only
 * to a reader who may see integration keys, and a key without it is refused; a personal token and the
 * frontend's key beside a person's token record the person. A payment is voided once, with a reason, kept,
 * and its lines are owed again and paid anew; the database holds a line of earnings to one payment that
 * stands, and a line of a later payment to the line of the same line of earnings it follows. The queue
 * holds an approved line until it is paid. A merge moves the payments' people. A payment, its lines and its
 * void are never changed or removed. While the migration is pending, nothing is paid and
 * nothing is recorded. Money is recorded, so the clock is stopped and each protection has its test.
 */
final class InstructorPaymentKeysAndVoidsTest extends InstructorPaymentsTestCase
{
    public function test_a_key_given_the_permission_records_a_payment_named_as_the_key_and_one_without_is_refused(): void
    {
        $teacher = $this->people->withSignIn();
        [, $line] = $this->taughtLine($teacher);
        $made = KeysAlone::make($this->app, $this->people, [Permission::MoneyInstructorPayManage, Permission::MoneyInstructorPayView, Permission::MembersPersonView]);
        $unable = KeysAlone::make($this->app, $this->people, [Permission::MoneyInstructorPayView, Permission::MembersPersonView]);
        $headers = KeysAlone::headers($made);

        $this->record($teacher, [$line], KeysAlone::headers($unable))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame(0, $this->stored(InstructorPaymentLine::class)->where('instructor_earning_id', $line->id)->count(), 'Nothing is recorded.');
        $first = $this->record($teacher, [$line], $headers)->assertStatus(201)->assertJsonPath('recordedBy', null)->assertJsonPath('earnings.0.status', 'paid');
        $again = $this->record($teacher, [$line], $headers)->assertStatus(201);

        $this->assertSame($first->json('id'), $again->json('id'), 'The repeat answers the first.');
        $payment = $this->stored(InstructorPayment::class)->where('public_id', $first->json('id'))->sole();
        $this->assertSame([null, $made->key->id], [$payment->recorded_by_person_id, $payment->recorded_by_integration_key_id]);
        $this->assertActorIsTheKey($payment->public_id, $made);
        KeyColumnChecks::assertHeld($this, $this->app, 'instructor_payments', $payment->id, 'recorded', $teacher->id);
    }

    public function test_the_key_that_recorded_or_voided_a_payment_is_given_only_to_a_reader_who_may_see_integration_keys(): void
    {
        $teacher = $this->people->withSignIn();
        [, $line] = $this->taughtLine($teacher);
        $made = KeysAlone::make($this->app, $this->people, [Permission::MoneyInstructorPayManage, Permission::MembersPersonView]);
        $paymentId = (string) $this->record($teacher, [$line], KeysAlone::headers($made))->assertStatus(201)->json('id');
        $this->voidPayment($paymentId, KeysAlone::headers($made))->assertStatus(201)->assertJsonPath('void.voidedBy', null);
        [, $seeing] = $this->signedIn([Permission::MoneyInstructorPayView, Permission::MembersPersonView, Permission::SystemIntegrationKeyView]);
        [, $unseeing] = $this->signedIn([Permission::MoneyInstructorPayView, Permission::MembersPersonView]);

        $this->callOperation('GET', '/api/v1/instructorPayments/'.$paymentId, headers: $seeing)->assertStatus(200)
            ->assertJsonPath('recordedByIntegrationKeyId', $made->key->public_id)->assertJsonPath('void.voidedByIntegrationKeyId', $made->key->public_id);
        $this->callOperation('GET', '/api/v1/instructorPayments/'.$paymentId, headers: $unseeing)->assertStatus(200)
            ->assertJsonMissingPath('recordedByIntegrationKeyId')->assertJsonMissingPath('void.voidedByIntegrationKeyId');
        $void = $this->stored(InstructorPaymentVoid::class)->where('instructor_payment_id', $this->stored(InstructorPayment::class)->where('public_id', $paymentId)->value('id'))->sole();
        $this->assertSame([null, $made->key->id], [$void->voided_by_person_id, $void->voided_by_integration_key_id]);
        $this->assertActorIsTheKey($void->public_id, $made);
        KeyColumnChecks::assertHeld($this, $this->app, 'instructor_payment_voids', $void->id, 'voided', $teacher->id);
    }

    public function test_a_personal_token_and_the_frontends_key_beside_a_persons_token_each_record_the_person(): void
    {
        $teacher = $this->people->withSignIn();
        [, $first] = $this->taughtLine($teacher);
        [, $second] = $this->taughtLine($teacher);
        [$owner] = $this->treasurer();
        [, $token] = $this->signedInWithPersonalToken(person: $owner);
        $given = FrontendCredentials::fresh();
        $this->app->make(FrontendFixture::class)->registered($given->clientId, $given->clientSecret, $given->frontendKey, 'https://frontend-'.bin2hex(random_bytes(4)).'.example.org/signIn/return');
        [$beside, $as] = $this->treasurer();

        $byToken = (string) $this->record($teacher, [$first], $token)->assertStatus(201)->json('id');
        $byBoth = (string) $this->record($teacher, [$second], [...$as, 'MH-Integration-Key' => $given->frontendKey])->assertStatus(201)->json('id');

        $this->assertSame([$owner->id, null], $this->recorders($byToken), 'A personal token records its person.');
        $this->assertSame([$beside->id, null], $this->recorders($byBoth));
    }

    public function test_the_treasurer_voids_a_payment_once_and_its_lines_are_owed_again_and_paid_anew(): void
    {
        $teacher = $this->people->withSignIn();
        [, $line] = $this->taughtLine($teacher, 5000);
        [$treasurer, $as] = $this->treasurer();
        $paymentId = (string) $this->record($teacher, [$line], $as)->assertStatus(201)->json('id');
        $key = 'void-'.$this->unknownId()->value;
        $this->reauthentications->given = false;
        $this->voidPayment($paymentId, $as)->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->reauthentications->given = true;

        $voided = $this->voidPayment($paymentId, [...$as, 'Idempotency-Key' => $key])->assertStatus(201)
            ->assertJsonPath('id', $paymentId)->assertJsonPath('void.reason', 'Recorded against the wrong instructor.')
            ->assertJsonPath('void.voidedBy.id', $treasurer->public_id)->assertJsonPath('amount.amount', 5000)->assertJsonPath('earnings.0.status', 'approved')->assertJsonPath('earnings.0.payment', null);
        $this->assertSame($voided->json(), $this->voidPayment($paymentId, [...$as, 'Idempotency-Key' => $key])->assertStatus(201)->json(), 'The repeat answers the first void.');
        $this->voidPayment($paymentId, $as)->assertStatus(409)->assertJsonPath('error.code', 'paymentVoided');

        $payment = $this->stored(InstructorPayment::class)->where('public_id', $paymentId)->sole();
        $this->assertSame(1, $this->stored(InstructorPaymentVoid::class)->where('instructor_payment_id', $payment->id)->count(), 'Voided once.');
        $this->assertSame('approved', $this->readLine($line)['status']);
        $this->callOperation('GET', '/api/v1/instructorPayments/'.$paymentId, headers: $as)->assertStatus(200)->assertJsonPath('void.reason', 'Recorded against the wrong instructor.');
        $again = (string) $this->record($teacher, [$line], $as, ['method' => 'transfer', 'reference' => 'TR-7'])->assertStatus(201)->assertJsonPath('earnings.0.status', 'paid')->json('id');
        $this->assertSame($again, $this->readLine($line)['payment']['id']);
        $chain = array_values($this->stored(InstructorPaymentLine::class)->where('instructor_earning_id', $line->id)->orderBy('id')->get()->all());
        $this->assertCount(2, $chain);
        $this->assertSame([null, $chain[0]->id], [$chain[0]->previous_line_id, $chain[1]->previous_line_id], 'The second payment names the line of the voided one.');
        $this->assertFalse($this->voidPayment($this->unknownId()->value, $as)->isSuccessful());
    }

    public function test_the_database_holds_a_line_of_earnings_to_one_payment_that_stands(): void
    {
        $teacher = $this->people->withSignIn();
        [, $line] = $this->taughtLine($teacher);
        [, $as] = $this->treasurer();
        $payment = $this->stored(InstructorPayment::class)->where('public_id', $this->record($teacher, [$line], $as)->assertStatus(201)->json('id'))->sole();
        $first = $this->stored(InstructorPaymentLine::class)->where('instructor_earning_id', $line->id)->sole();

        $this->assertRowsRefused('instructor_payment_lines_one_first_line', [$payment->id], $line->id, [null]);
        $this->assertRowsRefused('instructor_payment_lines_previous_line_id_unique', [$payment->id], $line->id, [$first->id, $first->id]);
        [, $another] = $this->taughtLine($teacher);
        $this->assertRowsRefused('instructor_payment_lines_follows_the_same_earning', [$payment->id], $another->id, [$first->id]);
    }

    public function test_the_queue_holds_an_approved_line_until_it_is_paid_and_again_once_its_payment_is_voided(): void
    {
        $teacher = $this->people->withSignIn();
        [, $line] = $this->taughtLine($teacher, 5000);
        [, $as] = $this->treasurer();
        $queue = $this->app->make(InstructorPayQueue::class);
        $count = $queue->count();

        $item = $queue->find($line->publicId());
        $this->assertNotNull($item, 'An approved line not paid is in the queue.');
        $this->assertSame(['approved', 5000, $teacher->id], [$item->instructorEarning?->status->value, $item->instructorEarning?->amount->amount, $item->person?->id]);
        $paymentId = (string) $this->record($teacher, [$line], $as)->assertStatus(201)->json('id');
        $this->assertNull($queue->find($line->publicId()), 'It leaves once paid.');
        $this->assertSame($count - 1, $queue->count());
        $this->voidPayment($paymentId, $as)->assertStatus(201);
        $this->assertNotNull($queue->find($line->publicId()), 'It is owed again once its payment is voided.');
        $this->assertSame($count, $queue->count());
        [, $waiting] = $this->taughtLine($teacher, 3000, approved: false);
        $this->assertSame('waiting', $queue->find($waiting->publicId())?->instructorEarning?->status->value);
    }

    public function test_a_merge_moves_the_payments_people_and_a_payment_its_lines_and_its_void_are_never_changed_or_removed(): void
    {
        $teacher = $this->people->withSignIn();
        [, $line] = $this->taughtLine($teacher);
        [$treasurer, $as] = $this->treasurer();
        $paymentId = (string) $this->record($teacher, [$line], $as)->assertStatus(201)->json('id');
        $this->voidPayment($paymentId, $as)->assertStatus(201);
        $payment = $this->stored(InstructorPayment::class)->where('public_id', $paymentId)->sole();
        $kept = $this->people->person();
        $keptTreasurer = $this->people->person();

        DB::transaction(function () use ($teacher, $kept, $treasurer, $keptTreasurer): void {
            $holder = $this->app->make(InstructorEarningReferenceHolder::class);
            $holder->moveReferences(new PersonMerge($teacher, $kept, null));
            $holder->moveReferences(new PersonMerge($treasurer, $keptTreasurer, null));
        });

        $moved = $this->stored(InstructorPayment::class)->whereKey($payment->id)->sole();
        $this->assertSame([$kept->id, $keptTreasurer->id], [$moved->person_id, $moved->recorded_by_person_id]);
        $this->assertSame($keptTreasurer->id, $this->stored(InstructorPaymentVoid::class)->where('instructor_payment_id', $payment->id)->sole()->voided_by_person_id);
        $writes = [
            'a payment changed' => fn (): bool => $this->stored(InstructorPayment::class)->whereKey($payment->id)->sole()->fill(['reference' => '9'])->save(),
            'a payment removed' => fn (): ?bool => $this->stored(InstructorPayment::class)->whereKey($payment->id)->sole()->delete(),
            'a line removed' => fn (): ?bool => $this->stored(InstructorPaymentLine::class)->where('instructor_payment_id', $payment->id)->sole()->delete(),
            'a void removed' => fn (): ?bool => $this->stored(InstructorPaymentVoid::class)->where('instructor_payment_id', $payment->id)->sole()->delete(),
        ];
        foreach ($writes as $what => $write) {
            try {
                DB::transaction($write);
                $this->fail("{$what}.");
            } catch (AuditPathViolation) {
            }
        }
        $this->assertSame('1042', $this->stored(InstructorPayment::class)->whereKey($payment->id)->sole()->reference);
    }

    public function test_while_the_migration_is_pending_nothing_is_paid_and_nothing_is_recorded(): void
    {
        $teacher = $this->people->withSignIn();
        [, $line] = $this->taughtLine($teacher, 5000);
        [, $as] = $this->treasurer();
        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('DROP TABLE instructor_payment_voids, instructor_payment_lines, instructor_payments');
            });
            $this->app->instance(PayArrangementTables::class, new PayArrangementTables($this->app->make(ConnectionResolverInterface::class)));

            $this->record($teacher, [$line], $as)->assertStatus(503)->assertJsonPath('error.code', 'unavailable')
                ->assertJsonPath('error.message', "You can't record payments to instructors until the update finishes.");
            $this->callOperation('GET', '/api/v1/instructorEarnings?personId='.$teacher->public_id, headers: $as)->assertStatus(200)->assertJsonPath('items.0.status', 'approved')->assertJsonPath('items.0.payment', null);
            $this->callOperation('GET', '/api/v1/instructorEarnings?personId='.$teacher->public_id.'&status=paid', headers: $as)->assertStatus(200)->assertJsonCount(0, 'items');
            $this->callOperation('GET', '/api/v1/instructorPayments', headers: $as)->assertStatus(200)->assertJsonCount(0, 'items');
            $due = array_values(array_filter((array) $this->callOperation('GET', '/api/v1/instructorPaymentsDue', headers: $as)->assertStatus(200)->json('items'), static fn (array $item): bool => $item['instructor']['id'] === $teacher->public_id));
            $this->assertSame(5000, $due[0]['amount']['amount']);
            $this->assertNotNull($this->app->make(InstructorPayQueue::class)->find($line->publicId()));
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Write lines of one line of earnings past the audit path in a migration's window, and see the database
     * refuse the last of them by an index; the rows are taken back.
     *
     * @param  string  $index  The index that refuses it.
     * @param  list<int>  $paymentKeys  The payment of each row, the last repeated.
     * @param  int  $earningKey  The line of earnings.
     * @param  list<?int>  $previous  The line each row names before it.
     */
    private function assertRowsRefused(string $index, array $paymentKeys, int $earningKey, array $previous): void
    {
        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function () use ($paymentKeys, $earningKey, $previous): void {
                foreach ($previous as $row => $before) {
                    DB::table('instructor_payment_lines')->insert(['public_id' => bin2hex(random_bytes(11)), 'instructor_payment_id' => $paymentKeys[min($row, count($paymentKeys) - 1)], 'instructor_earning_id' => $earningKey, 'previous_line_id' => $before, 'created_at' => now(), 'updated_at' => now()]);
                }
            });
            $this->fail("{$index} refuses a second line of earnings that stands.");
        } catch (QueryException $refused) {
            $this->assertStringContainsString($index, $refused->getMessage());
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Who a payment records as having recorded it: the person and the key.
     *
     * @param  string  $paymentId  The payment's id.
     * @return array{0: ?int, 1: ?int}
     */
    private function recorders(string $paymentId): array
    {
        $stored = $this->stored(InstructorPayment::class)->where('public_id', $paymentId)->sole();

        return [$stored->recorded_by_person_id, $stored->recorded_by_integration_key_id];
    }

    /**
     * That the newest audit entry of a record names the key as its actor, and no person.
     *
     * @param  string  $recordId  The record's public id.
     * @param  MadeKey  $made  The key.
     */
    private function assertActorIsTheKey(string $recordId, MadeKey $made): void
    {
        $entry = DB::table('audit_entries')->where('record_public_id', $recordId)->orderByDesc('sequence')->first();
        $this->assertNotNull($entry, $recordId);
        $this->assertSame(['integrationKey', $made->key->public_id, null], [$entry->actor_type, $entry->actor_integration_key_id, $entry->actor_person_id], $recordId);
    }
}
