<?php

declare(strict_types=1);

namespace Tests\Unit\System;

use App\Services\Audit\WorkingStore;
use App\Services\System\StoredLog;
use App\Support\Api\CursorPager;
use App\Support\PublicIdGenerator;
use App\Support\System\StoredLogHandler;
use App\Support\System\SystemSettings;
use Illuminate\Database\ConnectionResolverInterface;
use Monolog\Level;
use Monolog\LogRecord;
use Psr\Clock\ClockInterface;
use Tests\Support\MemoryLogger;
use Tests\Support\StaticSettings;
use Tests\TestCase;

/**
 * The stored log as a destination (docs/design.md LOG-4): it takes the lines at or above its level,
 * always lets a line pass on, and when keeping one fails it stops trying for a minute rather than fail
 * the work that logged it, and says so once on the configured destination. A unit run has no database,
 * so every write here fails.
 */
final class StoredLogHandlerTest extends TestCase
{
    private MemoryLogger $logger;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->logger = new MemoryLogger;
    }

    public function test_a_line_below_the_level_is_not_taken_and_one_at_it_is(): void
    {
        $handler = $this->handler(new StaticSettings([SystemSettings::STORED_LOG_LEVEL => 'warning']));

        $this->assertFalse($handler->isHandling($this->record(Level::Info)));
        $this->assertTrue($handler->isHandling($this->record(Level::Warning)));
        $this->assertTrue($handler->isHandling($this->record(Level::Critical)));
    }

    public function test_a_failed_write_never_fails_the_caller_and_pauses_the_stored_log_for_a_minute(): void
    {
        $handler = $this->handler(new StaticSettings([SystemSettings::STORED_LOG_LEVEL => 'debug']));

        $this->assertFalse($handler->handle($this->record(Level::Error)), 'The line passes on to the configured destination.');
        $this->assertFalse($handler->isHandling($this->record(Level::Error)));
        $this->assertFalse($handler->handle($this->record(Level::Error)));
        $this->assertCount(1, $this->logger->entries(), 'One warning a pause, on the configured destination.');
        $this->assertSame('warning', $this->logger->entries()[0]['level']);
        $this->assertStringContainsString('stopped keeping lines', $this->logger->entries()[0]['message']);
        $this->assertNotSame('', $this->logger->entries()[0]['context']['cause']);
        $this->travel(61)->seconds();
        $this->assertTrue($handler->isHandling($this->record(Level::Error)));
    }

    public function test_settings_that_cannot_be_read_pause_it_too(): void
    {
        $handler = $this->handler(new StaticSettings);

        $this->assertFalse($handler->isHandling($this->record(Level::Error)));
        $this->assertCount(1, $this->logger->entries());
    }

    /**
     * A handler on the given settings, over a stored log whose database is not there.
     *
     * @param  StaticSettings  $settings  The settings.
     */
    private function handler(StaticSettings $settings): StoredLogHandler
    {
        $store = new WorkingStore($this->app->make(ConnectionResolverInterface::class));
        $clock = $this->app->make(ClockInterface::class);

        $log = new StoredLog($store, $store, $this->app->make(CursorPager::class), $clock, $this->app->make(PublicIdGenerator::class));

        $logger = $this->logger;

        return new StoredLogHandler(static fn (): StaticSettings => $settings, static fn (): StoredLog => $log, $clock, static fn (): MemoryLogger => $logger);
    }

    /**
     * A record at a level.
     *
     * @param  Level  $level  The level.
     */
    private function record(Level $level): LogRecord
    {
        return new LogRecord(new \DateTimeImmutable('now'), 'testing', $level, 'A line');
    }
}
