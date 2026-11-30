<?php

declare(strict_types=1);

namespace Tests\Feature\InstructorPay;

use App\Console\Commands\Test\FrontendCredentials;
use App\Enums\Catalogue\Permission;
use App\Models\Events\Event;
use App\Models\InstructorPay\InstructorEarning;
use App\Models\InstructorPay\InstructorEarningApproval;
use App\Models\People\Person;
use App\Services\Audit\MigrationWindow;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\IntegrationKeys\MadeKey;
use Database\Fixtures\FrontendFixture;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\IntegrationKeys\KeyColumnChecks;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * An integration key approves a line of what an instructor earned and sets an instructor's figure for a
 * class (docs/design.md INS-5, API-22, PRM-14, AUD-1): a key given the permission to manage instructor pay
 * does each, and the approval, the correction and the approvals a set gives each name the key and no
 * person, with the key as their audit entries' actor. A repeat of an approval approves once, and a repeat
 * of a set answers the first and makes one correction. The key is given only to a reader who may see
 * integration keys. A key without the permission is refused and nothing is written. A person's act is
 * unchanged and names the person, and so does one by a personal token and one by the frontend's key beside
 * a person's token. The treasurer approves and sets their own lines as anyone's, so a key approves and sets
 * a line that pays its maker as any other. A line a key approved is paid and voided as one a person
 * approved. Until the migrations that keep the key have run, a key is refused and a person's act is
 * taken. A figure a key set stands when a fact changes after it, as one a person set does, and a line the
 * system works out names nobody. Money is at stake, so the clock is stopped and each protection has its test.
 */
