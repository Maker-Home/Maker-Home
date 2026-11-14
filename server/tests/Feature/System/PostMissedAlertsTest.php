<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use App\Contracts\SettingsReader;
use App\Contracts\System\Alerts;
use App\Jobs\System\PostMissedAlerts;
use App\Support\SettingDeclarations;
use App\Support\System\AlertHandler;
use App\Support\System\SystemSettings;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Monolog\Level;
use Monolog\LogRecord;
use Tests\Support\StaticSettings;
use Tests\Support\System\RecordingAlerts;
use Tests\TestCase;

/**
 * The scheduler's minute says the errors left out (docs/design.md LOG-5): the job is scheduled every
 * minute, and run as the tick runs it, after a post the transport refused, it posts how many errors were
 * logged and not alerted at the alert place, with no further error to carry it.
 */
final class PostMissedAlertsTest extends TestCase
{
    public function test_the_job_is_scheduled_every_minute(): void
    {
        $events = array_values(array_filter($this->app->make(Schedule::class)->events(), static fn (Event $event): bool => $event->description === PostMissedAlerts::class));

        $this->assertCount(1, $events);
        $this->assertSame('* * * * *', $events[0]->expression);
    }

    public function test_run_after_a_refused_post_it_says_the_error_left_out_at_the_alert_place(): void
    {
        $values = [];
        foreach ($this->app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $values[$name] = $declaration->default;
        }
        $this->app->instance(SettingsReader::class, new StaticSettings([...$values, SystemSettings::ORGANIZATION_NAME => 'Sample Organization', SystemSettings::ALERT_TRANSPORT => 'h4Tq9ZsLw2RxK7nVb5McJp', SystemSettings::ALERT_PLACE => 'placeholderAlerts']));
        $alerts = new RecordingAlerts;
        $alerts->refusing = true;
        $this->app->instance(Alerts::class, $alerts);
        $this->app->forgetInstance(AlertHandler::class);
        $this->app->make(AlertHandler::class)->handle(new LogRecord(new \DateTimeImmutable('now'), 'testing', Level::Error, 'A fault that happens once'));
        $alerts->refusing = false;
        $this->travel(AlertHandler::PAUSE_SECONDS + 1)->seconds();
        $this->app->forgetInstance(AlertHandler::class);

        $this->app->call([new PostMissedAlerts, 'handle']);

        $this->assertSame(['Sample Organization: 1 error was logged and not alerted; the system faults queue has every one.'], array_column($alerts->posted, 'text'));
    }
}
