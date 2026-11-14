<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\Capabilities\SelfTestOutcome;
use App\Contracts\Capabilities\StorageEntry;
use App\Contracts\Capabilities\StorageObject;
use App\Contracts\Capabilities\StorageProvider;
use App\Enums\Integrations\StorageProviderAbility;
use App\Support\Files\FilesSettings;
use App\Support\Integrations\InstalledProvider;
use App\Support\Refusal;

/**
 * A storage provider as the core is handed it (docs/design.md INT-11): every call goes through the
 * guard, and an optional call the provider does not declare is never made. Putting a file and opening one
 * move a whole file, so they are held to the files' own limit, `fileTransferSeconds`, and not to the
 * limit of an ordinary call.
 *
 * Putting an object acts, so a provider that is history only is refused it. Removing one is not refused
 * there: it carries out the core's own decision that a file is gone, and a provider winding down must
 * still let a removed file go, or it would keep what a person had removed.
 */
final readonly class GuardedStorageProvider implements StorageProvider
{
    /**
     * @param  ProviderGuard  $guard  The boundary.
     * @param  InstalledProvider  $provider  Which provider it is.
     * @param  StorageProvider  $inner  The provider itself.
     */
    public function __construct(
        private ProviderGuard $guard,
        private InstalledProvider $provider,
        private StorageProvider $inner,
    ) {}

    /**
     * The provider's own test, guarded.
     */
    #[\Override]
    public function selfTest(): SelfTestOutcome|Refusal
    {
        return $this->guard->call($this->provider, 'storageProvider.selfTest', fn (): SelfTestOutcome|Refusal => $this->inner->selfTest(), static fn (mixed $answer): bool => $answer instanceof SelfTestOutcome);
    }

    /**
     * Keep one object, guarded. An answer whose size or checksum is not what was put is nonsense.
     *
     * @param  StorageObject  $object  The object.
     */
    #[\Override]
    public function put(StorageObject $object): StorageEntry|Refusal
    {
        return $this->guard->refuseActing($this->provider, 'storageProvider.put') ?? $this->guard->call(
            $this->provider,
            'storageProvider.put',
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
        return $this->guard->call($this->provider, 'storageProvider.open', fn (): \SplFileObject|Refusal => $this->inner->open($entry), static fn (mixed $answer): bool => $answer instanceof \SplFileObject, FilesSettings::TRANSFER_SECONDS);
    }

    /**
     * Whether it holds an object, guarded.
     *
     * @param  StorageEntry  $entry  The object.
     */
    #[\Override]
    public function holds(StorageEntry $entry): bool|Refusal
    {
        return $this->guard->call($this->provider, 'storageProvider.holds', fn (): bool|Refusal => $this->inner->holds($entry), static fn (mixed $answer): bool => is_bool($answer));
    }

    /**
     * Remove a kept object, guarded.
     *
     * @param  StorageEntry  $entry  The object.
     */
    #[\Override]
    public function remove(StorageEntry $entry): true|Refusal
    {
        return $this->guard->call($this->provider, 'storageProvider.remove', fn (): true|Refusal => $this->inner->remove($entry), static fn (mixed $answer): bool => $answer === true);
    }

    /**
     * The locations it holds, guarded.
     *
     * @param  ?string  $after  The last location of the page before.
     * @param  int  $limit  The most to answer.
     * @return list<string>|Refusal
     *
     * @throws \LogicException When the provider does not declare that it lists.
     */
    #[\Override]
    public function held(?string $after, int $limit): array|Refusal
    {
        if (! $this->provider->can(StorageProviderAbility::Lists)) {
            throw new \LogicException("The provider {$this->provider->name()} does not declare lists; ask before relying on it.");
        }

        return $this->guard->call(
            $this->provider,
            'storageProvider.held',
            fn (): array|Refusal => $this->inner->held($after, $limit),
            static fn (mixed $answer): bool => is_array($answer) && array_is_list($answer) && count($answer) <= $limit && array_filter($answer, static fn (mixed $item): bool => ! is_string($item)) === [],
        );
    }
}