final class KeyInstructorEarningTest extends InstructorPaymentsTestCase
{
    public function test_a_key_given_the_permission_approves_a_line_once_named_as_the_key_and_one_without_is_refused(): void
    {
        $this->freezeTime();
        $teacher = $this->people->withSignIn();
        [, $line] = $this->taughtLine($teacher, approved: false);
        $made = $this->payKey();
        $unable = KeysAlone::make($this->app, $this->people, [Permission::MoneyInstructorEarningView, Permission::MoneyInstructorPaymentView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);

        $this->approve($line, KeysAlone::headers($unable))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertFalse($this->stored(InstructorEarningApproval::class)->where('instructor_earning_id', $line->id)->exists(), 'Nothing is approved.');
        $first = $this->approve($line, KeysAlone::headers($made))->assertStatus(200)->assertHeader('Cache-Control', 'no-store')->assertJsonPath('status', 'approved');
        $again = $this->approve($line, KeysAlone::headers($made))->assertStatus(200);

        $this->assertSame($first->json(), $again->json(), 'The repeat answers the line as it stands.');
        $approval = $this->stored(InstructorEarningApproval::class)->where('instructor_earning_id', $line->id)->sole();
        $this->assertSame([null, $made->key->id], [$approval->approved_by_person_id, $approval->approved_by_integration_key_id]);
        $this->assertActorIsTheKey($approval->public_id, $made);
        KeyColumnChecks::assertHeld($this, $this->app, 'instructor_earning_approvals', $approval->id, 'approved', $teacher->id);
    }

    public function test_a_key_sets_a_figure_once_and_the_correction_and_the_approvals_it_gives_name_the_key(): void
    {
        $this->freezeTime();
        $teacher = $this->people->withSignIn();
        [$event, $line] = $this->taughtLine($teacher, 5000, approved: false);
        $made = $this->payKey();
        $unable = KeysAlone::make($this->app, $this->people, [Permission::MoneyInstructorEarningView, Permission::MoneyInstructorPaymentView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $idempotency = 'set-'.$this->unknownId()->value;

        $this->setTo($line, 4000, KeysAlone::headers($unable))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertCount(1, $this->earningsOf($event)[$teacher->id], 'Nothing is written.');
        $first = $this->setTo($line, 4000, KeysAlone::headers($made), $idempotency)->assertStatus(201)->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('type', 'correction')->assertJsonPath('amount.amount', -1000)->assertJsonPath('status', 'approved');
        $again = $this->setTo($line, 4000, KeysAlone::headers($made), $idempotency)->assertStatus(201);

        $this->assertSame($first->json(), $again->json(), 'The repeat answers the first.');
        $lines = $this->earningsOf($event)[$teacher->id];
        $this->assertCount(2, $lines, 'One correction.');
        $correction = $lines[1];
        $this->assertSame([null, $made->key->id], [$correction->made_by_person_id, $correction->made_by_integration_key_id]);
        $this->assertActorIsTheKey($correction->public_id, $made);
        foreach ([$line, $correction] as $approved) {
            $approval = $this->stored(InstructorEarningApproval::class)->where('instructor_earning_id', $approved->id)->sole();
            $this->assertSame([null, $made->key->id], [$approval->approved_by_person_id, $approval->approved_by_integration_key_id]);
            $this->assertActorIsTheKey($approval->public_id, $made);
        }
        $this->assertSame([4000], array_values($this->totalsOf($event)));
        KeyColumnChecks::assertHeld($this, $this->app, 'instructor_earnings', $correction->id, 'made', $teacher->id);
    }

    public function test_a_figure_a_key_set_stands_when_a_fact_changes_after_it_and_the_lines_worked_out_name_nobody(): void
    {
        $this->freezeTime();
        [$event, $teacher, $seat] = $this->feeClass();
        $pay = $this->earningsOf($event)[$teacher->id][0];
        $this->assertSame([null, null], [$pay->made_by_person_id, $pay->made_by_integration_key_id], 'A pay line the system worked out names nobody.');

        $this->setTo($pay, 2500, KeysAlone::headers($this->payKey()))->assertStatus(201)->assertJsonPath('amount.amount', 0);
        $this->refund($this->paymentOf($seat), 1000);
        $this->workEarnings();

        $this->assertSame([$teacher->id => 2500], $this->totalsOf($event), 'The figure the key set stands.');
        $last = $this->earningsOf($event)[$teacher->id][2];
        $this->assertSame([0, 'A refund of $10.00 came after this was set.'], [$last->amount, $last->reason]);
        $this->assertSame([null, null], [$last->made_by_person_id, $last->made_by_integration_key_id], 'A line the system worked out names nobody.');
    }

    public function test_the_key_that_made_or_approved_a_line_is_given_only_to_a_reader_who_may_see_integration_keys(): void
    {
        $this->freezeTime();
        $teacher = $this->people->withSignIn();
        [$event, $line] = $this->taughtLine($teacher, 5000, approved: false);
        $made = $this->payKey();
        $correctionId = (string) $this->setTo($line, 4500, KeysAlone::headers($made))->assertStatus(201)->json('id');
        [, $other] = $this->taughtLine($teacher, 3000);
        [, $seeing] = $this->signedIn([Permission::MoneyInstructorEarningView, Permission::MoneyInstructorPaymentView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::SystemIntegrationKeyView]);
        [, $unseeing] = $this->signedIn([Permission::MoneyInstructorEarningView, Permission::MoneyInstructorPaymentView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);

        $seen = $this->linesListed($event, $seeing);
        $this->assertSame([$made->key->public_id, $made->key->public_id], [$seen[$correctionId]['madeByIntegrationKey']['id'] ?? null, $seen[$correctionId]['approvedByIntegrationKey']['id'] ?? null]);
        $this->assertSame([null, $made->key->public_id], [$seen[$line->public_id]['madeByIntegrationKey']['id'] ?? null, $seen[$line->public_id]['approvedByIntegrationKey']['id'] ?? null], 'The system worked the pay line out, and the key approved it.');
        $approvedByAPerson = $this->linesListed($this->stored(Event::class)->whereKey($other->event_id)->sole(), $seeing)[$other->public_id];
        $this->assertSame([null, null], [$approvedByAPerson['madeByIntegrationKey'], $approvedByAPerson['approvedByIntegrationKey']]);
        $keysOf = static fn (array $line): array => [$line['madeByIntegrationKey']['id'] ?? null, $line['approvedByIntegrationKey']['id'] ?? null];
        $this->assertSame(array_map($keysOf, $seen), array_map($keysOf, $this->linesListed($event, $unseeing)), 'A reader who may not read keys is given the same keys.');
    }

    public function test_a_persons_act_a_personal_token_and_the_frontends_key_beside_a_persons_token_each_record_the_person(): void
    {
        $this->freezeTime();
        $teacher = $this->people->withSignIn();
        [, $byPerson] = $this->taughtLine($teacher, approved: false);
        [, $byToken] = $this->taughtLine($teacher, approved: false);
        [$event, $byBoth] = $this->taughtLine($teacher, 5000, approved: false);
        [$treasurer, $as] = $this->treasurer();
        [$owner] = $this->treasurer();
        [, $token] = $this->signedInWithPersonalToken(person: $owner);
        $given = FrontendCredentials::fresh();
        $this->app->make(FrontendFixture::class)->registered($given->clientId, $given->clientSecret, $given->frontendKey, 'https://frontend-'.bin2hex(random_bytes(4)).'.example.org/signIn/return');
        [$beside, $besideAs] = $this->treasurer();

        $this->approve($byPerson, $as)->assertStatus(200)->assertJsonPath('status', 'approved');
        $this->approve($byToken, $token)->assertStatus(200);
        $this->setTo($byBoth, 4000, [...$besideAs, 'MH-Integration-Key' => $given->frontendKey])->assertStatus(201);

        $this->assertSame([$treasurer->id, null], $this->approvers($byPerson));
        $this->assertSame([$owner->id, null], $this->approvers($byToken), 'A personal token approves as its person.');
        $correction = $this->earningsOf($event)[$teacher->id][1];
        $this->assertSame([$beside->id, null], [$correction->made_by_person_id, $correction->made_by_integration_key_id]);
        $this->assertSame([$beside->id, null], $this->approvers($byBoth));
        $this->assertSame([$beside->id, null], $this->approvers($correction));
    }

    public function test_a_key_approves_and_sets_a_line_that_pays_its_maker_as_its_maker_does_and_any_other(): void
    {
        $this->freezeTime();
        $made = $this->payKey();
        $maker = $this->stored(Person::class)->where('public_id', $made->key->made_by_person)->sole();
        $teacher = $this->people->withSignIn();
        $event = $this->aClass();
        $this->teach($event, [$teacher, $maker]);
        $this->arrange($event, ['type' => 'flat', 'amount' => $this->amount(5000), 'per' => 'class']);
        $this->submitLast($event, $teacher);
        $this->freezeTime();
        $makers = $this->earningsOf($event)[$maker->id][0];
        $theirs = $this->earningsOf($event)[$teacher->id][0];

        $this->approve($makers, KeysAlone::headers($made))->assertStatus(200)->assertJsonPath('status', 'approved');
        $this->approve($theirs, KeysAlone::headers($made))->assertStatus(200)->assertJsonPath('status', 'approved');
        $this->setTo($makers, 4000, KeysAlone::headers($made))->assertStatus(201)->assertJsonPath('instructor.id', $maker->public_id);

        $this->assertSame([null, $made->key->id], $this->approvers($makers));
        $this->assertSame([null, $made->key->id], $this->approvers($theirs));
        $this->assertSame(4000, $this->totalsOf($event)[$maker->id]);
        [, $own] = $this->treasurer($teacher);
        $this->setTo($theirs, 4500, $own)->assertStatus(201);
        $this->assertSame(4500, $this->totalsOf($event)[$teacher->id], 'The treasurer sets their own line, as the key sets its maker\'s.');
    }

    public function test_a_line_a_key_approved_is_paid_and_voided_as_one_a_person_approved(): void
    {
        $this->freezeTime();
        $teacher = $this->people->withSignIn();
        [, $line] = $this->taughtLine($teacher, 5000, approved: false);
        $this->approve($line, KeysAlone::headers($this->payKey()))->assertStatus(200);
        [, $as] = $this->treasurer();

        $paymentId = (string) $this->record($teacher, [$line], $as)->assertStatus(201)->assertJsonPath('earnings.0.status', 'paid')->json('id');
        $this->voidPayment($paymentId, $as)->assertStatus(201)->assertJsonPath('earnings.0.status', 'approved');
        $this->record($teacher, [$line], $as)->assertStatus(201)->assertJsonPath('earnings.0.status', 'paid');
    }

    public function test_the_check_holds_an_approval_to_exactly_one_approver(): void
    {
        $this->freezeTime();
        $teacher = $this->people->withSignIn();
        [, $line] = $this->taughtLine($teacher);
        $approval = $this->stored(InstructorEarningApproval::class)->where('instructor_earning_id', $line->id)->sole();

        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function () use ($approval): void {
                DB::table('instructor_earning_approvals')->where('id', $approval->id)->update(['approved_by_person_id' => null]);
            });
            $this->fail('The check refuses an approval by nobody.');
        } catch (QueryException $refused) {
            $this->assertStringContainsString('instructor_earning_approvals_one_approved_by', $refused->getMessage());
        } finally {
            DB::rollBack();
        }
    }

    public function test_while_the_columns_are_pending_a_key_is_refused_and_a_persons_act_is_taken(): void
    {
        $this->freezeTime();
        $teacher = $this->people->withSignIn();
        [$event, $line] = $this->taughtLine($teacher, 5000, approved: false);
        [, $other] = $this->taughtLine($teacher, 3000, approved: false);
        $made = $this->payKey();
        [$treasurer, $as] = $this->treasurer();
        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('ALTER TABLE instructor_earning_approvals DROP COLUMN approved_by_integration_key_id');
                DB::statement('ALTER TABLE instructor_earnings DROP COLUMN made_by_integration_key_id');
            });
            $this->app->instance(KeyColumns::class, new KeyColumns($this->app->make(ConnectionResolverInterface::class)));

            $this->approve($line, KeysAlone::headers($made))->assertStatus(503)->assertJsonPath('error.code', 'unavailable')
                ->assertJsonPath('error.message', "You can't approve instructor pay with an integration key until the update finishes.");
            $this->setTo($line, 4000, KeysAlone::headers($made))->assertStatus(503)->assertJsonPath('error.code', 'unavailable')
                ->assertJsonPath('error.message', "You can't change instructor pay with an integration key until the update finishes.");
            $this->assertFalse($this->stored(InstructorEarningApproval::class)->where('instructor_earning_id', $line->id)->exists(), 'Nothing is approved.');
            $this->assertCount(1, $this->earningsOf($event)[$teacher->id], 'Nothing is written.');

            $this->approve($other, $as)->assertStatus(200)->assertJsonPath('status', 'approved');
            $this->setTo($line, 4000, $as)->assertStatus(201)->assertJsonPath('status', 'approved');
            $this->assertSame($treasurer->id, $this->stored(InstructorEarningApproval::class)->where('instructor_earning_id', $other->id)->sole()->approved_by_person_id);
            $this->assertSame($treasurer->id, $this->earningsOf($event)[$teacher->id][1]->made_by_person_id);
        } finally {
            DB::rollBack();
        }
    }

    /**
     * A key given the permission to manage instructor pay, by a maker of its own.
     */
    private function payKey(): MadeKey
    {
        return KeysAlone::make($this->app, $this->people, [Permission::MoneyInstructorEarningApprove, Permission::MoneyInstructorEarningCorrect, Permission::MoneyInstructorPaymentCreate, Permission::MoneyInstructorPaymentVoid, Permission::MoneyInstructorEarningView, Permission::MoneyInstructorPaymentView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
    }

    /**
     * Approve a line through the operation.
     *
     * @param  InstructorEarning  $line  The line.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    private function approve(InstructorEarning $line, array $as): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/instructorEarnings/'.$line->public_id.'/approve', headers: $as);
    }

    /**
     * Who a line's approval names: the person and the key.
     *
     * @param  InstructorEarning  $line  The line, approved.
     * @return array{0: ?int, 1: ?int}
     */
    private function approvers(InstructorEarning $line): array
    {
        $approval = $this->stored(InstructorEarningApproval::class)->where('instructor_earning_id', $line->id)->sole();

        return [$approval->approved_by_person_id, $approval->approved_by_integration_key_id];
    }

    /**
     * The lines of a class as a caller lists them, by their ids.
     *
     * @param  Event  $event  The class.
     * @param  array<string, string>  $as  The caller's headers.
     * @return array<string, array<string, mixed>>
     */
    private function linesListed(Event $event, array $as): array
    {
        $lines = [];
        foreach ((array) $this->callOperation('GET', '/api/v1/instructorEarnings?eventId='.$event->public_id, headers: $as)->assertStatus(200)->json('items') as $item) {
            $lines[(string) $item['id']] = $item;
        }

        return $lines;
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
