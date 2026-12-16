<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Contracts\Notifications\Notifier;
use App\Enums\Catalogue\TaskListKey;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Notifications\Channel;
use App\Enums\Tasks\PostingMode;
use App\Enums\Tasks\TaskRecordType;
use App\Jobs\Tasks\PostTaskListSummaries;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Services\Memberships\MembershipDays;
use App\Services\Notifications\CatalogueNotifier;
use App\Services\Notifications\MessageDelivery;
use App\Services\Notifications\MessageRecords;
use App\Services\Recovery\PaymentsToRecover;
use App\Services\Recovery\RecoveryDailySummary;
use App\Services\Tasks\TaskListSettings;
use App\Services\Tasks\TaskListSummaries;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Notifications\Recipient;
use App\Support\Notifications\TransportDestination;
use App\Support\Refusal;
use App\Support\Tasks\TaskDetails;
use App\Support\Tasks\TaskListDeclarations;
use App\Support\Tasks\TaskListPosting;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Tests\Support\FakeActorContext;
use Tests\Support\Notifications\RecordingTransport;
use Tests\Support\Notifications\TransportOutbox;

/**
 * The daily summary of the task list Payments to recover (docs/design.md PAY-27, QUE-4, SLK-9, P6): for the
 * organization's day before, the cases opened, the cases that need a personal contact now, and the cases
 * recovered with their sum, each worked out when the post is made. It is posted in place of the task list's
 * plain line, once a day to each destination the task list posts its summary to, and names nobody.
 *
 * Each test moves to a day years ahead, a different one for each, so the cases opened and recovered on
 * the day before are the test's own; the cases that need a contact are counted by the task list, which other tests add to.
 */
final class RecoveryDailySummaryTest extends RecoveryTestCase
{
    public function test_the_task_list_names_its_own_summary(): void
    {
        $declared = $this->app->make(TaskListDeclarations::class)->find(TaskListKey::PaymentsToRecover);

        $this->assertNotNull($declared);
        $this->assertInstanceOf(RecoveryDailySummary::class, $declared->summary());
    }

    public function test_cases_opened_and_recovered_are_counted_on_the_day_before_with_their_sum(): void
    {
        $this->travel(1511)->days();
        $paidInOne = $this->ledgerRows->invoice($this->people->person(), [900], InvoiceLineType::Donation, forId: $this->unknownId()->value);
        $this->openCase($paidInOne, null);
        $paidInTwo = $this->ledgerRows->invoice($this->people->person(), [1000], InvoiceLineType::Donation, forId: $this->unknownId()->value);
        $this->openCase($paidInTwo, null);
        $this->openCase($this->ledgerRows->invoice($this->people->person(), [2500], InvoiceLineType::Donation, forId: $this->unknownId()->value), null);

        $this->travel(1)->days();
        $firstDay = $this->valuesToday();
        $this->ledgerRows->pay($paidInOne);
        $this->ledgerRows->pay($paidInTwo, 400);
        $paidToday = $this->valuesToday();
        $this->travel(1)->days();
        $this->ledgerRows->pay($paidInTwo, 600);
        $secondDay = $this->valuesToday();
        $this->travel(1)->days();
        $thirdDay = $this->valuesToday();

        $this->assertNotNull($firstDay);
        $this->assertSame(['3', '0', '$0.00'], [$firstDay['opened'], $firstDay['recovered'], $firstDay['recoveredSum']], 'Three cases opened the day before, and none recovered.');
        $this->assertNotNull($paidToday);
        $this->assertSame('0', $paidToday['recovered'], 'A case recovered today is not of the day before.');
        $this->assertNotNull($secondDay);
        $this->assertSame(['0', '1', '$9.00'], [$secondDay['opened'], $secondDay['recovered'], $secondDay['recoveredSum']], 'The case paid the day before; the one paid in part then and the rest today is not.');
        $this->assertSame((string) $this->casesNeedingContact(), $secondDay['needsContact'], 'The cases that need a contact now are the task list\'s cases.');
        $this->assertNotNull($thirdDay);
        $this->assertSame(['0', '1', '$10.00'], [$thirdDay['opened'], $thirdDay['recovered'], $thirdDay['recoveredSum']], 'The case paid off the day before, with all that was paid of it since it opened.');
    }

    public function test_a_case_is_counted_as_needing_a_contact_from_its_day_for_one(): void
    {
        $this->travel(1733)->days();
        $this->openCase($this->ledgerRows->invoice($this->people->person(), [900], InvoiceLineType::Donation, forId: $this->unknownId()->value), null);
        $this->travel(1)->days();
        $before = $this->valuesToday();
        $this->travel(6)->days();
        $after = $this->valuesToday();

        $this->assertNotNull($before);
        $this->assertNotNull($after);
        $this->assertSame((string) $this->casesNeedingContact(), $after['needsContact']);
        $this->assertSame((int) $before['needsContact'] + 1, (int) $after['needsContact'], 'On its day for a contact, the case is counted.');
    }

