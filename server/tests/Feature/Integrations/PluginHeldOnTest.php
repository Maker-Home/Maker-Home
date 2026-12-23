<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Enums\Integrations\PluginState;
use App\Services\Integrations\PluginRecords;
use Illuminate\Support\Facades\DB;

/**
 * The one call a write makes before it records something that depends on a plugin: whether the plugin's record says on,
 * read again from the table, only inside the write's transaction (INT-15).
 */
final class PluginHeldOnTest extends IntegrationsTestCase
{
    public function test_a_plugin_is_held_on_only_while_its_record_says_on(): void
    {
        $plugin = $this->enable($this->placePlugin());
        $recordId = (int) $plugin->recordId;
        $records = $this->app->make(PluginRecords::class);

        $this->assertTrue(DB::transaction(static fn (): bool => $records->isOnForTransaction($recordId)));

        $off = $this->enable($this->placePlugin(), PluginState::Off);
        $offId = (int) $off->recordId;
        $this->assertFalse(DB::transaction(static fn (): bool => $records->isOnForTransaction($offId)), 'A plugin that is off is not held on.');
        $missing = (int) DB::table('plugins')->max('id') + 1;
        $this->assertFalse(DB::transaction(static fn (): bool => $records->isOnForTransaction($missing)), 'A record that is not there is not on.');
    }

    public function test_it_is_asked_only_inside_a_transaction(): void
    {
        $plugin = $this->enable($this->placePlugin());

        $this->expectException(\LogicException::class);
        $this->app->make(PluginRecords::class)->isOnForTransaction((int) $plugin->recordId);
    }
}
