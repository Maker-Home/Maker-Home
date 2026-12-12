<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Enums\Catalogue\Permission;
use App\Enums\MailingLists\ListUnsubscribeWay;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\MessageState;
use App\Http\Requests\ReportRuns\RunReportRequest;
use App\Models\Broadcasts\Broadcast;
use App\Models\MailingLists\MailingList;
use App\Models\Notifications\Message;
use App\Models\People\Person;
use App\Services\Broadcasts\BroadcastResults;
use App\Services\MailingLists\ListSubscriptions;
use App\Services\MailingLists\MailingListRepository;
use App\Services\Memberships\MembershipDays;
use App\Services\Notifications\MessageRecords;
use App\Services\Reports\Messages\ListSizesReport;
use App\Support\MailingLists\MailingListChange;
use App\Support\Notifications\Destination;
use App\Support\Notifications\Recipient;
use App\Support\Refusal;
use App\Support\Reports\ReportQuery;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Broadcasts\BroadcastsTestCase;
use Tests\Support\FakeActorContext;

/**
 * The three reports of messages (docs/design.md REP-4, MSG-3, MSG-4, MSG-8): the broadcasts sent lately with
 * each channel's counts as the broadcast's own results give them; the notifications whose messages bounced
 * or failed in a period, a test and a broadcast's message left out; and each subscribed list's size at the
 * end of each month, with who subscribed and unsubscribed in it, a list retired before the period's end
 * left out.
 *
 * The clock is set to a moment of this test's own, far from where other tests count, and every row is
 * looked for by the name of what this test made.
 */
