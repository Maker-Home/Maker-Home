<?php

declare(strict_types=1);

namespace Tests\Unit\Integrations;

use App\Services\Integrations\ProviderLog;
use App\Support\System\AlertHandler;
use PHPUnit\Framework\TestCase;
use Tests\Support\MemoryLogger;

/**
 * The log a provider is given (docs/design.md SEC-25, SLK-9, R217): every line reaches the core's log as
 * the provider wrote it, and the log handed to one provider names it on each line, in the field the
 * alert reads, whatever the provider put in its own context.
 */
final class ProviderLogTest extends TestCase
{
    public function test_the_log_handed_to_a_provider_names_it_on_every_line(): void
    {
        $core = new MemoryLogger;
        $log = (new ProviderLog($core))->for('Sample Mail');

        $log->error('Could not send to sample.person@example.org', ['messageId' => 'sample-id', AlertHandler::PROVIDER_LINE => 'Another Provider']);
        $log->info('Sent');

        $entries = $core->entries();
        $this->assertSame('Could not send to sample.person@example.org', $entries[0]['message']);
        $this->assertSame(['messageId' => 'sample-id', AlertHandler::PROVIDER_LINE => 'Sample Mail'], $entries[0]['context'], 'A provider cannot name another.');
        $this->assertSame([AlertHandler::PROVIDER_LINE => 'Sample Mail'], $entries[1]['context']);
    }
}
