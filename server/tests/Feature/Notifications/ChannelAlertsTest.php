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
use Illuminate\Log\Logger as IlluminateLogger;
use Illuminate\Support\Facades\DB;
use Monolog\Logger;

/**
 * Where an error's alert goes (docs/design.md LOG-5, SLK-6): to the shared place the settings name, at the
 * message transport they name, handed to it at once with no message record; nowhere while the place is
 * not set or the transport carries no posts; one fault logged by two processes is posted once; and the alert
 * is a destination of a web process and of every unattended command, and of no person's command and no
 * test run.
 */
final class ChannelAlertsTest extends NotificationsTestCase
{
    public function test_an_alert_is_posted_to_the_place_set_at_the_transport_set_and_leaves_no_record(): void
    {
        $posting = $this->transport(['carriesChat', 'toSharedPlace']);
        $place = 'placeholderAlerts'.$this->ids->next()->value;
        $this->settings->set(SystemSettings::ALERT_TRANSPORT, $posting->id->value);
        $this->settings->set(SystemSettings::ALERT_PLACE, $place);
        $messagesBefore = DB::table('messages')->count();

        $this->assertTrue($this->app->make(Alerts::class)->post('Sample: an error was logged', 'alert.sample.'.$this->ids->next()->value));

        $posts = $this->outbox->to($place);
        $this->assertCount(1, $posts);
        $this->assertTrue($posts[0]->to->isPlace());
        $this->assertSame('Sample: an error was logged', $posts[0]->text);
        $this->assertSame($messagesBefore, DB::table('messages')->count(), 'An alert is no person\'s message.');
    }

    public function test_no_alert_goes_without_a_place_or_by_a_transport_that_does_not_post(): void
    {
        $emailOnly = $this->transport();
        $place = 'placeholderAlerts'.$this->ids->next()->value;
        $this->settings->set(SystemSettings::ALERT_TRANSPORT, $emailOnly->id->value);

        $this->settings->set(SystemSettings::ALERT_PLACE, '');
        $unset = $this->app->make(Alerts::class)->post('An alert', 'alert.'.$this->ids->next()->value);
        $this->settings->set(SystemSettings::ALERT_PLACE, $place);
        $noPosts = $this->app->make(Alerts::class)->post('An alert', 'alert.'.$this->ids->next()->value);

        foreach ([$unset, $noPosts] as $refused) {
            $this->assertInstanceOf(Refusal::class, $refused);
            $this->assertSame(RefusalCode::NoWorkingChannel, $refused->code);
        }
        $this->assertSame([], $this->outbox->carried);
    }

    public function test_an_error_logged_through_the_channel_by_two_fresh_handlers_is_posted_once(): void
    {
        $posting = $this->transport(['carriesChat', 'toSharedPlace']);
        $place = 'placeholderAlerts'.$this->ids->next()->value;
        $this->settings->set(SystemSettings::ALERT_TRANSPORT, $posting->id->value);
        $this->settings->set(SystemSettings::ALERT_PLACE, $place);
        $this->app->make(Cache::class)->clear();
        $fault = 'A sample fault '.$this->ids->next()->value;

        foreach ([1, 2] as $process) {
            $this->app->forgetInstance(AlertHandler::class);
            $channel = new Logger('process'.$process);
            new AttachAlert($this->app->make(AlertHandler::class))(new IlluminateLogger($channel));
            $channel->error($fault);
        }

        $posts = $this->outbox->to($place);
        $this->assertCount(1, $posts, 'Two processes, each with its own handler, post one fault once.');
        $this->assertStringContainsString($fault, $posts[0]->text);
    }

    public function test_on_the_database_store_the_guard_holds_though_the_requests_transaction_rolls_back(): void
    {
        $posting = $this->transport(['carriesChat', 'toSharedPlace']);
        $place = 'placeholderAlerts'.$this->ids->next()->value;
        $this->settings->set(SystemSettings::ALERT_TRANSPORT, $posting->id->value);
        $this->settings->set(SystemSettings::ALERT_PLACE, $place);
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

        $this->assertCount(1, $this->outbox->to($place), 'The first request\'s claim outlived its rollback.');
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