final class MessageReportsTest extends BroadcastsTestCase
{
    private MembershipDays $days;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->days = $this->app->make(MembershipDays::class);
        $this->travelTo(CarbonImmutable::now('UTC')->addYears(2)->addDays(random_int(1, 1500))->startOfMonth()->addDays(9)->setTime(12, 0));
    }

    public function test_broadcast_results_agree_with_each_broadcast_s_own_and_leave_out_a_send_started_before_the_days_asked(): void
    {
        $list = $this->lists->subscribed();
        $this->lists->subscribedTo($list);
        $this->lists->subscribedTo($list);
        $old = $this->sent($list);
        $this->travel(5)->days();
        $new = $this->sent($list);
        $bounced = $this->messagesOf($new)[0];
        $this->actors->actingAs(FakeActorContext::job('queuedJob:workIncomingWebhooks'), fn (): mixed => DB::transaction(fn (): bool => $this->reported($bounced, MessageState::Bounced)));
        [, $as] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MessagesBroadcastView]);

        $rows = $this->rows($this->runReport('broadcastResults', ['parameters' => ['days' => '2']], $as));

        $results = $this->app->make(BroadcastResults::class)->of([$new])[$new->id][0];
        $this->assertSame([[
            'broadcast' => $new->name,
            'started' => $this->days->today(),
            'channel' => 'Email',
            'recipients' => $results->recipients,
            'waiting' => $results->waiting,
            'sent' => $results->sent,
            'delivered' => $results->delivered,
            'bounced' => $results->bounced,
            'complained' => $results->complained,
            'failed' => $results->failed,
            'unsubscribed' => $results->unsubscribed,
        ]], array_values(array_filter($rows, static fn (array $row): bool => in_array($row['broadcast'], [$old->name, $new->name], true))), 'A send started before the days asked is left out.');
        $this->assertSame([2, 2, 1], [$results->recipients, $results->sent, $results->bounced], 'The counts are the broadcast\'s own.');
    }

    public function test_notifications_not_delivered_count_a_bounced_and_a_failed_message_and_not_a_test_a_broadcast_s_or_a_delivered_one(): void
    {
        $key = 'sample.undelivered'.mb_strtolower(str_replace(['0', '1', '2', '3', '4', '5', '6', '7', '8', '9', '-', '_'], '', $this->ids->next()->value));
        $first = $this->people->person();
        $second = $this->people->person();
        $broadcast = $this->broadcasts->draft([$this->lists->subscribed()]);
        $records = $this->app->make(MessageRecords::class);
        $this->actors->actingAs(FakeActorContext::job('queuedJob:sendNotification'), fn (): bool => DB::transaction(function () use ($records, $key, $first, $second, $broadcast): bool {
            $this->reported($this->message($key, $first), MessageState::Bounced);
            $records->markFailed($this->message($key, $second), null);
            $records->markFailed($this->message($key, $first, test: true), null);
            $records->markFailed($this->message($key, $first, broadcastId: $broadcast->id), null);
            $this->reported($this->message($key, $second), MessageState::Delivered);

            return true;
        }));
        [, $as] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MessagesMessageView]);

        $response = $this->runReport('undeliveredNotifications', ['from' => $this->days->today(), 'to' => $this->days->today(), 'comparePrevious' => true], $as);

        $this->assertSame(
            [['notification' => 'Sample: '.substr($key, 7), 'key' => $key, 'channel' => 'Email', 'messages' => 2, 'people' => 2]],
            array_values(array_filter($this->rows($response), static fn (array $row): bool => $row['key'] === $key)),
            'A key the catalogue does not have is named from its words and kept beside its name.',
        );
        $this->assertStringNotContainsString('@', (string) $response->getContent(), 'No address is named.');
    }

    public function test_notifications_not_delivered_name_a_catalogued_notification_by_its_name_and_a_message_of_none_by_its_label(): void
    {
        $person = $this->people->person();
        $records = $this->app->make(MessageRecords::class);
        $this->actors->actingAs(FakeActorContext::job('queuedJob:sendNotification'), fn (): bool => DB::transaction(function () use ($records, $person): bool {
            $records->markFailed($this->message('board.personalDataExported', $person), null);
            $records->markFailed($this->message(null, $person), null);

            return true;
        }));
        [, $as] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MessagesMessageView]);

        $rows = $this->rows($this->runReport('undeliveredNotifications', ['from' => $this->days->today(), 'to' => $this->days->today()], $as));

        $catalogued = array_values(array_filter($rows, static fn (array $row): bool => $row['key'] === 'board.personalDataExported'));
        $this->assertSame(['Board: personal data exported'], array_column($catalogued, 'notification'), 'A catalogued notification is named by its name.');
        $none = array_values(array_filter($rows, static fn (array $row): bool => $row['key'] === null));
        $this->assertSame(['Not a notification'], array_column($none, 'notification'), 'A message of no notification is named for what it is.');
    }

    public function test_a_list_s_size_follows_an_address_that_left_every_list_and_came_back_and_a_list_retired_before_the_end_is_left_out(): void
    {
        $from = $this->days->today();
        $list = $this->lists->subscribed();
        $retired = $this->lists->subscribed();
        $subscriptions = $this->app->make(ListSubscriptions::class);
        $address = $this->lists->subscribedTo($list);
        $this->lists->subscribedTo($retired, $address);
        $firstMonth = $this->monthEnd();
        $this->travel(1)->months();
        $this->assertTrue($subscriptions->unsubscribe($address, null, ListUnsubscribeWay::Portal));
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(MailingListRepository::class)->change($retired, new MailingListChange(retire: true)));
        $secondMonth = $this->monthEnd();
        $this->travel(1)->months();
        $this->lists->subscribedTo($list, $address);
        [, $as] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MessagesMailingListView]);

        $rows = $this->rows($this->runReport('listSizes', ['from' => $from, 'to' => $this->days->today()], $as));

        $this->assertSame([
            ['list' => $list->name, 'day' => $firstMonth, 'addresses' => 1, 'subscribed' => 1, 'unsubscribed' => 0],
            ['list' => $list->name, 'day' => $secondMonth, 'addresses' => 0, 'subscribed' => 0, 'unsubscribed' => 1],
            ['list' => $list->name, 'day' => $this->days->today(), 'addresses' => 1, 'subscribed' => 1, 'unsubscribed' => 0],
        ], array_values(array_filter($rows, static fn (array $row): bool => in_array($row['list'], [$list->name, $retired->name], true))), 'A list retired before the period\'s end is left out.');
    }

    public function test_list_sizes_cost_the_same_statements_for_five_lists_as_for_one(): void
    {
        $from = $this->days->today();
        $this->lists->subscribedTo($this->lists->subscribed());
        $this->travel(1)->months();
        $report = $this->app->make(ListSizesReport::class);
        $query = new ReportQuery($from, $this->days->today(), CarbonImmutable::now()->toDateTimeImmutable());
        $one = $this->statements(static fn (): int => count($report->rows($query, 10000)));
        foreach (range(1, 4) as $more) {
            $this->lists->subscribedTo($this->lists->subscribed());
        }

        $five = $this->statements(static fn (): int => count($report->rows($query, 10000)));

        $this->assertSame($one, $five);
    }

    /**
     * Call an operation, as the base class does, forgetting the form request of a run after it.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        $response = parent::callOperation($method, $uri, $body, $headers);
        $this->app->forgetInstance(RunReportRequest::class);

        return $response;
    }

    /**
     * A broadcast to a list, sent now and handed over.
     *
     * @param  MailingList  $list  The list.
     */
    private function sent(MailingList $list): Broadcast
    {
        $broadcast = $this->broadcasts->ordered($this->broadcasts->draft([$list]), CarbonImmutable::now());
        $this->tick();
        $this->work($broadcast);

        return $broadcast;
    }

    /**
     * A notification's email recorded for a person.
     *
     * @param  ?string  $key  The notification; null for a message of none.
     * @param  Person  $person  Who it is for.
     * @param  bool  $test  Whether it is a test.
     * @param  ?int  $broadcastId  The broadcast it is a message of, or null.
     */
    private function message(?string $key, Person $person, bool $test = false, ?int $broadcastId = null): Message
    {
        return $this->app->make(MessageRecords::class)->record($key, Recipient::person($person), Channel::Email, new Destination('undelivered-'.$this->ids->next()->value.'@example.org', null, null), [], 'dedupe-'.$this->ids->next()->value, $test, $broadcastId);
    }

    /**
     * Mark what a transport reported about a message, as a delivery report does.
     *
     * @param  Message  $message  The message.
     * @param  MessageState  $state  What was reported.
     */
    private function reported(Message $message, MessageState $state): bool
    {
        $this->app->make(MessageRecords::class)->markReported($message, $state);

        return true;
    }

    /**
     * The last day of this month in the organization's time zone, `Y-m-d`.
     */
    private function monthEnd(): string
    {
        return (new \DateTimeImmutable($this->days->today()))->modify('last day of this month')->format('Y-m-d');
    }

    /**
     * How many statements some work runs.
     *
     * @param  \Closure(): int  $work  The work.
     */
    private function statements(\Closure $work): int
    {
        $count = 0;
        DB::listen(static function () use (&$count): void {
            $count++;
        });
        $before = $count;
        $work();

        return $count - $before;
    }

    /**
     * Run a report through its operation, answered as declared.
     *
     * @param  string  $report  Its key.
     * @param  array<string, mixed>  $body  The period, and anything else asked.
     * @param  array<string, string>  $as  Who runs it.
     * @return TestResponse<Response>
     */
    private function runReport(string $report, array $body, array $as): TestResponse
    {
        $response = $this->callOperation('POST', '/api/v1/reports/'.$report.'/runs', $body, $as)->assertStatus(202);
        $this->assertRespondsAsDeclared($response);
        $this->assertSame('done', $response->json('state'));

        return $response;
    }

    /**
     * A run's rows, each its cells by column.
     *
     * @param  TestResponse<Response>  $response  The run.
     * @return list<array<string, mixed>>
     */
    private function rows(TestResponse $response): array
    {
        return array_map(static fn (array $row): array => array_column((array) $row['cells'], 'value', 'column'), array_values((array) $response->json('result.rows')));
    }
}
