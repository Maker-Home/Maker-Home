<?php

declare(strict_types=1);

namespace Tests\Unit\System;

use App\Enums\LogContextKey;
use App\Support\System\AlertHandler;
use App\Support\System\SystemSettings;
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
 * message and its request, and nothing of its context; a line below error is not; one message is posted
 * once a quarter of an hour; nothing is posted while no place is set; a refusal pauses it for a minute,
 * said once on the configured destination; a line logged while it posts is never posted.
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
        ]);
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

    public function test_one_message_is_posted_once_a_quarter_of_an_hour(): void
    {
        $handler = $this->handler();

        $handler->handle($this->record(Level::Error, 'The same fault'));
        $handler->handle($this->record(Level::Critical, 'The same fault'));
        $handler->handle($this->record(Level::Error, 'Another fault'));
        $this->travel(AlertHandler::REPEAT_SECONDS + 1)->seconds();
        $handler->handle($this->record(Level::Error, 'The same fault'));

        $this->assertSame(3, count($this->alerts->posted));
        $this->assertNotSame($this->alerts->posted[0]['idempotencyKey'], $this->alerts->posted[2]['idempotencyKey']);
    }

    public function test_nothing_is_posted_or_said_while_no_place_is_set(): void
    {
        $this->settings->set(SystemSettings::ALERT_PLACE, '');
        $handler = $this->handler();

        $handler->handle($this->record(Level::Error));

        $this->assertSame([], $this->alerts->posted);
        $this->assertSame([], $this->logger->entries());
    }

    public function test_a_refusal_pauses_it_for_a_minute_and_says_so_once(): void
    {
        $this->alerts->refusing = true;
        $handler = $this->handler();

        $handler->handle($this->record(Level::Error, 'First'));
        $this->assertFalse($handler->isHandling($this->record(Level::Error)));
        $handler->handle($this->record(Level::Error, 'Second'));
        $this->alerts->refusing = false;
        $this->travel(61)->seconds();
        $handler->handle($this->record(Level::Error, 'Third'));

        $this->assertCount(1, $this->logger->entries());
        $this->assertSame('warning', $this->logger->entries()[0]['level']);
        $this->assertStringContainsString('Alerts stopped', $this->logger->entries()[0]['message']);
        $this->assertCount(1, $this->alerts->posted);
        $this->assertStringContainsString('Third', $this->alerts->posted[0]['text']);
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
     * A handler over this test's settings, alerts and logger.
     */
    private function handler(): AlertHandler
    {
        $settings = $this->settings;
        $alerts = $this->alerts;
        $logger = $this->logger;

        return new AlertHandler(static fn (): StaticSettings => $settings, static fn (): RecordingAlerts => $alerts, $this->app->make(ClockInterface::class), static fn (): MemoryLogger => $logger);
    }

    /**
     * A record at a level.
     *
     * @param  Level  $level  The level.
     * @param  string  $message  Its message.
     * @param  array<string, string>  $context  Its named fields.
     * @param  ?string  $requestId  The request the Context names.
     */
    private function record(Level $level, string $message = 'A line', array $context = [], ?string $requestId = null): LogRecord
    {
        return new LogRecord(new \DateTimeImmutable('now'), 'testing', $level, $message, $context, $requestId === null ? [] : [LogContextKey::RequestId->value => $requestId]);
    }
}
