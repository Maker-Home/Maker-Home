<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Notifications\Channel;
use App\Jobs\Recovery\SendRecoveryCaseReminder;
use App\Models\People\Person;
use App\Models\Recovery\RecoveryCase;
use App\Models\Recovery\RecoveryCaseNote;
use App\Models\Recovery\RecoveryHold;
use App\Services\Audit\MigrationWindow;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Notifications\MessageDelivery;
use App\Services\Notifications\MessageRecords;
use App\Services\Recovery\PaymentsToRecover;
use App\Services\Recovery\RecoveryCaseMessagesInclude;
use App\Services\Recovery\RecoveryCaseNotes;
use App\Services\Recovery\RecoveryCaseNotesInclude;
use App\Services\Recovery\RecoveryCaseResources;
use App\Services\Recovery\RecoveryHolds;
use App\Services\Recovery\RecoveryNotices;
use App\Services\Recovery\RecoveryReader;
use App\Services\Recovery\RecoveryReminders;
use App\Support\ActedBy;
use App\Support\Api\Caller;
use App\Support\Notifications\Destination;
use App\Support\Notifications\Recipient;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;
use Tests\Support\Database\CountsStatements;
use Tests\Support\FakeActorContext;
use Tests\Support\IntegrationKeys\KeyColumnChecks;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * What admins do to follow a case of a failed payment through: the list of cases across people, notes and contacts,
 * holds, reminders, the read's includes, and what a payer of their own case is not given (PAY-26, PAY-35, SEC-10,
 * SEC-62).
 */
final class RecoveryFollowThroughTest extends RecoveryTestCase
{
    use CountsStatements;

    /** What an admin who follows cases through holds. */
    private const array ADMIN = [Permission::MoneyRecoveryCaseView, Permission::MoneyGraceExtensionDelete, Permission::MoneyGraceExtensionEdit, Permission::MoneyRecoveryCaseClose, Permission::MoneyRecoveryCaseEdit, Permission::MoneyRecoveryCaseHold, Permission::MoneyRecoveryCaseRelease, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MoneyAccountView, Permission::MessagesMessageView];

    /** How many statements have run since the counter was set up. */
    private int $statements = 0;

    public function test_the_board_lists_cases_across_people_oldest_first_with_rows_that_leave_out_what_the_read_alone_gives(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        $first = $this->donationCase(1200);
        $second = $this->donationCase(800);

        $page = $this->callOperation('GET', '/api/v1/recoveryCases?type=donation&limit=200', headers: $as)->assertStatus(200)->assertHeader('Cache-Control', 'no-store');
        $rows = $this->rowsOf((array) $page->json('items'), [$first, $second]);

        $this->assertSame([$first->public_id, $second->public_id], array_keys($rows), 'The oldest first.');
        $row = $rows[$first->public_id];
        $this->assertArrayNotHasKey('lines', $row, 'A row holds no field the read alone gives.');
        $this->assertArrayNotHasKey('charges', $row);
        $this->assertSame('waitingOnMember', $row['state']);
        $this->assertSame(1200, $row['owed']['amount']);
        $this->assertSame($this->ledgerRows->day(0), $row['dueOn']);
        $this->assertNotSame('', $row['words']);
        $this->assertSame(['type' => 'message', 'on' => $this->ledgerRows->day(0)], ApiTestCase::withoutTags($row['nextStep']), 'Never charged, it is not retried, and its first message is due at once.');
        $this->assertArrayHasKey('linkOpenedAt', $row);
        $this->assertNull($row['lastContactAt']);
        $this->assertNull($row['hold']);
        $this->callOperation('GET', '/api/v1/recoveryCases/'.$first->public_id.'?include=lines', headers: $as)->assertStatus(200)->assertJsonPath('included.lines.items.0.owed.amount', 1200);
    }

