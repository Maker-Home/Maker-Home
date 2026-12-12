<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Console\Commands\Scheduling\RunScheduledJobCommand;
use App\Contracts\System\Alerts;
use App\Enums\Catalogue\RefusalCode;
use App\Providers\SystemServiceProvider;
use App\Support\Refusal;
use App\Support\System\AlertHandler;
use App\Support\System\AttachAlert;
use App\Support\System\AttachStoredLog;
use App\Support\System\SystemSettings;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Database\QueryException;
use Illuminate\Log\Logger as IlluminateLogger;
use Illuminate\Support\Facades\DB;
use Monolog\Logger;

/**
 * Where an error's alert goes (docs/design.md LOG-5, SLK-6): to the destination the settings name, at the
 * message transport they name, handed to it at once with no message record; nowhere while the destination is
 * not set or the transport carries no posts; one fault logged by two processes is posted once; and the alert
 * is a destination of a web process and of every unattended command, and of no person's command and no
 * test run.
 */
final class ChannelAlertsTest extends NotificationsTestCase
{
    public function test_an_alert_is_posted_to_the_place_set_at_the_transport_set_and_leaves_no_record(): void
    {
        $posting = $this->transport(['carriesChat', 'postsToDestinations']);
        $destination = 'placeholderAlerts'.$this->ids->next()->value;
        $this->settings->set(SystemSettings::ALERT_TRANSPORT, $posting->id->value);
        $this->settings->set(SystemSettings::ALERT_DESTINATION, $destination);
        $messagesBefore = DB::table('messages')->count();

        $this->assertTrue($this->app->make(Alerts::class)->post('Sample: an error was logged', 'alert.sample.'.$this->ids->next()->value));

        $posts = $this->outbox->to($destination);
        $this->assertCount(1, $posts);
        $this->assertTrue($posts[0]->to->isDestination());
        $this->assertSame('Sample: an error was logged', $posts[0]->text);
        $this->assertSame($messagesBefore, DB::table('messages')->count(), 'An alert is no person\'s message.');
    }

    public function test_no_alert_goes_without_a_place_or_by_a_transport_that_does_not_post(): void
    {
        $emailOnly = $this->transport();
        $destination = 'placeholderAlerts'.$this->ids->next()->value;
        $this->settings->set(SystemSettings::ALERT_TRANSPORT, $emailOnly->id->value);

        $this->settings->set(SystemSettings::ALERT_DESTINATION, '');
        $unset = $this->app->make(Alerts::class)->post('An alert', 'alert.'.$this->ids->next()->value);
        $this->settings->set(SystemSettings::ALERT_DESTINATION, $destination);
        $noPosts = $this->app->make(Alerts::class)->post('An alert', 'alert.'.$this->ids->next()->value);

        foreach ([$unset, $noPosts] as $refused) {
            $this->assertInstanceOf(Refusal::class, $refused);
            $this->assertSame(RefusalCode::ChannelUnsupported, $refused->code);
        }
        $this->assertSame([], $this->outbox->carried);
    }

    public function test_an_error_logged_through_the_channel_by_two_fresh_handlers_is_posted_once(): void
    {
        $posting = $this->transport(['carriesChat', 'postsToDestinations']);
        $destination = 'placeholderAlerts'.$this->ids->next()->value;
        $this->settings->set(SystemSettings::ALERT_TRANSPORT, $posting->id->value);
        $this->settings->set(SystemSettings::ALERT_DESTINATION, $destination);
        $this->app->make(Cache::class)->clear();
        $fault = 'A sample fault '.$this->ids->next()->value;

        foreach ([1, 2] as $process) {
            $this->app->forgetInstance(AlertHandler::class);
            $channel = new Logger('process'.$process);
            new AttachAlert($this->app->make(AlertHandler::class))(new IlluminateLogger($channel));
            $channel->error($fault);
        }

        $posts = $this->outbox->to($destination);
        $this->assertCount(1, $posts, 'Two processes, each with its own handler, post one fault once.');
        $this->assertStringContainsString($fault, $posts[0]->text);
    }

    public function test_on_the_database_store_the_guard_holds_though_the_requests_transaction_rolls_back(): void
    {
        $posting = $this->transport(['carriesChat', 'postsToDestinations']);
        $destination = 'placeholderAlerts'.$this->ids->next()->value;
        $this->settings->set(SystemSettings::ALERT_TRANSPORT, $posting->id->value);
        $this->settings->set(SystemSettings::ALERT_DESTINATION, $destination);
        config(['cache.default' => 'database']);
        $fault = 'A sample fault '.$this->ids->next()->value;

        foreach ([1, 2] as $request) {
            $this->app->forgetInstance(AlertHandler::class);
            $handler = $this->app->make(AlertHandler::class);
            DB::beginTransaction();
            try {
                new Logger('request'.$request, [$handler])->error($fault);
            } finally {
                DB::rollBack();
            }
        }

        $this->assertCount(1, $this->outbox->to($destination), 'The first request\'s claim outlived its rollback.');
    }

