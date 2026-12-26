<?php

declare(strict_types=1);

namespace Tests\Feature\Accounting;

use App\Contracts\ActorContext;
use App\Contracts\Capabilities\AccountingExporterInterface;
use App\Contracts\Capabilities\AccountingLine;
use App\Contracts\Capabilities\AccountingRecord;
use App\Contracts\Capabilities\AccountingScope;
use App\Enums\Accounting\AccountingPayeeType;
use App\Enums\Accounting\AccountingPostingState;
use App\Enums\Accounting\AccountingRecordType;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TaskListKey;
use App\Enums\Integrations\PluginState;
use App\Enums\Ledger\LedgerExternalMethod;
use App\Http\Resources\Tasks\Task;
use App\Jobs\Accounting\PostAccountingRecords;
use App\Models\Ledger\Payment;
use App\Services\Accounting\AccountingExport;
use App\Services\Accounting\AccountingPostings;
use App\Services\Accounting\AccountingPostingsTaskList;
use App\Services\Integrations\PluginAdministration;
use App\Services\Ledger\Ledger;
use App\Services\Settings\StoredSettings;
use App\Support\Accounting\AccountingPostingRow;
use App\Support\Accounting\AccountingSettings;
use App\Support\ActedBy;
use App\Support\Integrations\InstalledPlugin;
use App\Support\PublicId;
use App\Support\Refusal;
use App\Support\Scheduling\SchedulableJobs;
use App\Support\Tasks\TaskDetails;
use App\Support\Tasks\TaskDetailsShown;
use App\Support\Tasks\TaskListDeclaration;
use App\Support\Tasks\TaskListDeclarations;
use App\Support\Tasks\TaskState;
use Database\Fixtures\LedgerFixture;
use Database\Fixtures\SettingFixture;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Integrations\IntegrationsTestCase;
use Tests\Support\Database\CountsStatements;
use Tests\Support\FakeActorContext;
use Tests\Support\Integrations\FakeAccountingExporterPlugin;
use Tests\Support\Integrations\FakeBooks;

/**
 * The accounting export posts each record once to the plugin the money setting names, and a posting that failed is
 * retried, mended from the treasurer's task list or posted again (PAY-15, QBO-5, QBO-8, QBO-10, W-150).
 */
final class AccountingExportTest extends IntegrationsTestCase
{
    use CountsStatements;

    private FakeBooks $books;