    public function test_the_board_is_kept_to_standings_types_days_contacts_and_holds(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        $waiting = $this->donationCase(500);
        $payer = $this->people->person();
        ['invoice' => $invoice, 'charge' => $charge] = $this->chargedInvoice($payer, 'tryAgainLater');
        $retrying = $this->openCase($invoice, $charge);
        $held = $this->donationCase(600);
        $this->callOperationFromRead('POST', '/api/v1/recoveryCases/'.$held->public_id.'/hold', ['reason' => 'A hardship.'], $as)->assertStatus(200);
        $contacted = $this->donationCase(700);
        $this->callOperation('POST', '/api/v1/recoveryCases/'.$contacted->public_id.'/notes', ['words' => 'Called.', 'contact' => true], $as)->assertStatus(201);
        $all = [$waiting, $retrying, $held, $contacted];
        $ids = fn (string $query): array => array_keys($this->rowsOf((array) $this->callOperation('GET', '/api/v1/recoveryCases?limit=200&'.$query, headers: $as)->assertStatus(200)->json('items'), $all));

        $this->assertSame([$retrying->public_id], $ids('state=retrying'));
        $this->assertSame([$waiting->public_id, $retrying->public_id, $contacted->public_id], $ids('state=retrying,waitingOnMember'));
        $this->assertSame([$held->public_id], $ids('state=withAdmins'));
        $this->assertSame([$retrying->public_id], $ids('type=itemTerm'));
        $this->assertSame([$held->public_id], $ids('held=true'));
        $this->assertSame([$waiting->public_id, $retrying->public_id, $contacted->public_id], $ids('held=false'));
        $this->assertSame([$contacted->public_id], $ids('contacted=true'));
        $this->assertSame([], $ids('from='.$this->ledgerRows->day(1)));
        $this->assertSame([$waiting->public_id, $retrying->public_id, $held->public_id, $contacted->public_id], $ids('from='.$this->ledgerRows->day(0).'&until='.$this->ledgerRows->day(0)));
        $this->assertSame($ids('from='.$this->ledgerRows->day(0).'&until='.$this->ledgerRows->day(0)), $ids('datePreset=today'), 'A preset keeps what its two days keep.');
        $this->assertSame([], $ids('datePreset=yesterday'));
        $this->callOperation('GET', '/api/v1/recoveryCases?state=open', headers: $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->callOperation('GET', '/api/v1/recoveryCases?payer=me', headers: $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
    }

    public function test_the_board_kept_to_standings_pages_on_by_its_cursor(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        $made = [$this->donationCase(100), $this->donationCase(200), $this->donationCase(300)];
        $seen = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', '/api/v1/recoveryCases?state=waitingOnMember&type=donation&limit=1'.($cursor === null ? '' : '&cursor='.$cursor), headers: $as)->assertStatus(200);
            $seen = [...$seen, ...array_keys($this->rowsOf((array) $page->json('items'), $made))];
            $cursor = $page->json('nextCursor');
        } while (is_string($cursor));

        $this->assertSame(array_map(static fn (RecoveryCase $case): string => $case->public_id, $made), $seen);
    }

    public function test_a_batch_of_cases_and_a_page_of_rows_cost_the_same_however_many_cases_they_hold(): void
    {
        [$admin] = $this->signedIn(self::ADMIN);
        $caller = new Caller(CredentialType::Token, $admin->publicId(), $this->unknownId(), [TokenScope::Everything]);
        $cases = [];
        foreach (range(1, 6) as $made) {
            $case = $this->donationCase(100 + $made);
            DB::transaction(fn (): RecoveryCaseNote => $this->app->make(RecoveryCaseNotes::class)->add($case, ActedBy::person($admin), 'Called.', $made % 2 === 0));
            if ($made % 3 === 0) {
                DB::transaction(fn (): mixed => $this->app->make(RecoveryHolds::class)->hold($case, ActedBy::person($admin), 'A hardship.', $this->ledgerRows->day(5)));
            }
            $cases[] = $case;
        }
        $few = [$cases[0], $cases[2]];
        // What the caller may see is read once a request, so the first read is not counted.
        $this->app->make(RecoveryCaseResources::class)->rows($cases, $caller);

        $this->assertSame($this->statementsOf(fn (): mixed => $this->app->make(RecoveryReader::class)->standingsOf($few)), $this->statementsOf(fn (): mixed => $this->app->make(RecoveryReader::class)->standingsOf($cases)), 'A batch of where cases stand costs the same however many it holds.');
        $this->assertSame($this->statementsOf(fn (): mixed => $this->app->make(RecoveryCaseResources::class)->rows($few, $caller)), $this->statementsOf(fn (): mixed => $this->app->make(RecoveryCaseResources::class)->rows($cases, $caller)), 'A page of rows costs the same however many it holds.');
        $this->assertSame($this->statementsOf(fn (): mixed => $this->app->make(PaymentsToRecover::class)->find($few[0]->publicId())), $this->statementsOf(fn (): mixed => $this->app->make(PaymentsToRecover::class)->find($cases[5]->publicId())));
    }

    public function test_the_board_is_given_to_a_caller_who_sees_everyones_money_and_refused_without_its_permission(): void
    {
        [, $nameless] = $this->signedIn([Permission::MoneyRecoveryCaseView, Permission::MoneyAccountView]);
        [, $member] = $this->signedIn();

        $this->callOperation('GET', '/api/v1/recoveryCases', headers: $nameless)->assertStatus(200);
        $this->callOperation('GET', '/api/v1/recoveryCases', headers: $member)->assertStatus(403)->assertJsonPath('error.permission', 'money.recoveryCase.view');
    }

    public function test_a_note_logs_a_contact_once_under_its_key_and_the_notes_are_listed_newest_first(): void
    {
        [$admin, $as] = $this->signedIn(self::ADMIN);
        $case = $this->donationCase(900);
        $path = '/api/v1/recoveryCases/'.$case->public_id.'/notes';
        $key = ['Idempotency-Key' => 'note-'.self::idempotencyKey()];

        $note = $this->callOperationFromRead('POST', $path, ['words' => 'Left a message.', 'contact' => false], [...$as, ...$key])->assertStatus(201)->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('words', 'Left a message.')->assertJsonPath('contact', false)->assertJsonPath('writtenBy.id', $admin->public_id);
        $this->callOperationFromRead('POST', $path, ['words' => 'Left a message.', 'contact' => false], [...$as, ...$key])->assertStatus(201)->assertJsonPath('id', $note->json('id'));
        $this->travel(1)->hours();
        $this->callOperationFromRead('POST', $path, ['words' => 'Talked; will pay Friday.', 'contact' => true], $as)->assertStatus(201);

        $this->assertSame(2, $this->stored(RecoveryCaseNote::class)->where('recovery_case_id', $case->id)->count(), 'A repeat under its key writes nothing more.');
        $listed = $this->callOperation('GET', $path, headers: $as)->assertStatus(200)->assertHeader('Cache-Control', 'no-store');
        $this->assertSame(['Talked; will pay Friday.', 'Left a message.'], array_column((array) $listed->json('items'), 'words'), 'The newest first.');
        $read = $this->callOperation('GET', '/api/v1/recoveryCases/'.$case->public_id, headers: $as)->assertStatus(200);
        $this->assertNotNull($read->json('lastContactAt'), 'A note that records a contact is the last contact.');
        $this->callOperationFromRead('POST', $path, ['words' => 'X', 'contact' => true, 'private' => true], $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->callOperationFromRead('POST', $path, ['words' => '', 'contact' => true], $as)->assertStatus(400);
        $this->callOperationFromRead('POST', $path, ['words' => 'X'], $as)->assertStatus(400);
    }

    public function test_a_case_is_read_by_its_own_permission_whoever_its_payer_is_and_an_unknown_case_is_not_found(): void
    {
        $case = $this->donationCase(400);
        [, $unnaming] = $this->signedIn([Permission::MoneyRecoveryCaseView, Permission::MoneyGraceExtensionDelete, Permission::MoneyGraceExtensionEdit, Permission::MoneyRecoveryCaseClose, Permission::MoneyRecoveryCaseEdit, Permission::MoneyRecoveryCaseHold, Permission::MoneyRecoveryCaseRelease, Permission::MoneyAccountView]);
        $unknown = $this->unknownId()->value;

        foreach (['/notes', '/messages'] as $tail) {
            $this->callOperation('GET', '/api/v1/recoveryCases/'.$case->public_id.$tail, headers: $unnaming)->assertStatus(200);
            $this->callOperation('GET', '/api/v1/recoveryCases/'.$unknown.$tail, headers: $unnaming)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        }
    }

    public function test_a_payer_reads_their_own_case_without_what_admins_record_and_is_refused_the_admins_acts(): void
    {
        [$payer, $own] = $this->signedIn();
        $case = $this->openCase($this->ledgerRows->invoice($payer, [500], InvoiceLineType::Donation, forId: $this->unknownId()->value), null);
        [, $as] = $this->signedIn(self::ADMIN);
        $this->callOperationFromRead('POST', '/api/v1/recoveryCases/'.$case->public_id.'/hold', ['reason' => 'The payer lost their job.'], $as)->assertStatus(200);

        $read = $this->callOperation('GET', '/api/v1/recoveryCases/'.$case->public_id.'?include=messages,notes', headers: $own)->assertStatus(200)
            ->assertJsonPath('held', true)->assertJsonPath('words', $this->wordsOf($case));
        foreach (['nextStep', 'linkOpenedAt', 'lastMessageAt', 'lastContactAt', 'hold'] as $field) {
            $this->assertArrayNotHasKey($field, (array) $read->json(), $field);
        }
        $this->assertStringNotContainsString('lost their job', (string) $read->getContent());
        $this->assertSame(['lines', 'charges'], $read->json('includable'), 'Neither the messages nor the notes are the payer\'s; what the case owes on and its charges are.');
        $this->assertSame([], (array) $read->json('included'));
        $this->callOperation('POST', '/api/v1/recoveryCases/'.$case->public_id.'/notes', ['words' => 'Mine.', 'contact' => false], $own)->assertStatus(403);
        $this->callOperationFromRead('POST', '/api/v1/recoveryCases/'.$case->public_id.'/release', headers: $own)->assertStatus(403);
        $this->callOperation('GET', '/api/v1/recoveryCases/'.$case->public_id.'/notes', headers: $own)->assertStatus(403);
    }

    public function test_a_hold_with_a_day_is_the_next_step_a_second_one_replaces_it_and_a_day_passed_is_refused(): void
    {
        [$admin, $as] = $this->signedIn(self::ADMIN);
        $case = $this->donationCase(1500);
        $path = '/api/v1/recoveryCases/'.$case->public_id.'/hold';

        $held = $this->callOperationFromRead('POST', $path, ['reason' => 'Will pay on payday.', 'expectedPaymentOn' => $this->ledgerRows->day(4)], $as)->assertStatus(200)->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('held', true)->assertJsonPath('state', 'withAdmins')->assertJsonPath('hold.reason', 'Will pay on payday.')->assertJsonPath('hold.expectedPaymentOn', $this->ledgerRows->day(4))
            ->assertJsonPath('hold.heldBy.id', $admin->public_id)->assertJsonPath('nextStep', ['type' => 'expectedPayment', 'on' => $this->ledgerRows->day(4)]);
        $this->callOperationFromRead('POST', $path, ['reason' => 'Will pay on payday.', 'expectedPaymentOn' => $this->ledgerRows->day(4)], $as)->assertStatus(200)->assertJsonPath('hold.heldAt', $held->json('hold.heldAt'));
        $this->assertSame(1, $this->stored(RecoveryHold::class)->where('recovery_case_id', $case->id)->count(), 'The same hold again changes nothing.');
        $this->callOperationFromRead('POST', $path, ['reason' => 'A hardship.'], $as)->assertStatus(200)->assertJsonPath('hold.reason', 'A hardship.')->assertJsonPath('hold.expectedPaymentOn', null);

        $this->assertSame(1, $this->stored(RecoveryHold::class)->where('recovery_case_id', $case->id)->whereNull('released_at')->count(), 'A second hold replaces the first.');
        $this->assertSame([], $this->stepsAbout($case), 'Replacing a hold starts no sequence.');
        $this->callOperationFromRead('POST', $path, ['reason' => 'Late.', 'expectedPaymentOn' => $this->ledgerRows->day(-1)], $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->callOperationFromRead('POST', $path, ['reason' => ''], $as)->assertStatus(400);
        $this->callOperationFromRead('POST', $path, ['reason' => 'X', 'until' => $this->ledgerRows->day(3)], $as)->assertStatus(400);
    }

    public function test_a_key_alone_holds_and_releases_a_case_and_the_hold_names_the_key(): void
    {
        $this->freezeTime();
        $case = $this->donationCase(1500);
        $path = '/api/v1/recoveryCases/'.$case->public_id.'/hold';
        $unable = KeysAlone::make($this->app, $this->people, [Permission::MoneyRecoveryCaseView, Permission::MembersPersonView, Permission::MembersPersonPhotoView]);
        $made = KeysAlone::make($this->app, $this->people, [...self::ADMIN, Permission::SystemIntegrationKeyView]);
        $blind = KeysAlone::make($this->app, $this->people, self::ADMIN);

        $this->callOperationFromRead('POST', $path, ['reason' => 'A hardship.'], KeysAlone::headers($unable))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame(0, $this->stored(RecoveryHold::class)->where('recovery_case_id', $case->id)->count());
        $headers = KeysAlone::headers($made);
        $held = $this->callOperationFromRead('POST', $path, ['reason' => 'A hardship.'], $headers)->assertStatus(200)->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('held', true)->assertJsonPath('hold.heldBy', null)->assertJsonPath('hold.heldByIntegrationKey.id', $made->key->public_id);
        $this->callOperationFromRead('POST', $path, ['reason' => 'A hardship.'], $headers)->assertStatus(200)->assertJsonPath('hold.heldAt', $held->json('hold.heldAt'));
        $this->callOperation('GET', '/api/v1/recoveryCases/'.$case->public_id, headers: KeysAlone::headers($blind))->assertStatus(200)->assertJsonPath('held', true)->assertJsonPath('hold.heldByIntegrationKey.id', $made->key->public_id);

        $hold = $this->stored(RecoveryHold::class)->where('recovery_case_id', $case->id)->sole();
        $this->assertSame([null, $made->key->id], [$hold->held_by_person_id, $hold->held_by_integration_key_id]);
        $this->callOperationFromRead('POST', str_replace('/hold', '/release', $path), headers: KeysAlone::headers($made))->assertStatus(200)->assertJsonPath('held', false);
        $hold = $this->stored(RecoveryHold::class)->whereKey($hold->id)->sole();
        $this->assertSame([null, $made->key->id], [$hold->released_by_person_id, $hold->released_by_integration_key_id]);
        $entries = DB::table('audit_entries')->where('record_public_id', $hold->public_id)->orderBy('sequence')->get();
        $this->assertCount(2, $entries, 'The hold and its release.');
        foreach ($entries as $entry) {
            $this->assertSame(['integrationKey', $made->key->public_id, null], [$entry->actor_type, $entry->actor_integration_key_id, $entry->actor_person_id]);
        }
        $someone = $this->people->person();
        KeyColumnChecks::assertHeld($this, $this->app, 'recovery_holds', $hold->id, 'held', $someone->id);
        KeyColumnChecks::assertHeld($this, $this->app, 'recovery_holds', $hold->id, 'released', $someone->id);
        [$admin, $as] = $this->signedIn(self::ADMIN);
        $this->callOperationFromRead('POST', $path, ['reason' => 'Will pay on payday.'], $as)->assertStatus(200)->assertJsonPath('hold.heldBy.id', $admin->public_id)->assertJsonPath('hold.heldByIntegrationKey', null);
        $mine = $this->stored(RecoveryHold::class)->where('recovery_case_id', $case->id)->whereNull('released_at')->sole();
        $this->assertSame([$admin->id, null], [$mine->held_by_person_id, $mine->held_by_integration_key_id]);
    }

    public function test_while_the_keys_columns_are_pending_a_key_is_refused_a_hold_and_an_admin_holds(): void
    {
        $this->freezeTime();
        $case = $this->donationCase(1500);
        $path = '/api/v1/recoveryCases/'.$case->public_id.'/hold';
        $made = KeysAlone::make($this->app, $this->people, self::ADMIN);
        [$admin, $as] = $this->signedIn(self::ADMIN);
        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('ALTER TABLE recovery_holds DROP COLUMN released_by_integration_key_id');
            });
            $this->swap(KeyColumns::class, new KeyColumns($this->app->make(ConnectionResolverInterface::class)));

            $this->callOperationFromRead('POST', $path, ['reason' => 'A hardship.'], KeysAlone::headers($made))->assertStatus(503)
                ->assertJsonPath('error.code', 'unavailable')->assertJsonPath('error.message', "You can't hold recovery cases with an integration key until the update finishes.");
            $this->callOperationFromRead('POST', $path, ['reason' => 'A hardship.'], $as)->assertStatus(200)->assertJsonPath('hold.heldBy.id', $admin->public_id);
            $this->callOperationFromRead('POST', str_replace('/hold', '/release', $path), headers: $as)->assertStatus(200)->assertJsonPath('held', false);
        } finally {
            DB::rollBack();
        }
    }

