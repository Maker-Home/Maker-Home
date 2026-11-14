<?php

declare(strict_types=1);

namespace Tests\Unit\System;

use App\Enums\LogContextKey;
use App\Support\System\AlertHandler;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Repository as Cache;
use Monolog\Level;
use Monolog\Logger;
use Monolog\LogRecord;
use Psr\Clock\ClockInterface;
use Tests\Support\MemoryLogger;
use Tests\Support\StaticSettings;
use Tests\Support\System\RecordingAlerts;
use Tests\TestCase;

/**
 * The alert as a destination (docs/design.md LOG-5): an error is posted with the organization's name, its
 * message and its request, and nothing of its context; an exception by its class and where it was thrown,
 * never its message; a line below error is not; one fault is posted once a window by every handler
 * together, the window a setting; no more than a cap a minute; nothing is posted while no place is set,
 * which production says at error; a refusal pauses every handler for a minute, said once at error; a line
 * logged while it posts is never posted.
 */
final class AlertHandlerTest extends TestCase
{
    private MemoryLogger $logger;

    private RecordingAlerts $alerts;

    private StaticSettings $settings;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->logger = new MemoryLogger;
        $this->alerts = new RecordingAlerts;
        $this->settings = new StaticSettings([
            SystemSettings::ORGANIZATION_NAME => 'Sample Organization',
            SystemSettings::ALERT_TRANSPORT => 'h4Tq9ZsLw2RxK7nVb5McJp',
            SystemSettings::ALERT_PLACE => 'placeholderAlerts',
            SystemSettings::ALERT_REPEAT_SECONDS => SystemSettings::DEFAULT_ALERT_REPEAT_SECONDS,
        ]);
        $this->app->make(Cache::class)->clear();
    }

    public function test_an_error_is_posted_with_its_message_and_request_and_nothing_of_its_context(): void
    {
        $handler = $this->handler();

        $this->assertFalse($handler->handle($this->record(Level::Error, 'The backup failed', ['personId' => 'secretPersonId'], 'reqSampleId')), 'The line passes on.');
        $this->assertFalse($handler->isHandling($this->record(Level::Warning)));
        $handler->handle($this->record(Level::Warning, 'Only a warning'));

        $this->assertCount(1, $this->alerts->posted);
        $text = $this->alerts->posted[0]['text'];
        $this->assertStringStartsWith('Sample Organization: an error was logged at ', $text);
        $this->assertStringEndsWith(' UTC: The backup failed (request reqSampleId)', $text);
        $this->assertStringNotContainsString('secretPersonId', $text);
    }

    public function test_one_fault_is_posted_once_a_window_by_every_handler_together(): void
    {
        $this->travelTo(CarbonImmutable::createFromTimestampUTC(intdiv(time(), 3600) * 3600 + 7200));

        $this->handler()->handle($this->record(Level::Error, 'The same fault'));
        $this->handler()->handle($this->record(Level::Critical, 'The same fault'));
        $this->handler()->handle($this->record(Level::Error, 'Another fault'));
        $this->travel(SystemSettings::DEFAULT_ALERT_REPEAT_SECONDS - 60)->seconds();
        $this->handler()->handle($this->record(Level::Error, 'The same fault'));
        $this->travel(61)->seconds();
        $this->handler()->handle($this->record(Level::Error, 'The same fault'));

        $this->assertCount(3, $this->alerts->posted, 'A fresh handler, as each request and each tick has, posts a fault of the window once.');
        $this->assertStringContainsString('The same fault', $this->alerts->posted[2]['text']);
        $this->assertNotSame($this->alerts->posted[0]['idempotencyKey'], $this->alerts->posted[2]['idempotencyKey']);
    }

    public function test_the_window_is_the_setting(): void
    {
        $this->travelTo(CarbonImmutable::createFromTimestampUTC(intdiv(time(), 3600) * 3600 + 7200));
        $this->settings->set(SystemSettings::ALERT_REPEAT_SECONDS, 120);

        $this->handler()->handle($this->record(Level::Error, 'The same fault'));
        $this->travel(119)->seconds();
        $this->handler()->handle($this->record(Level::Error, 'The same fault'));
        $this->travel(2)->seconds();
        $this->handler()->handle($this->record(Level::Error, 'The same fault'));

        $this->assertCount(2, $this->alerts->posted);
    }

    public function test_a_retry_of_one_fault_in_its_window_carries_the_same_idempotency_key(): void
    {
        $this->travelTo(CarbonImmutable::createFromTimestampUTC(intdiv(time(), 3600) * 3600 + 7200));
        $this->alerts->refusing = true;
        $this->handler()->handle($this->record(Level::Error, 'The same fault'));
        $this->alerts->refusing = false;
        $this->travel(AlertHandler::PAUSE_SECONDS + 1)->seconds();

        $this->handler()->handle($this->record(Level::Error, 'The same fault'));

        $this->assertCount(2, $this->alerts->posted, 'A fault whose post was refused is posted after the pause, after the line that says one was left out.');
        $this->assertStringContainsString('1 error was logged and not alerted', $this->alerts->posted[0]['text']);
        $this->assertSame($this->alerts->tried[0], $this->alerts->posted[1]['idempotencyKey']);
    }

    public function test_no_more_than_the_cap_is_posted_a_minute(): void
    {
        $this->travelTo(CarbonImmutable::createFromTimestampUTC(intdiv(time(), 3600) * 3600 + 7200));

        for ($fault = 0; $fault < AlertHandler::MOST_A_MINUTE + 5; $fault++) {
            $this->handler()->handle($this->record(Level::Error, 'Fault number '.$fault));
        }
        $this->travel(60)->seconds();
        $this->handler()->handle($this->record(Level::Error, 'Fault number '.(AlertHandler::MOST_A_MINUTE + 1)));

        $texts = array_column($this->alerts->posted, 'text');
        $this->assertCount(AlertHandler::MOST_A_MINUTE + 3, $texts);
        $this->assertStringContainsString('more errors are being logged than are alerted; the system faults queue has every one', $texts[AlertHandler::MOST_A_MINUTE], 'The first error past the cap says so, once in the minute.');
        $this->assertStringContainsString('5 errors were logged and not alerted', $texts[AlertHandler::MOST_A_MINUTE + 1]);
        $this->assertStringContainsString('Fault number '.(AlertHandler::MOST_A_MINUTE + 1), $texts[AlertHandler::MOST_A_MINUTE + 2], 'A fault left out by the cap is posted in a later minute.');
    }

    public function test_faults_that_share_a_line_and_name_what_they_are_about_are_one_alert_each(): void
    {
        $this->travelTo(CarbonImmutable::createFromTimestampUTC(intdiv(time(), 3600) * 3600 + 7200));

        $this->handler()->handle($this->record(Level::Error, 'Provider fault', [AlertHandler::ABOUT => 'Sample Mail']));
        $this->handler()->handle($this->record(Level::Error, 'Provider fault', [AlertHandler::ABOUT => 'Sample Chat']));
        $this->handler()->handle($this->record(Level::Error, 'Provider fault', [AlertHandler::ABOUT => 'Sample Chat']));

        $texts = array_column($this->alerts->posted, 'text');
        $this->assertCount(2, $texts, 'One provider\'s fault is still one alert a window.');
        $this->assertStringEndsWith('Provider fault (about Sample Mail)', $texts[0]);
        $this->assertStringEndsWith('Provider fault (about Sample Chat)', $texts[1]);
    }

    public function test_errors_left_out_in_a_pause_are_said_by_the_schedulers_minute_once_posts_go_again(): void
    {
        $this->alerts->refusing = true;
        $this->handler()->handle($this->record(Level::Error, 'The backup failed'));
        $this->handler()->handle($this->record(Level::Error, 'Another fault'));
        $this->handler()->postMissed();
        $this->alerts->refusing = false;
        $this->handler()->postMissed();
        $this->assertCount(0, $this->alerts->posted, 'Nothing is posted while every process waits.');
        $this->travel(AlertHandler::PAUSE_SECONDS + 1)->seconds();

        $this->handler()->postMissed();
        $this->handler()->postMissed();

        $this->assertCount(1, $this->alerts->posted, 'The count is said once.');
        $this->assertStringContainsString('2 errors were logged and not alerted; the system faults queue has every one.', $this->alerts->posted[0]['text']);
    }

    public function test_a_read_that_fails_pauses_this_process_alone(): void
    {
        $failing = $this->handler(failingAlerts: true);

        $failing->handle($this->record(Level::Error, 'First'));
        $this->handler()->handle($this->record(Level::Error, 'Second'));

        $this->assertCount(2, $this->alerts->posted, 'Another process, whose reads work, still posts, and says the error left out.');
        $this->assertStringContainsString('1 error was logged and not alerted', $this->alerts->posted[0]['text']);
        $this->assertStringContainsString('Second', $this->alerts->posted[1]['text']);
        $this->assertCount(1, $this->logger->entries());
    }

    public function test_a_post_waits_for_the_transaction_it_was_logged_in(): void
    {
        $waiting = [];
        $handler = $this->handler(afterTransactions: static function (\Closure $post) use (&$waiting): void {
            $waiting[] = $post;
        });

        $handler->handle($this->record(Level::Error, 'A statement failed'));
        $this->assertSame([], $this->alerts->posted);
        $waiting[0]();

        $this->assertCount(1, $this->alerts->posted);
        $this->assertStringContainsString('A statement failed', $this->alerts->posted[0]['text']);
    }

    public function test_an_exception_is_posted_by_its_class_and_where_it_was_thrown_and_never_its_message(): void
    {
        $handler = $this->handler();
        $thrown = new \RuntimeException('Could not parse sample.person@example.org');

        $handler->handle($this->record(Level::Error, 'Could not parse sample.person@example.org', ['exception' => $thrown]));
        $handler->handle($this->record(Level::Error, 'Could not parse another.person@example.org', ['exception' => $thrown]));

        $this->assertCount(1, $this->alerts->posted, 'The same exception at the same place is one fault, whatever value it failed on.');
        $text = $this->alerts->posted[0]['text'];
        $this->assertStringContainsString('RuntimeException thrown at tests/Unit/System/AlertHandlerTest.php:'.$thrown->getLine(), $text);
        $this->assertStringNotContainsString('example.org', $text);
    }

    public function test_nothing_is_posted_or_said_while_no_place_is_set(): void
    {
        $this->settings->set(SystemSettings::ALERT_PLACE, '');
        $handler = $this->handler();

        $handler->handle($this->record(Level::Error));

        $this->assertSame([], $this->alerts->posted);
        $this->assertSame([], $this->logger->entries());
    }

    public function test_production_says_once_a_window_at_error_that_no_place_is_set(): void
    {
        $this->settings->set(SystemSettings::ALERT_PLACE, '');

        $this->handler(production: true)->handle($this->record(Level::Error, 'First'));
        $this->handler(production: true)->handle($this->record(Level::Error, 'Second'));

        $this->assertSame([], $this->alerts->posted);
        $this->assertCount(1, $this->logger->entries());
        $this->assertSame('error', $this->logger->entries()[0]['level']);
        $this->assertStringContainsString('no alert place is set', $this->logger->entries()[0]['message']);
    }

    public function test_a_refusal_pauses_every_handler_for_a_minute_and_says_so_once_at_error(): void
    {
        $this->alerts->refusing = true;
        $handler = $this->handler();

        $handler->handle($this->record(Level::Error, 'First'));
        $handler->handle($this->record(Level::Error, 'First again'));
        $this->handler()->handle($this->record(Level::Error, 'Second'));
        $this->assertCount(1, $this->alerts->tried, 'Nothing is tried in the pause, by this handler or another.');
        $this->alerts->refusing = false;
        $this->travel(61)->seconds();
        $this->handler()->handle($this->record(Level::Error, 'Third'));

        $this->assertCount(1, $this->logger->entries(), 'Another handler, as another request has, waits out the pause too.');
        $this->assertSame('error', $this->logger->entries()[0]['level']);
        $this->assertStringContainsString('Alerts stopped', $this->logger->entries()[0]['message']);
        $this->assertCount(2, $this->alerts->posted);
        $this->assertStringContainsString('3 errors were logged and not alerted', $this->alerts->posted[0]['text']);
        $this->assertStringContainsString('Third', $this->alerts->posted[1]['text']);
    }

    public function test_an_error_logged_while_an_alert_is_posted_is_not_posted(): void
    {
        $handler = $this->handler();
        $logger = new Logger('testing', [$handler]);
        $this->alerts->faultLog = $logger;

        $logger->error('The first error');

        $this->assertCount(1, $this->alerts->posted, 'The fault logged while posting is not posted.');
        $this->assertStringContainsString('The first error', $this->alerts->posted[0]['text']);
    }

    public function test_settings_that_cannot_be_read_pause_it(): void
    {
        $this->settings = new StaticSettings;
        $handler = $this->handler();

        $handler->handle($this->record(Level::Error));

        $this->assertSame([], $this->alerts->posted);
        $this->assertCount(1, $this->logger->entries());
    }

    /**
     * A new handler, as each request and each scheduler tick makes, over this test's settings, alerts,
     * logger and the one cache they all share.
     *
     * @param  bool  $production  Whether it is a production install.
     * @param  bool  $failingAlerts  Whether making what posts throws, as a read of the transport that fails does.
     * @param  ?\Closure(\Closure(): void): void  $afterTransactions  Holds a post for a transaction; null posts at once.
     */
    private function handler(bool $production = false, bool $failingAlerts = false, ?\Closure $afterTransactions = null): AlertHandler
    {
        $settings = $this->settings;
        $alerts = $this->alerts;
        $logger = $this->logger;
        $cache = $this->app->make(Cache::class);
        $makeAlerts = $failingAlerts
            ? static fn (): RecordingAlerts => throw new \RuntimeException('The transport could not be read.')
            : static fn (): RecordingAlerts => $alerts;

        return new AlertHandler(static fn (): StaticSettings => $settings, $makeAlerts, static fn (): Cache => $cache, $this->app->make(ClockInterface::class), static fn (): MemoryLogger => $logger, $production, $this->app->basePath(), $afterTransactions);
    }

    /**
     * A record at a level.
     *
     * @param  Level  $level  The level.
     * @param  string  $message  Its message.
     * @param  array<string, mixed>  $context  Its named fields.
     * @param  ?string  $requestId  The request the Context names.
     */
    private function record(Level $level, string $message = 'A line', array $context = [], ?string $requestId = null): LogRecord
    {
        return new LogRecord(new \DateTimeImmutable('now'), 'testing', $level, $message, $context, $requestId === null ? [] : [LogContextKey::RequestId->value => $requestId]);
    }
}