    private InstalledPlugin $plugin;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->books = new FakeBooks;
        $this->swap(FakeBooks::class, $this->books);
        $name = $this->placePlugin([
            'capability' => 'accountingExporterInterface',
            'contractVersion' => AccountingExporterInterface::VERSION,
            'class' => FakeAccountingExporterPlugin::class,
            'abilities' => ['connectsWithOAuth'],
            'settings' => [],
            'webhook' => null,
            'services' => [],
        ]);
        $this->plugin = $this->enable($name);
        $this->setting(AccountingSettings::PLUGIN, $this->plugin->id->value);
        $this->setting(AccountingSettings::FROM, $this->app->make(LedgerFixture::class)->day(-1));
    }

    public function test_the_job_is_schedulable_and_runs_every_five_minutes(): void
    {
        $this->assertContains(PostAccountingRecords::class, $this->app->make(SchedulableJobs::class)->all());
        $events = array_values(array_filter($this->app->make(Schedule::class)->events(), static fn (Event $event): bool => $event->description === PostAccountingRecords::key()));
        $this->assertCount(1, $events);
        $this->assertSame('*/5 * * * *', $events[0]->expression);
    }

    public function test_a_payment_by_check_is_posted_once_by_its_accounts_to_its_payer(): void
    {
        $payment = $this->paidByCheck(2500);

        $this->runJob();
        $this->runJob();

        $posting = $this->postingOf(AccountingRecordType::Payment, $payment->public_id);
        $this->assertSame(AccountingPostingState::Posted, $posting->state);
        $this->assertCount(1, array_filter($this->books->objects, static fn (AccountingRecord $record): bool => $record->referenceId === 'payment:'.$payment->public_id), 'A second run posts nothing again.');
        $record = $this->books->objects[(string) $posting->externalId];
        $this->assertSame(['check', 2500, 'Fee'], [$record->method, $record->total(), $record->lines[0]->account]);
        $this->assertSame('payment:'.$payment->public_id, $record->referenceId);
        $this->assertSame($posting->publicId, $record->postingId, 'The posting\'s id is the key of each try.');
        $this->assertNotNull($record->party);
        $this->assertSame($this->books->payees['customer:'.$record->party->personId], $this->app->make(AccountingPostings::class)->payeesOf($this->plugin->recordId ?? 0, '', $payment->payer_person_id)['customer']['reference'] ?? null, 'The customer made is kept on the person.');
    }

    public function test_nothing_before_the_first_day_and_nothing_without_a_plugin_named(): void
    {
        $this->setting(AccountingSettings::FROM, $this->app->make(LedgerFixture::class)->day(1));
        $payment = $this->paidByCheck(1000);
        $this->runJob();
        $this->setting(AccountingSettings::FROM, $this->app->make(LedgerFixture::class)->day(-1));
        $this->setting(AccountingSettings::PLUGIN, '');
        $this->runJob();

        $this->assertNull($this->app->make(AccountingPostings::class)->forRecord($this->plugin->recordId ?? 0, AccountingRecordType::Payment, $payment->public_id));
        $this->assertNull($this->books->idOf('payment:'.$payment->public_id));
    }

    public function test_a_payment_company_s_sale_is_posted_only_where_the_plugin_posts_its_sales(): void
    {
        $ledger = $this->app->make(LedgerFixture::class);
        $paid = $this->acting(static fn (): Payment => $ledger->pay($ledger->invoice(amounts: [3000])));

        $this->runJob();
        $this->assertNull($this->app->make(AccountingPostings::class)->forRecord($this->plugin->recordId ?? 0, AccountingRecordType::Payment, $paid->public_id));

        $provider = DB::table('plugins')->where('public_id', (string) $paid->plugin)->value('name');
        $this->assertNull($provider, 'The fixture\'s payment names a plugin of no record, so no scope can name it.');
    }

    public function test_a_refusal_that_may_pass_is_tried_again_later_and_a_second_try_finds_the_first_s_object(): void
    {
        $payment = $this->paidByCheck(1500);
        $this->books->refusals['payment:'.$payment->public_id] = new Refusal(RefusalCode::Unavailable, 'Throttled. Try again in 60 seconds.', 'A 429.');

        $this->runJob();
        $failed = $this->postingOf(AccountingRecordType::Payment, $payment->public_id);
        $this->runJob();
        $this->travel(301)->seconds();
        $this->runJob();

        $this->assertSame([AccountingPostingState::Failed, 'Throttled. Try again in 60 seconds.', 1], [$failed->state, $failed->lastFaultWords, $failed->tries]);
        $this->assertNotNull($failed->nextTryAt);
        $posted = $this->postingOf(AccountingRecordType::Payment, $payment->public_id);
        $this->assertSame([AccountingPostingState::Posted, 2], [$posted->state, $posted->tries], 'Not tried before its time, then posted.');
        $this->assertCount(2, array_filter($this->books->tries, static fn (string $try): bool => $try === $failed->publicId), 'Each try carries the posting\'s id.');
    }

    public function test_a_refusal_a_person_must_mend_waits_for_retry_through_the_api(): void
    {
        $payment = $this->paidByCheck(1800);
        $this->books->refusals['payment:'.$payment->public_id] = new Refusal(RefusalCode::NeedsPerson, 'Invalid Reference Id: Item assigned to the line is gone.', 'Fault 2500.');
        $this->runJob();
        $this->travel(2)->days();
        $this->runJob();
        $waiting = $this->postingOf(AccountingRecordType::Payment, $payment->public_id);
        [$adminId, $as] = $this->person([Permission::MoneyAccountingPostingView, Permission::MoneyAccountingPostingRetry]);
        $this->permissions->authorize($adminId, $this->idOf($waiting));

        $this->callOperation('GET', '/api/v1/accountingPostings?state=needsPerson&recordId='.$payment->public_id, null, $as)
            ->assertStatus(200)->assertJsonPath('items.0.lastFaultWords', 'Invalid Reference Id: Item assigned to the line is gone.');
        $this->callOperation('POST', '/api/v1/accountingPostings/'.$waiting->publicId.'/retry', null, $as)
            ->assertStatus(200)->assertJsonPath('state', 'posted')->assertJsonPath('lastFaultCode', null);

        $this->assertSame(AccountingPostingState::NeedsPerson, $waiting->state);
        $this->assertCount(2, array_filter($this->books->tries, static fn (string $try): bool => $try === $waiting->publicId), 'The job tried it once and left it for a person; Retry tried it once more.');
        $this->callOperation('POST', '/api/v1/accountingPostings/'.$waiting->publicId.'/retry', null, $as)
            ->assertStatus(409)->assertJsonPath('error.code', 'postingStateRefused');
    }

    public function test_post_again_is_refused_while_the_object_is_in_the_books_and_makes_it_again_once_it_is_gone(): void
    {
        $payment = $this->paidByCheck(2200);
        $this->runJob();
        $posting = $this->postingOf(AccountingRecordType::Payment, $payment->public_id);
        [$adminId, $as] = $this->person([Permission::MoneyAccountingPostingView, Permission::MoneyAccountingPostingRetry]);
        $this->permissions->authorize($adminId, $this->idOf($posting));

        $this->callOperation('POST', '/api/v1/accountingPostings/'.$posting->publicId.'/repost', null, $as)
            ->assertStatus(409)->assertJsonPath('error.code', 'alreadyExists');
        $this->books->delete((string) $posting->externalId);
        $this->callOperation('POST', '/api/v1/accountingPostings/'.$posting->publicId.'/repost', null, $as)
            ->assertStatus(200)->assertJsonPath('state', 'posted');

        $this->assertCount(1, array_filter($this->books->objects, static fn (AccountingRecord $record): bool => $record->referenceId === 'payment:'.$payment->public_id));
        $this->assertNotSame($posting->externalId, $this->postingOf(AccountingRecordType::Payment, $payment->public_id)->externalId);
    }

    public function test_the_plugin_is_not_switched_off_while_a_posting_waits(): void
    {
        $payment = $this->paidByCheck(900);
        $this->books->refusals['payment:'.$payment->public_id] = new Refusal(RefusalCode::NeedsPerson, 'Mapping gone.', 'Fault.');
        $this->runJob();

        $refused = $this->acting(fn (): InstalledPlugin|Refusal => $this->app->make(PluginAdministration::class)->changeState($this->plugin($this->plugin->name()), PluginState::Off));

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::StillDependedOn, $refused->code);
    }

    public function test_a_posting_is_listed_with_its_person_and_read_by_its_id(): void
    {
        $payment = $this->paidByCheck(700);
        $this->runJob();
        $posting = $this->postingOf(AccountingRecordType::Payment, $payment->public_id);
        [$adminId, $as] = $this->person([Permission::MoneyAccountingPostingView]);
        $this->permissions->authorize($adminId, $this->idOf($posting));

        $this->callOperation('GET', '/api/v1/accountingPostings/'.$posting->publicId, null, $as)
            ->assertStatus(200)->assertJsonPath('recordType', 'payment')->assertJsonPath('amount', ['amount' => 700, 'currency' => $this->app->make(LedgerFixture::class)->money(700)->currency])
            ->assertJsonPath('externalLink', 'https://books.example/'.$posting->externalId);
        $this->assertSame(AccountingLine::PAY, 'Instructor pay');
    }

    public function test_a_page_of_four_postings_to_four_payers_costs_the_statements_of_one(): void
    {
        [, $as] = $this->person([Permission::MoneyAccountingPostingView]);
        $posted = function (int $amount): string {
            $payment = $this->paidByCheck($amount);
            $this->runJob();

            return $this->postingOf(AccountingRecordType::Payment, $payment->public_id)->publicId;
        };
        $page = fn (int $limit): \Closure => fn (): array => array_column((array) $this->callOperation('GET', '/api/v1/accountingPostings?limit='.$limit, null, $as)->assertStatus(200)->json('items'), 'id');
        $made = [$posted(610)];
        $this->assertSame($made, $page(1)());
        $one = $this->statementCount($page(1));
        foreach ([620, 630, 640] as $amount) {
            array_unshift($made, $posted($amount));
        }

        $this->assertSame($made, $page(4)(), 'The newest four are the test\'s own, each to a payer of its own.');
        $this->assertSame($one, $this->statementCount($page(4)));
    }

    public function test_a_posting_answers_the_customer_it_posts_to(): void
    {
        $payment = $this->paidByCheck(650);
        $this->runJob();
        $posting = $this->postingOf(AccountingRecordType::Payment, $payment->public_id);
        $kept = $this->app->make(AccountingPostings::class)->payeesOf($this->plugin->recordId ?? 0, '', $payment->payer_person_id)['customer'] ?? null;
        $this->assertNotNull($kept);
        [$adminId, $as] = $this->person([Permission::MoneyAccountingPostingView]);
        $this->permissions->authorize($adminId, $this->idOf($posting));

        $this->callOperation('GET', '/api/v1/accountingPostings?recordId='.$payment->public_id, null, $as)
            ->assertStatus(200)->assertJsonPath('items.0.payeeType', 'customer')
            ->assertJsonPath('items.0.payee', ['plugin' => $this->plugin->name(), 'type' => 'customer', 'reference' => $kept['reference'], 'name' => $kept['name']]);
    }

    public function test_a_posting_whose_person_has_no_vendor_yet_answers_no_payee(): void
    {
        $payment = $this->paidByCheck(450);
        $this->books->refusals['payment:'.$payment->public_id] = new Refusal(RefusalCode::NeedsPerson, 'A vendor of this name exists.', 'Fault.');
        $this->runJob();
        $waiting = $this->postingOf(AccountingRecordType::Payment, $payment->public_id);
        [$adminId, $as] = $this->person([Permission::MoneyAccountingPostingView]);
        $this->permissions->authorize($adminId, $this->idOf($waiting));

        $this->callOperation('GET', '/api/v1/accountingPostings/'.$waiting->publicId, null, $as)
            ->assertStatus(200)->assertJsonPath('state', 'needsPerson')->assertJsonPath('payeeType', 'customer')->assertJsonPath('payee', null);
    }

    public function test_the_scope_the_plugin_answers_reaches_the_core(): void
    {
        $this->books->scope = new AccountingScope(['NoSuchCompany' => new \DateTimeImmutable('@0')]);
        $payment = $this->paidByCheck(400);

        $this->runJob();

        $this->assertSame(AccountingPostingState::Posted, $this->postingOf(AccountingRecordType::Payment, $payment->public_id)->state, 'Money by hand is posted whatever the scope says.');
    }

    public function test_post_again_is_a_new_attempt_with_a_request_id_of_its_own(): void
    {
        $payment = $this->paidByCheck(2300);
        $this->runJob();
        $posting = $this->postingOf(AccountingRecordType::Payment, $payment->public_id);
        $this->books->delete((string) $posting->externalId);
        [$adminId, $as] = $this->person([Permission::MoneyAccountingPostingView, Permission::MoneyAccountingPostingRetry]);
        $this->permissions->authorize($adminId, $this->idOf($posting));

        $this->callOperation('POST', '/api/v1/accountingPostings/'.$posting->publicId.'/repost', null, $as)->assertStatus(200);

        $again = $this->postingOf(AccountingRecordType::Payment, $payment->public_id);
        $this->assertSame($posting->publicId, $posting->requestId, 'The first attempt carries the posting\'s id.');
        $this->assertNotSame($posting->requestId, $again->requestId, 'Post again carries a request id of its own.');
        $this->assertSame($again->requestId, end($this->books->tries));
    }

    public function test_nothing_is_tried_or_marked_while_the_plugin_is_not_connected(): void
    {
        $payment = $this->paidByCheck(1100);
        $this->books->connected = false;

        $this->runJob();

        $this->assertNull($this->app->make(AccountingPostings::class)->forRecord($this->plugin->recordId ?? 0, AccountingRecordType::Payment, $payment->public_id));
        $this->books->connected = true;
        $this->runJob();
        $this->assertSame(AccountingPostingState::Posted, $this->postingOf(AccountingRecordType::Payment, $payment->public_id)->state, 'Posted once it is connected.');
    }

    public function test_a_company_s_queued_sales_wait_while_its_switch_is_off_and_are_posted_when_it_is_on_again(): void
    {
        $payment = $this->paidByCheck(1300);
        $postings = $this->app->make(AccountingPostings::class);
        // A sale queued while the company's switch was on, as the job makes its posting.
        $postings->ensure($this->plugin->recordId ?? 0, AccountingRecordType::Payment, $payment->public_id, $payment->received_on, $payment->currency, 1300, $payment->payer_person_id, 'Square');

        $this->runJob();
        $held = $this->postingOf(AccountingRecordType::Payment, $payment->public_id);
        $triedWhileOff = in_array($held->requestId, $this->books->tries, true);
        $this->books->scope = new AccountingScope(['Square' => new \DateTimeImmutable('@0')]);
        $this->runJob();

        $this->assertSame(AccountingPostingState::SwitchOff, $held->state);
        $this->assertFalse($triedWhileOff, 'Nothing of it is posted while the switch is off.');
        $this->assertSame(AccountingPostingState::Posted, $this->postingOf(AccountingRecordType::Payment, $payment->public_id)->state);
    }

    public function test_the_ids_the_books_gave_a_person_are_their_company_s_and_one_id_is_one_person_s(): void
    {
        $this->books->scope = new AccountingScope([], 'company-one');
        $first = $this->paidByCheck(500);
        $this->runJob();
        $kept = $this->app->make(AccountingPostings::class)->payeesOf($this->plugin->recordId ?? 0, 'company-one', $first->payer_person_id);
        $this->books->scope = new AccountingScope([], 'company-two');

        $this->assertArrayHasKey('customer', $kept);
        $this->assertSame([], $this->app->make(AccountingPostings::class)->payeesOf($this->plugin->recordId ?? 0, 'company-two', $first->payer_person_id), 'Another company\'s ids are never used.');
        $other = $this->paidByCheck(600);
        $otherPerson = PublicId::fromText((string) DB::table('people')->where('id', $other->payer_person_id)->value('public_id'));
        $this->assertInstanceOf(PublicId::class, $otherPerson);
        $this->books->scope = new AccountingScope([], 'company-one');
        [$adminId, $as] = $this->person([Permission::MoneyAccountingPostingRetry]);
        $this->permissions->authorize($adminId, $otherPerson);
        $this->callOperation('POST', '/api/v1/people/'.$otherPerson->value.'/accountingPayees', ['type' => 'customer', 'reference' => $kept['customer']['reference'], 'name' => 'Someone'], [...$as, 'Idempotency-Key' => 'payee-'.self::idempotencyKey()])
            ->assertStatus(409)->assertJsonPath('error.code', 'takenByAnother');
    }

    public function test_a_person_s_ids_in_the_books_and_the_clearing_balances_are_listed(): void
    {
        $paid = $this->paidByCheck(400);
        $this->runJob();
        $person = PublicId::fromText((string) DB::table('people')->where('id', $paid->payer_person_id)->value('public_id'));
        $this->assertInstanceOf(PublicId::class, $person);
        [$adminId, $as] = $this->person([Permission::MoneyAccountingPostingView]);
        $this->permissions->authorize($adminId, $person);
        $kept = $this->app->make(AccountingPostings::class)->payeesOf($this->plugin->recordId ?? 0, '', $paid->payer_person_id);

        $payees = $this->callOperation('GET', '/api/v1/people/'.$person->value.'/accountingPayees', headers: $as)->assertStatus(200);
        $this->assertSame([['customer', $kept['customer']['reference'] ?? null]], array_map(static fn (array $line): array => [$line['type'] ?? null, $line['reference'] ?? null], (array) $payees->json('items')), 'The customer the books made for the payer is listed.');
        $this->callOperation('GET', '/api/v1/accountingBalances', headers: $as)->assertStatus(200)->assertJsonPath('items', []);
    }

    public function test_a_vendor_is_not_picked_while_the_plugin_is_connected_to_no_company(): void
    {
        $paid = $this->paidByCheck(300);
        $person = PublicId::fromText((string) DB::table('people')->where('id', $paid->payer_person_id)->value('public_id'));
        $this->assertInstanceOf(PublicId::class, $person);
        [$adminId, $as] = $this->person([Permission::MoneyAccountingPostingRetry]);
        $this->permissions->authorize($adminId, $person);

        $this->callOperation('POST', '/api/v1/people/'.$person->value.'/accountingPayees', ['type' => 'vendor', 'reference' => '58', 'name' => 'Someone'], [...$as, 'Idempotency-Key' => 'payee-none-'.$person->value])
            ->assertStatus(503)->assertJsonPath('error.code', 'unavailable');
    }

    public function test_an_id_another_person_holds_is_never_kept_for_a_second_and_nothing_throws(): void
    {
        $one = $this->paidByCheck(200);
        $two = $this->paidByCheck(250);
        $postings = $this->app->make(AccountingPostings::class);
        $pluginKey = $this->plugin->recordId ?? 0;

        $first = $postings->keepPayeeOf($pluginKey, 'company-race', $one->payer_person_id, AccountingPayeeType::Vendor, '77', 'One');
        $second = DB::transaction(static fn (): bool => $postings->keepPayeeOf($pluginKey, 'company-race', $two->payer_person_id, AccountingPayeeType::Vendor, '77', 'Two'));

        $this->assertTrue($first);
        $this->assertFalse($second, 'As a write at the same moment would find it, the id is another\'s.');
        $this->assertSame($one->payer_person_id, $postings->payeeHolder($pluginKey, 'company-race', AccountingPayeeType::Vendor, '77'));
    }

    public function test_the_postings_task_list_is_the_treasurers(): void
    {
        $taskList = $this->postingsTaskList();

        $this->assertSame(['Accounting postings', ['Treasurer']], [$taskList->name, $taskList->startingRoles]);
    }

    public function test_a_posting_that_needs_a_person_is_a_task_about_its_payer_until_retry_posts_it(): void
    {
        $payment = $this->paidByCheck(1300);
        $this->books->refusals['payment:'.$payment->public_id] = new Refusal(RefusalCode::NeedsPerson, 'Mapping gone.', 'Fault.');
        $this->runJob();
        $posting = $this->postingOf(AccountingRecordType::Payment, $payment->public_id);
        $reader = $this->postingsTaskList()->reader();

        $task = $reader->find($this->idOf($posting));
        $this->assertNotNull($task);
        $this->assertSame(['accountingPosting', $payment->payer_person_id, $posting->updatedAt->getTimestamp()], [$task->type->value, $task->person?->id, $task->since->getTimestamp()]);
        $this->assertContains($posting->publicId, array_map(static fn (TaskDetails $item): string => $item->recordId->value, $reader->list()));
        $answer = Task::of(TaskListKey::AccountingPostings, new TaskState($task, null, null, []), static fn (): bool => true, new TaskDetailsShown(true, true, true));
        $this->assertSame([AccountingRecordType::Payment, $payment->public_id], [$answer->accountingPosting?->recordType, $answer->accountingPosting?->recordId], 'The task answers the record its posting posts, by which the posting log lists it.');

        unset($this->books->refusals['payment:'.$payment->public_id]);
        $retried = $this->app->make(AccountingExport::class)->retry($posting);
        $this->assertInstanceOf(AccountingPostingRow::class, $retried);
        $this->assertSame(AccountingPostingState::Posted, $retried->state);
        $this->assertNull($reader->find($this->idOf($posting)), 'Retry takes it off the list.');
    }

    public function test_a_failed_posting_is_a_task_once_its_wait_is_the_longest_and_one_deleted_there_at_once(): void
    {
        $failing = $this->paidByCheck(1100);
        $this->books->refusals['payment:'.$failing->public_id] = new Refusal(RefusalCode::Unavailable, 'Throttled.', 'A 429.');
        $this->runJob();
        $postings = $this->app->make(AccountingPostings::class);
        $reader = $this->postingsTaskList()->reader();
        $longest = AccountingPostingsTaskList::triesAtLongestWait();
        while (($posting = $this->postingOf(AccountingRecordType::Payment, $failing->public_id))->tries < $longest - 1) {
            $postings->refused($posting, AccountingPostingState::Failed, RefusalCode::Unavailable, 'Throttled.');
        }
        $this->assertNull($reader->find($this->idOf($posting)), 'Not while the job still tries it sooner than the longest wait.');
        $postings->refused($posting, AccountingPostingState::Failed, RefusalCode::Unavailable, 'Throttled.');
        $capped = $this->postingOf(AccountingRecordType::Payment, $failing->public_id);
        $this->assertNotNull($capped->nextTryAt);
        $this->assertSame(AccountingPostings::LONGEST_WAIT_SECONDS, $capped->nextTryAt->getTimestamp() - $capped->updatedAt->getTimestamp(), 'Its wait is the longest.');
        $this->assertNotNull($reader->find($this->idOf($capped)));

        $deleted = $this->paidByCheck(1200);
        $this->books->refusals['payment:'.$deleted->public_id] = new Refusal(RefusalCode::GoneThere, 'Object deleted.', 'Gone.');
        $this->runJob();
        $this->assertNotNull($reader->find($this->idOf($this->postingOf(AccountingRecordType::Payment, $deleted->public_id))));
    }

    /**
     * A payment by check of an invoice of one fee, recorded today.
     *
     * @param  int  $amount  In minor units.
     */
    private function paidByCheck(int $amount): Payment
    {
        $ledger = $this->app->make(LedgerFixture::class);
        $books = $this->app->make(Ledger::class);

        return $this->acting(static function () use ($ledger, $books, $amount): Payment {
            $paid = $books->recordExternalPayment($ledger->invoice(amounts: [$amount]), $ledger->money($amount), LedgerExternalMethod::Check, $ledger->day(0), 'Check 1042', ActedBy::system());
            if (! $paid instanceof Payment) {
                throw new \LogicException('The payment was refused.');
            }

            return $paid;
        });
    }

    /**
     * A posting's id.
     *
     * @param  AccountingPostingRow  $posting  The posting.
     */
    private function idOf(AccountingPostingRow $posting): PublicId
    {
        $id = PublicId::fromText($posting->publicId);
        $this->assertInstanceOf(PublicId::class, $id);

        return $id;
    }

    /**
     * Set a setting as an admin would.
     *
     * @param  string  $name  Its name.
     * @param  string|bool  $value  Its value.
     */
    private function setting(string $name, string|bool $value): void
    {
        $settings = $this->app->make(SettingFixture::class);
        $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), static fn (): array => $settings->set($name, $value));
        // A worker reads the settings afresh as each job begins.
        $this->app->make(StoredSettings::class)->refresh();
    }

    /**
     * Run work as a person, in a transaction.
     *
     * @template T
     *
     * @param  \Closure(): T  $work  The work.
     * @return T
     */
    private function acting(\Closure $work): mixed
    {
        return $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), static fn (): mixed => DB::transaction($work));
    }

    /**
     * Run the job as the scheduler does.
     */
    private function runJob(): void
    {
        $this->app->call([new PostAccountingRecords, 'handle']);
    }

    /**
     * The treasurer's task list of postings to mend.
     */
    private function postingsTaskList(): TaskListDeclaration
    {
        $taskList = $this->app->make(TaskListDeclarations::class)->find(TaskListKey::AccountingPostings);
        $this->assertNotNull($taskList);

        return $taskList;
    }

    /**
     * A record's posting at the plugin.
     *
     * @param  AccountingRecordType  $type  What it is.
     * @param  string  $id  Its id.
     */
    private function postingOf(AccountingRecordType $type, string $id): AccountingPostingRow
    {
        $posting = $this->app->make(AccountingPostings::class)->forRecord($this->plugin->recordId ?? 0, $type, $id);
        $this->assertNotNull($posting);

        return $posting;
    }
}