    public function test_a_release_starts_the_messages_again_and_a_case_no_longer_open_is_refused_a_hold_a_release_and_a_reminder(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        $payer = $this->people->person();
        $invoice = $this->ledgerRows->invoice($payer, [1100], InvoiceLineType::Donation, forId: $this->unknownId()->value);
        $case = $this->openCase($invoice, null);
        $path = '/api/v1/recoveryCases/'.$case->public_id.'/hold';
        $this->runSteps();
        $this->callOperationFromRead('POST', $path, ['reason' => 'A hardship.'], $as)->assertStatus(200);

        $this->callOperationFromRead('POST', str_replace('/hold', '/release', $path), headers: $as)->assertStatus(200)->assertJsonPath('held', false)->assertJsonPath('hold', null);
        $this->callOperationFromRead('POST', str_replace('/hold', '/release', $path), headers: $as)->assertStatus(200)->assertJsonPath('held', false);
        $this->runSteps();
        $this->assertCount(2, $this->sentTo(RecoveryNotices::PAYMENT_FAILED, $payer), 'The release starts the case\'s messages again.');

        $this->ledgerRows->pay($invoice);
        foreach ([['POST', '/hold', ['reason' => 'X']], ['POST', '/release', null], ['POST', '/sendReminder', null]] as [$method, $tail, $body]) {
            $this->callOperationFromRead($method, '/api/v1/recoveryCases/'.$case->public_id.$tail, $body, [...$as, 'Idempotency-Key' => 'act-'.self::idempotencyKey()])->assertStatus(409)->assertJsonPath('error.code', 'caseNotOpen');
        }
    }