    public function test_the_summary_posts_once_a_day_in_place_of_the_plain_line_and_names_nobody(): void
    {
        $this->travel(1957)->days();
        $destination = 'placeholderChannel'.$this->unknownId()->value;
        $outbox = $this->summariesThroughTheRealNotifier();
        $transport = $this->transport();
        $this->postTo(new TransportDestination($transport->id, $destination));
        $payer = $this->people->person();
        $case = $this->openCase($this->ledgerRows->invoice($payer, [900], InvoiceLineType::Donation, forId: $this->unknownId()->value), null);

        $this->travel(1)->days();
        $this->runJob();
        $this->runJob();
        $this->travel(1)->hours();
        $this->runJob();

        $posts = $outbox->to($destination);
        $this->assertCount(1, $posts, 'One post for the destination and the day, however often the job runs.');
        $text = $posts[0]->text;
        $this->assertMatchesRegularExpression('#^Payments to recover, yesterday: 1 new, 0 recovered \(\$0\.00\)\. Need a personal contact now: \d+\. '.preg_quote(self::FRONTEND, '#').'/admin/task-lists/paymentsToRecover$#', $text);
        $origin = 'taskListSummary.'.TaskListKey::PaymentsToRecover->value.'.'.$this->app->make(MembershipDays::class)->today();
        $recipient = Recipient::destination(new TransportDestination($transport->id, $destination));
        $own = MessageDelivery::dedupeKey($origin, RecoveryDailySummary::NOTIFICATION_KEY, $recipient, Channel::ChatChannel);
        $plain = MessageDelivery::dedupeKey($origin, TaskListSummaries::NOTIFICATION_KEY, $recipient, Channel::ChatChannel);
        $recorded = $this->app->make(MessageRecords::class)->findManyByDedupe([$own, $plain]);
        $kept = $recorded[$own] ?? null;
        $this->assertNotNull($kept, 'The post is recorded with its values.');
        foreach ([$text, $kept->parameters] as $said) {
            foreach ([$payer->display_name, $payer->public_id, $case->public_id] as $personal) {
                $this->assertStringNotContainsString($personal, $said, 'The post names nobody.');
            }
            $this->assertStringNotContainsString('@', $said, 'The post carries no email address.');
        }
        $this->assertArrayNotHasKey($plain, $recorded, 'The plain line is not posted beside it.');
    }

    /**
     * The values of the summary posted today, as the task lists' summaries ask them.
     *
     * @return ?array<string, string>
     */
    private function valuesToday(): ?array
    {
        return $this->app->make(RecoveryDailySummary::class)->getValues($this->app->make(MembershipDays::class)->today());
    }

    /**
     * How many cases the task list Payments to recover holds now.
     */
    private function casesNeedingContact(): int
    {
        return count(array_filter($this->app->make(PaymentsToRecover::class)->list(), static fn (TaskDetails $detail): bool => $detail->type === TaskRecordType::RecoveryCase));
    }

    /**
     * Send the task lists' summaries through the real notifier, to transports that keep what they carry.
     */
    private function summariesThroughTheRealNotifier(): TransportOutbox
    {
        $outbox = new TransportOutbox;
        $this->swap(TransportOutbox::class, $outbox);
        $this->swap(Notifier::class, $this->app->make(CatalogueNotifier::class));
        $this->app->forgetInstance(TaskListSummaries::class);

        return $outbox;
    }

    /**
     * Destination a message transport of the test's own that posts to destinations, and put it in use.
     */
    private function transport(): InstalledPlugin
    {
        $abilities = ['carriesChat', 'postsToDestinations'];
        $name = $this->folders->place([...RecordingTransport::placedWith($abilities), 'abilities' => $abilities, 'settings' => [], 'webhook' => null, 'listensTo' => []]);
        $this->swap(PluginFolders::class, new PluginFolders([$this->folders->root, base_path('tests/Support/Integrations/Plugins')], $this->app->make(LoggerInterface::class)));
        $this->app->forgetInstance(PluginRegistry::class);

        return $this->enable($name);
    }

    /**
     * Set Payments to recover to post its daily summary to one destination, and every other task list to post
     * nothing.
     *
     * @param  TransportDestination  $destination  The destination.
     */
    private function postTo(TransportDestination $destination): void
    {
        $settings = $this->app->make(TaskListSettings::class);
        foreach ($this->app->make(TaskListDeclarations::class)->all() as $declaration) {
            $posting = $declaration->key === TaskListKey::PaymentsToRecover ? new TaskListPosting(PostingMode::DailySummary, [$destination]) : TaskListPosting::none();
            $this->assertNotInstanceOf(Refusal::class, DB::transaction(fn (): mixed => $settings->change($settings->of($declaration), null, $posting)));
        }
    }

    /**
     * Run the job that posts the summaries, as the scheduler does, with nobody acting.
     */
    private function runJob(): void
    {
        $this->actors->forget();
        try {
            $this->app->call([new PostTaskListSummaries, 'handle']);
        } finally {
            $this->actors->actAs(FakeActorContext::person());
        }
    }
}
