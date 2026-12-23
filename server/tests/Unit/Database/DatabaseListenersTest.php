<?php

declare(strict_types=1);

namespace Tests\Unit\Database;

use App\Listeners\Database\InstallDiskProbe;
use App\Listeners\Database\RecordDeferredSteps;
use Illuminate\Database\Events\MigrationEnded;
use Illuminate\Database\Events\SchemaLoaded;
use Illuminate\Events\Dispatcher;
use Tests\TestCase;

/**
 * Each listener of the database part is registered once, by the part's own service provider.
 *
 * Laravel's event discovery, which would register every class under `app/Listeners` a second time, is off.
 */
final class DatabaseListenersTest extends TestCase
{
    public function test_a_migration_that_ended_has_its_steps_recorded_by_one_listener(): void
    {
        $this->assertSame([RecordDeferredSteps::class], $this->listenersOf(MigrationEnded::class));
    }

    public function test_a_base_file_loaded_has_the_disk_probe_installed_by_one_listener(): void
    {
        $this->assertSame([InstallDiskProbe::class], $this->listenersOf(SchemaLoaded::class));
    }

    /**
     * The listener classes registered for an event, each as many times as it is registered.
     *
     * @param  class-string  $event  The event.
     * @return list<string>
     */
    private function listenersOf(string $event): array
    {
        $events = $this->app->make('events');
        $this->assertInstanceOf(Dispatcher::class, $events);

        $listeners = $events->getRawListeners()[$event] ?? [];

        return array_values(array_filter(is_array($listeners) ? $listeners : [$listeners], 'is_string'));
    }
}