    public function test_a_hold_whose_day_passes_ends_and_the_daily_job_starts_the_messages_again_once(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        $payer = $this->people->person();
        $case = $this->openCase($this->ledgerRows->invoice($payer, [1300], InvoiceLineType::Donation, forId: $this->unknownId()->value), null);
        $this->runSteps();
        $this->callOperationFromRead('POST', '/api/v1/recoveryCases/'.$case->public_id.'/hold', ['reason' => 'Payday.', 'expectedPaymentOn' => $this->ledgerRows->day(2)], $as)->assertStatus(200);

        $this->travel(2)->days();
        $this->runMoments();
        $this->runSteps();
        $this->assertCount(1, $this->sentTo(RecoveryNotices::PAYMENT_FAILED, $payer), 'On its day the hold is still in force.');
        $this->callOperation('GET', '/api/v1/recoveryCases/'.$case->public_id, headers: $this->signedIn(self::ADMIN)[1])->assertStatus(200)->assertJsonPath('held', true)->assertJsonPath('nextStep.type', 'expectedPayment');
        $this->travel(1)->days();
        $this->runMoments();
        $this->runMoments();
        $this->runSteps();
        $this->runSteps();
        [, $as] = $this->signedIn(self::ADMIN);

        $this->assertCount(2, $this->sentTo(RecoveryNotices::PAYMENT_FAILED, $payer), 'After its day the messages start again, once.');
        $this->callOperation('GET', '/api/v1/recoveryCases/'.$case->public_id, headers: $as)->assertStatus(200)->assertJsonPath('held', false)->assertJsonPath('hold', null);
        $this->assertSame([$case->public_id], array_keys($this->rowsOf((array) $this->callOperation('GET', '/api/v1/recoveryCases?held=false&type=donation&limit=200', headers: $as)->json('items'), [$case])));
    }

