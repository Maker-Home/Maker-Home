<?php

declare(strict_types=1);

namespace Tests\Feature\Channels;

use App\Enums\WorkingTable;
use App\Models\Channels\AutomaticChannel;
use Tests\Support\Audit\AuditedModelCensus;

/**
 * The channels part's record passes the audit census (docs/design.md AUD-9, R51), and what its runs keep
 * is working state, on the one list of working tables (D154).
 */
final class ChannelsCensusTest extends ChannelsTestCase
{
    public function test_the_automatic_channel_declares_every_column_and_reference(): void
    {
        $this->assertContains(AutomaticChannel::class, AuditedModelCensus::applicationModels());
        $this->assertSame([], AuditedModelCensus::findings([AutomaticChannel::class]));
    }

    public function test_its_table_has_no_default_and_no_foreign_key_that_acts(): void
    {
        $this->assertContains('automatic_channels', AuditedModelCensus::recordTables());
        $this->assertSame([], AuditedModelCensus::tableFindings(['automatic_channels']));
    }

    public function test_what_its_runs_keep_is_on_the_list_of_working_tables(): void
    {
        $working = array_map(static fn (WorkingTable $table): string => $table->value, WorkingTable::cases());
        foreach (['automatic_channel_additions', 'automatic_channel_refusals', 'channel_sync_marks'] as $table) {
            $this->assertContains($table, $working);
            $this->assertNotContains($table, AuditedModelCensus::recordTables());
        }
    }
}
