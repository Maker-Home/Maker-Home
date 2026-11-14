<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Contracts\System\Alerts;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;
use App\Support\System\AttachAlert;
use App\Support\System\AttachStoredLog;
use App\Support\System\SystemSettings;
use Illuminate\Support\Facades\DB;

/**
 * Where an error's alert goes (docs/design.md LOG-5, SLK-6): to the shared place the settings name, at the
 * message transport they name, handed to it at once with no message record; nowhere while the place is
 * not set or the transport carries no posts; and the alert is no destination of a test run's log.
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

    public function test_a_test_runs_log_carries_the_stored_log_and_no_alert(): void
    {
        $channel = (string) config('logging.default');
        $taps = (array) config("logging.channels.{$channel}.tap");

        $this->assertContains(AttachStoredLog::class, $taps);
        $this->assertNotContains(AttachAlert::class, $taps);
    }
}