    public function test_a_reminder_sends_the_payment_problem_once_with_a_new_link_and_none_for_a_held_or_paid_case(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        $payer = $this->people->person();
        $invoice = $this->ledgerRows->invoice($payer, [1700], InvoiceLineType::Donation, forId: $this->unknownId()->value);
        $case = $this->openCase($invoice, null);
        $path = '/api/v1/recoveryCases/'.$case->public_id.'/sendReminder';
        $key = [...$as, 'Idempotency-Key' => 'remind-'.self::idempotencyKey()];
        $this->freshKeyForEachWrite = false;

        $this->callOperationFromRead('POST', $path, null, $as)->assertStatus(400)->assertJsonPath('error.code', 'idempotencyKeyNeeded');
        $this->callOperationFromRead('POST', $path, null, $key)->assertStatus(202)->assertHeader('Cache-Control', 'no-store')->assertJsonPath('id', $case->public_id);
        $this->callOperationFromRead('POST', $path, null, $key)->assertStatus(202);
        $this->workQueued(SendRecoveryCaseReminder::class);

        $sent = $this->sentTo(RecoveryNotices::PAYMENT_PROBLEM, $payer);
        $this->assertCount(1, $sent, 'A repeat under its key sends nothing more.');
        $this->assertStringContainsString(RecoveryNotices::LINK_PATH.'?'.RecoveryNotices::LINK_QUERY.'=', $sent[0]->secrets['payLink'] ?? '');
        $this->assertSame($case->public_id, $sent[0]->parameters['caseId']);
        $origins = array_column(array_filter($this->notifier->sent, static fn (array $one): bool => $one['key'] === RecoveryNotices::PAYMENT_PROBLEM), 'origin');
        $this->assertStringStartsWith(RecoveryReminders::ORIGIN, $origins[0] ?? '');

        $this->callOperationFromRead('POST', '/api/v1/recoveryCases/'.$case->public_id.'/hold', ['reason' => 'A hardship.'], $as)->assertStatus(200);
        $this->callOperationFromRead('POST', $path, null, [...$as, 'Idempotency-Key' => 'remind-'.self::idempotencyKey()])->assertStatus(409)->assertJsonPath('error.code', 'caseNotOpen')
            ->assertJsonPath('error.message', 'This payment problem is on hold, so no reminder is sent. Release the hold first.');
        $this->callOperationFromRead('POST', '/api/v1/recoveryCases/'.$case->public_id.'/release', headers: $as)->assertStatus(200);
        $this->callOperationFromRead('POST', $path, null, [...$as, 'Idempotency-Key' => 'remind-'.self::idempotencyKey()])->assertStatus(202);
        $this->ledgerRows->pay($invoice);
        $this->workQueued(SendRecoveryCaseReminder::class);
        $this->assertCount(1, $this->sentTo(RecoveryNotices::PAYMENT_PROBLEM, $payer), 'A case paid before its reminder went sends none.');
    }

