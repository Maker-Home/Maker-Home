<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\Capabilities\SelfTestOutcome;
use App\Contracts\Capabilities\StorageEntry;
use App\Contracts\Capabilities\StorageInterface;
use App\Contracts\Capabilities\StorageObject;
use App\Enums\Integrations\StorageAbility;
use App\Support\Files\FilesSettings;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;

/**
 * A storage plugin as the core is handed it (docs/design.md INT-11): every call goes through the
 * guard, and an optional call the plugin does not declare is never made. Putting a file and opening one
 * move a whole file, so they are held to the files' own limit, `fileTransferSeconds`, and not to the
 * limit of an ordinary call.
 *
 * Putting an object acts, so a plugin that is history only is refused it; putting one back for a restore
 * is not ({@see putBack()}), since it gives the plugin again only what it already kept. Removing one is not refused
 * there: it carries out the core's own decision that a file is gone, and a plugin winding down must
 * still let a removed file go, or it would keep what a person had removed.
 */
final readonly class GuardedStoragePlugin implements StorageInterface
{
    /**
     * @param  PluginGuard  $guard  The boundary.
     * @param  InstalledPlugin  $plugin  Which plugin it is.
     * @param  StorageInterface  $inner  The plugin itself.
     */
    public function __construct(
        private PluginGuard $guard,
        private InstalledPlugin $plugin,
        private StorageInterface $inner,
    ) {}

    /**
     * The plugin's own test, guarded.
     */
    #[\Override]
    public function selfTest(): SelfTestOutcome|Refusal
    {
        return $this->guard->call($this->plugin, 'storageInterface.selfTest', fn (): SelfTestOutcome|Refusal => $this->inner->selfTest(), static fn (mixed $answer): bool => $answer instanceof SelfTestOutcome);
    }

    /**
     * Keep one object, guarded. An answer whose size or checksum is not what was put is nonsense.
     *
     * @param  StorageObject  $object  The object.
     */
    #[\Override]
    public function put(StorageObject $object): StorageEntry|Refusal
    {
        return $this->guard->refuseActing($this->plugin, 'storageInterface.put') ?? $this->guard->call(
            $this->plugin,
            'storageInterface.put',
            fn (): StorageEntry|Refusal => $this->inner->put($object),
            static fn (mixed $answer): bool => $answer instanceof StorageEntry && $answer->sizeBytes === $object->sizeBytes && $answer->sha256 === $object->sha256,
            FilesSettings::TRANSFER_SECONDS,
        );
    }

    /**
     * Put back an object the plugin already kept, under the location its record names, for a restore,
     * guarded as a put is. A plugin that is history only is not refused it, since it is given again only
     * what it kept before (INT-15); the registry still hands out no plugin that is off.
     *
     * @param  StorageObject  $object  The object, as a backup holds it.
     */
    public function putBack(StorageObject $object): StorageEntry|Refusal
    {
        return $this->guard->call(
            $this->plugin,
            'storageInterface.put',
            fn (): StorageEntry|Refusal => $this->inner->put($object),
            static fn (mixed $answer): bool => $answer instanceof StorageEntry && $answer->sizeBytes === $object->sizeBytes && $answer->sha256 === $object->sha256,
            FilesSettings::TRANSFER_SECONDS,
        );
    }

    /**
     * Give a kept object back, guarded.
     *
     * @param  StorageEntry  $entry  The object.
     */
    #[\Override]
    public function open(StorageEntry $entry): \SplFileObject|Refusal
    {
        return $this->guard->call($this->plugin, 'storageInterface.open', fn (): \SplFileObject|Refusal => $this->inner->open($entry), static fn (mixed $answer): bool => $answer instanceof \SplFileObject, FilesSettings::TRANSFER_SECONDS);
    }

    /**
     * Whether it holds an object, guarded.
     *
     * @param  StorageEntry  $entry  The object.
     */
    #[\Override]
    public function holds(StorageEntry $entry): bool|Refusal
    {
        return $this->guard->call($this->plugin, 'storageInterface.holds', fn (): bool|Refusal => $this->inner->holds($entry), static fn (mixed $answer): bool => is_bool($answer));
    }

    /**
     * Remove a kept object, guarded.
     *
     * @param  StorageEntry  $entry  The object.
     */
    #[\Override]
    public function remove(StorageEntry $entry): true|Refusal
    {
        return $this->guard->call($this->plugin, 'storageInterface.remove', fn (): true|Refusal => $this->inner->remove($entry), static fn (mixed $answer): bool => $answer === true);
    }

    /**
     * The locations it holds, guarded.
     *
     * @param  ?string  $after  The last location of the page before.
     * @param  int  $limit  The most to answer.
     * @return list<string>|Refusal
     *
     * @throws \LogicException When the plugin does not declare that it lists.
     */
    #[\Override]
    public function held(?string $after, int $limit): array|Refusal
    {
        if (! $this->plugin->can(StorageAbility::Lists)) {
            throw new \LogicException("The plugin {$this->plugin->name()} does not declare lists; ask before relying on it.");
        }

        return $this->guard->call(
            $this->plugin,
            'storageInterface.held',
            fn (): array|Refusal => $this->inner->held($after, $limit),
            static fn (mixed $answer): bool => is_array($answer) && array_is_list($answer) && count($answer) <= $limit && array_filter($answer, static fn (mixed $item): bool => ! is_string($item)) === [],
        );
    }
}
