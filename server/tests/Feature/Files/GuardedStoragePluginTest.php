<?php

declare(strict_types=1);

namespace Tests\Feature\Files;

use App\Contracts\Capabilities\StorageEntry;
use App\Contracts\Capabilities\StorageObject;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\PluginState;
use App\Enums\Integrations\PluginWork;
use App\Services\Integrations\GuardedStoragePlugin;
use App\Services\Integrations\PluginGuard;
use App\Services\Integrations\PluginRegistry;
use App\Support\Files\FilesSettings;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Integrations\IntegrationSettings;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Tests\Support\Files\ScriptedStoragePlugin;

/**
 * A storage plugin as the core is handed it (docs/design.md INT-11, INT-15): the registry hands one out
 * for the capability, guarded; putting and opening a file are held to the files' own limit and every
 * other call to the ordinary one; an answer to a put that is not what was put is nonsense; a plugin kept
 * for history is refused a put and still removes; and a call to listing is never made of a plugin that
 * does not declare it.
 */
final class GuardedStoragePluginTest extends FilesTestCase
{
    public function test_the_registry_hands_out_a_storage_plugin_guarded_and_nothing_else_as_one(): void
    {
        $registry = $this->app->make(PluginRegistry::class);

        $handed = $registry->storagePlugin($this->storage);
        $listed = $registry->ofCapability(Capability::StorageInterface);

        $this->assertInstanceOf(GuardedStoragePlugin::class, $handed);
        $this->assertContains($this->storage->name(), array_map(static fn (InstalledPlugin $plugin): string => $plugin->name(), $listed));
        $this->assertSame('1', Capability::StorageInterface->contractVersion());
    }

    public function test_putting_and_opening_are_held_to_the_files_own_limit_and_every_other_call_to_the_ordinary_one(): void
    {
        $this->assertSame([30, 600], [$this->settings->integer(IntegrationSettings::CALL_SECONDS), $this->settings->integer(FilesSettings::TRANSFER_SECONDS)]);
        $this->travelTo(now()->utc()->startOfSecond());
        $seconds = 120;
        $guarded = $this->guarded(function () use (&$seconds): void {
            $this->travel($seconds)->seconds();
        });

        $entry = DB::transaction(fn (): StorageEntry|Refusal => $guarded->put($this->object('ab/slow', 'bytes')));
        $this->assertInstanceOf(StorageEntry::class, $entry, 'A put of two minutes is answered, not refused as a call past its limit.');
        $opened = $guarded->open($entry);
        $holds = $guarded->holds($entry);
        $seconds = 700;
        $tooSlow = DB::transaction(fn (): StorageEntry|Refusal => $guarded->put($this->object('ab/slower', 'bytes')));

        $this->assertInstanceOf(\SplFileObject::class, $opened);
        $this->assertInstanceOf(Refusal::class, $holds, 'Asking whether it holds a file is an ordinary call, held to the ordinary limit.');
        $this->assertInstanceOf(Refusal::class, $tooSlow, 'A put past the files\' own limit is refused.');
        $this->assertSame(RefusalCode::Unavailable, $tooSlow->code);
    }

    public function test_a_put_answered_with_other_bytes_than_were_put_is_nonsense(): void
    {
        $inner = new ScriptedStoragePlugin(static function (): void {});
        $inner->answersOtherBytes = true;
        $guarded = new GuardedStoragePlugin($this->app->make(PluginGuard::class), $this->storage, $inner);

        $put = DB::transaction(fn (): StorageEntry|Refusal => $guarded->put($this->object('ab/other', 'bytes')));

        $this->assertInstanceOf(Refusal::class, $put);
        $this->assertSame(RefusalCode::Unavailable, $put->code);
    }

    public function test_a_plugin_kept_for_history_is_refused_a_put_and_still_removes(): void
    {
        $second = $this->placeStorage($this->newFolder('second'));
        $this->settings->set(FilesSettings::PLUGIN, $second->id->value);
        $entry = DB::transaction(fn (): StorageEntry|Refusal => $this->guarded(static function (): void {})->put($this->object('ab/kept', 'bytes')));
        $this->assertInstanceOf(StorageEntry::class, $entry);
        $historyOnly = $this->changeState($this->storage, PluginState::HistoryOnly);
        $this->assertInstanceOf(InstalledPlugin::class, $historyOnly);
        $inner = new ScriptedStoragePlugin(static function (): void {});
        $this->assertInstanceOf(StorageEntry::class, $inner->put($this->object('ab/kept', 'bytes')));
        $guarded = new GuardedStoragePlugin($this->app->make(PluginGuard::class), $historyOnly, $inner);

        $put = $guarded->put($this->object('ab/new', 'bytes'));
        $removed = $guarded->remove($entry);
        $handedForNew = $this->app->make(PluginRegistry::class)->storagePlugin($historyOnly);
        $handedForThePast = $this->app->make(PluginRegistry::class)->storagePlugin($historyOnly, PluginWork::Past);

        $this->assertInstanceOf(Refusal::class, $put);
        $this->assertStringContainsString('history only', $put->message);
        $this->assertTrue($removed);
        $this->assertInstanceOf(Refusal::class, $handedForNew);
        $this->assertInstanceOf(GuardedStoragePlugin::class, $handedForThePast);
    }

    public function test_listing_is_never_asked_of_a_plugin_that_does_not_declare_it(): void
    {
        $unlisting = $this->placeStorage($this->newFolder('unlisting'), ['abilities' => []]);
        $guarded = new GuardedStoragePlugin($this->app->make(PluginGuard::class), $unlisting, new ScriptedStoragePlugin(static function (): void {}));
        $listing = $this->guarded(static function (): void {});

        $this->assertSame([], $listing->held(null, 10));
        $this->expectException(\LogicException::class);
        $guarded->held(null, 10);
    }

    /**
     * The test's store, as installed, guarded around a scripted plugin.
     *
     * @param  \Closure(): void  $before  Run before every call.
     */
    private function guarded(\Closure $before): GuardedStoragePlugin
    {
        return new GuardedStoragePlugin($this->app->make(PluginGuard::class), $this->installed($this->storage->name()), new ScriptedStoragePlugin($before));
    }

    /**
     * An object of some bytes.
     *
     * @param  string  $name  Its name.
     * @param  string  $bytes  What it holds.
     */
    private function object(string $name, string $bytes): StorageObject
    {
        return new StorageObject($name, $this->stream($bytes), strlen($bytes), hash('sha256', $bytes));
    }
}