    public function test_the_read_gives_its_messages_and_notes_as_includes_and_says_when_the_newest_message_was_made(): void
    {
        [$admin, $as] = $this->signedIn(self::ADMIN);
        $payer = $this->people->person();
        $case = $this->donationCase(1000, $payer);
        $other = $this->donationCase(1000, $payer);
        $this->recordMessage($case, $payer, Channel::Email);
        $this->recordMessage($other, $payer, Channel::Email);
        $this->callOperation('POST', '/api/v1/recoveryCases/'.$case->public_id.'/notes', ['words' => 'Called.', 'contact' => true], $as)->assertStatus(201);

        $bare = $this->callOperation('GET', '/api/v1/recoveryCases/'.$case->public_id, headers: $as)->assertStatus(200);
        $read = $this->callOperation('GET', '/api/v1/recoveryCases/'.$case->public_id.'?include=messages,notes', headers: $as)->assertStatus(200);
        $notesOnly = $this->callOperation('GET', '/api/v1/recoveryCases/'.$case->public_id.'?include=notes', headers: $as)->assertStatus(200);

        $this->assertArrayNotHasKey('included', (array) $bare->json(), 'A read without include carries none of the three.');
        $this->assertNotNull($bare->json('lastMessageAt'));
        $this->assertSame(['messages', 'notes', 'lines', 'charges'], $read->json('includable'));
        $this->assertCount(1, (array) $read->json('included.messages.items'), 'The messages of this case alone.');
        $this->assertSame('email', $read->json('included.messages.items.0.channel'));
        $this->assertNull($read->json('included.messages.nextCursor'));
        $this->assertSame('Called.', $read->json('included.notes.items.0.words'));
        $this->assertSame($admin->public_id, $read->json('included.notes.items.0.writtenBy.id'));
        $this->assertSame(['notes'], array_keys((array) $notesOnly->json('included')), 'An include not named is not given.');
        $this->assertSame((array) $read->json('included.messages.items'), (array) $this->callOperation('GET', '/api/v1/recoveryCases/'.$case->public_id.'/messages', headers: $as)->assertStatus(200)->json('items'));
        $this->callOperation('GET', '/api/v1/recoveryCases/'.$case->public_id.'?include=notes,notes', headers: $as)->assertStatus(400);
        $this->callOperation('GET', '/api/v1/recoveryCases/'.$case->public_id.'?include=refunds', headers: $as)->assertStatus(400);
    }