    public function test_an_error_logged_in_a_transaction_a_failed_statement_aborted_is_posted_once_it_ends(): void
    {
        $posting = $this->transport(['carriesChat', 'postsToDestinations']);
        $destination = 'placeholderAlerts'.$this->ids->next()->value;
        $this->settings->set(SystemSettings::ALERT_TRANSPORT, $posting->id->value);
        $this->settings->set(SystemSettings::ALERT_DESTINATION, $destination);
        $this->app->make(Cache::class)->clear();
        $this->app->forgetInstance(AlertHandler::class);
        $handler = $this->app->make(AlertHandler::class);
        $fault = 'A sample statement fault '.$this->ids->next()->value;

        DB::beginTransaction();
        try {
            try {
                DB::select('SELECT * FROM a_table_that_is_not_there');
            } catch (QueryException) {
                // The transaction is aborted now, as an operation's is after a failed statement.
            }
            new Logger('request', [$handler])->error($fault);
            $this->assertCount(0, $this->outbox->to($destination), 'Nothing is read on the aborted transaction.');
        } finally {
            DB::rollBack();
        }

        $posts = $this->outbox->to($destination);
        $this->assertCount(1, $posts);
        $this->assertStringContainsString($fault, $posts[0]->text);
        $this->assertFalse($this->log->has('error', 'Alerts stopped for '.AlertHandler::PAUSE_SECONDS.' seconds'));
    }

    public function test_on_the_database_store_one_fault_keeps_one_cache_entry_window_after_window(): void
    {
        $posting = $this->transport(['carriesChat', 'postsToDestinations']);
        $destination = 'placeholderAlerts'.$this->ids->next()->value;
        $this->settings->set(SystemSettings::ALERT_TRANSPORT, $posting->id->value);
        $this->settings->set(SystemSettings::ALERT_DESTINATION, $destination);
        config(['cache.default' => 'database']);
        $this->travelTo(now()->startOfHour()->addHours(3));
        $fault = 'A sample repeated fault '.$this->ids->next()->value;
        $entries = static fn (): int => DB::table('cache')->where('key', 'like', '%alert.%')->count();
        $this->app->forgetInstance(AlertHandler::class);
        new Logger('first', [$this->app->make(AlertHandler::class)])->error($fault);
        $before = $entries();

        foreach ([1, 2, 3] as $window) {
            $this->travel(SystemSettings::DEFAULT_ALERT_REPEAT_SECONDS + 1)->seconds();
            $this->app->forgetInstance(AlertHandler::class);
            new Logger('window'.$window, [$this->app->make(AlertHandler::class)])->error($fault);
        }

        $this->assertCount(4, $this->outbox->to($destination), 'Each window posts the fault once.');
        $this->assertSame($before, $entries(), 'The fault\'s entry and the minute\'s count are written again, and no entry is added a window.');
    }

    public function test_the_alert_is_carried_by_web_and_unattended_processes_and_never_by_a_persons_command_or_a_test_run(): void
    {
        $this->assertTrue(SystemServiceProvider::alerted(false, null), 'A web process.');
        foreach (['queue:work', 'schedule:work', 'schedule:run', RunScheduledJobCommand::NAME] as $unattended) {
            $this->assertTrue(SystemServiceProvider::alerted(false, $unattended), $unattended);
        }
        $this->assertFalse(SystemServiceProvider::alerted(false, 'mh:db:upgrade'), 'A person\'s command.');
        $this->assertFalse(SystemServiceProvider::alerted(false, ''), 'artisan with no command.');
        $this->assertFalse(SystemServiceProvider::alerted(true, null), 'A test run.');
        $this->assertFalse(SystemServiceProvider::alerted(true, 'queue:work'), 'A test run.');
    }

    public function test_a_test_runs_log_carries_the_stored_log_and_no_alert(): void
    {
        $channel = (string) config('logging.default');
        $taps = (array) config("logging.channels.{$channel}.tap");

        $this->assertContains(AttachStoredLog::class, $taps);
        $this->assertNotContains(AttachAlert::class, $taps);
    }
}
