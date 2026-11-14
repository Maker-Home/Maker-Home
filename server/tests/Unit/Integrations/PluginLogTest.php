<?php

declare(strict_types=1);

namespace Tests\Unit\Integrations;

use App\Services\Integrations\PluginLog;
use App\Support\System\AlertHandler;
use PHPUnit\Framework\TestCase;
use Tests\Support\MemoryLogger;

/**
 * The log a plugin is given (docs/design.md SEC-25, SLK-9, R217): every line reaches the core's log as
 * the plugin wrote it, and the log handed to one plugin names it on each line, in the field the
 * alert reads, whatever the plugin put in its own context.
 */
final class PluginLogTest extends TestCase
{
    public function test_the_log_handed_to_a_plugin_names_it_on_every_line(): void
    {
        $core = new MemoryLogger;
        $log = (new PluginLog($core))->for('Sample Mail');

        $log->error('Could not send to sample.person@example.org', ['messageId' => 'sample-id', AlertHandler::PLUGIN_LINE => 'Another Plugin']);
        $log->info('Sent');

        $entries = $core->entries();
        $this->assertSame('Could not send to sample.person@example.org', $entries[0]['message']);
        $this->assertSame(['messageId' => 'sample-id', AlertHandler::PLUGIN_LINE => 'Sample Mail'], $entries[0]['context'], 'A plugin cannot name another.');
        $this->assertSame([AlertHandler::PLUGIN_LINE => 'Sample Mail'], $entries[1]['context']);
    }
}