    public function test_each_include_reads_no_more_statements_than_it_states(): void
    {
        [$admin] = $this->signedIn(self::ADMIN);
        $payer = $this->people->person();
        $case = $this->donationCase(600, $payer);
        foreach (range(1, 3) as $made) {
            $this->recordMessage($case, $payer, $made === 1 ? Channel::Email : Channel::ChatDirectMessage, (string) $made);
            DB::transaction(fn (): RecoveryCaseNote => $this->app->make(RecoveryCaseNotes::class)->add($case, ActedBy::person($admin), 'Note '.$made, false));
        }
        $caller = new Caller(CredentialType::Token, $admin->publicId(), $this->unknownId(), [TokenScope::Everything]);

        foreach ([$this->app->make(RecoveryCaseMessagesInclude::class), $this->app->make(RecoveryCaseNotesInclude::class)] as $include) {
            $this->statements = 0;
            $page = $include->resolve($case, $caller);
            $this->assertNotInstanceOf(Refusal::class, $page);
            $this->assertLessThanOrEqual($include->statements(), $this->statements, $include->name()->value);
        }
    }

    public function test_a_page_of_four_notes_by_four_admins_costs_the_statements_of_one(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        $case = $this->donationCase(700);
        $page = fn (): mixed => $this->callOperation('GET', '/api/v1/recoveryCases/'.$case->public_id.'/notes', headers: $as)->assertStatus(200);
        $noted = function (int $made) use ($case): void {
            $writer = $this->signedIn(self::ADMIN)[0];
            DB::transaction(fn (): RecoveryCaseNote => $this->app->make(RecoveryCaseNotes::class)->add($case, ActedBy::person($writer), 'Note '.$made, false));
        };
        $noted(1);
        $page()->assertJsonCount(1, 'items');
        $one = $this->statementCount($page);
        foreach (range(2, 4) as $made) {
            $noted($made);
        }

        $page()->assertJsonCount(4, 'items');
        $this->assertSame($one, $this->statementCount($page), 'Four notes, each by an admin of its own, cost what one does.');
    }

    public function test_the_next_step_is_the_soonest_of_a_retry_a_message_and_the_day_for_a_contact_which_stays_until_one_is_logged(): void
    {
        $payer = $this->people->person();
        ['invoice' => $invoice, 'charge' => $charge] = $this->chargedInvoice($payer, 'tryAgainLater');
        $case = $this->openCase($invoice, $charge);
        $read = fn (): mixed => $this->callOperation('GET', '/api/v1/recoveryCases/'.$case->public_id, headers: $this->signedIn(self::ADMIN)[1])->assertStatus(200)->json('nextStep');

        $this->assertSame(['type' => 'message', 'on' => $this->ledgerRows->day(0)], ApiTestCase::withoutTags($read()), 'The first message is due at once.');
        $this->runSteps();
        $this->assertSame(['type' => 'retry', 'on' => $this->ledgerRows->day(3)], ApiTestCase::withoutTags($read()), 'On one day a retry comes before a message.');
        $this->travel(7)->days();
        $this->runRetries();
        $this->runSteps();
        $this->runSteps();
        $this->assertSame(['type' => 'contact', 'on' => $this->ledgerRows->day(0)], ApiTestCase::withoutTags($read()), 'Its day for a contact has come.');
        $this->callOperation('POST', '/api/v1/recoveryCases/'.$case->public_id.'/notes', ['words' => 'Spoke to them.', 'contact' => true], $this->signedIn(self::ADMIN)[1])->assertStatus(201);
        $this->assertNull($read(), 'A logged contact answers it, and nothing else is to come.');
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        DB::listen(function (): void {
            $this->statements++;
        });
    }

    /**
     * An open case of a donation that was never charged, for a payer of its own unless one is named.
     *
     * @param  int  $amount  What it owes, in minor units.
     * @param  ?Person  $payer  The payer; a new person when null.
     */
    private function donationCase(int $amount, ?Person $payer = null): RecoveryCase
    {
        return $this->openCase($this->ledgerRows->invoice($payer ?? $this->people->person(), [$amount], InvoiceLineType::Donation, forId: $this->unknownId()->value), null);
    }

    /**
     * The rows of a page that are about some cases, by their ids, in the page's order.
     *
     * @param  array<mixed>  $items  The page's items, as the answer's JSON decoded.
     * @param  list<RecoveryCase>  $cases  The cases.
     * @return array<string, array<string, mixed>>
     */
    private function rowsOf(array $items, array $cases): array
    {
        $ids = array_map(static fn (RecoveryCase $case): string => $case->public_id, $cases);
        $rows = [];
        foreach ($items as $item) {
            if (is_array($item) && in_array($item['id'] ?? null, $ids, true)) {
                $rows[(string) $item['id']] = $item;
            }
        }

        return $rows;
    }

    /**
     * How many statements some work costs.
     *
     * @param  \Closure(): mixed  $work  The work.
     */
    private function statementsOf(\Closure $work): int
    {
        $this->statements = 0;
        $work();

        return $this->statements;
    }

    /**
     * What a case's first line says.
     *
     * @param  RecoveryCase  $case  The case.
     */
    private function wordsOf(RecoveryCase $case): string
    {
        return $this->app->make(RecoveryReader::class)->view($case)->words;
    }

    /**
     * Record a message about a case, as the notifier records one it hands over.
     *
     * @param  RecoveryCase  $case  The case.
     * @param  Person  $payer  Whom it went to.
     * @param  Channel  $channel  Its channel.
     * @param  string  $origin  What caused it, beside the case.
     */
    private function recordMessage(RecoveryCase $case, Person $payer, Channel $channel, string $origin = 'one'): void
    {
        $recipient = Recipient::person($payer);
        $this->actors->actingAs(FakeActorContext::job('queuedJob:test'), fn (): mixed => $this->app->make(MessageRecords::class)->record(
            RecoveryNotices::PAYMENT_PROBLEM,
            $recipient,
            $channel,
            new Destination('payer@example.org', null, null),
            ['name' => 'Sample Person', 'caseId' => $case->public_id],
            MessageDelivery::dedupeKey($case->public_id.'.'.$origin, RecoveryNotices::PAYMENT_PROBLEM, $recipient, $channel),
        ));
    }

    /**
     * The steps of sequences started about a case's holds.
     *
     * @param  RecoveryCase  $case  The case.
     * @return list<string>
     */
    private function stepsAbout(RecoveryCase $case): array
    {
        return array_values(array_map(strval(...), DB::table('notification_step_sends')->whereIn('subject_id', $this->stored(RecoveryHold::class)->where('recovery_case_id', $case->id)->pluck('public_id')->all())->pluck('public_id')->all()));
    }
}
