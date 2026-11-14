<?php

declare(strict_types=1);

namespace Tests\Support\Files;

use App\Contracts\Capabilities\SelfTestOutcome;
use App\Contracts\Capabilities\StorageEntry;
use App\Contracts\Capabilities\StorageInterface;
use App\Contracts\Capabilities\StorageObject;
use App\Support\Refusal;

/**
 * A storage plugin that does what the plugin it wraps does, and notes, at each put, whether the file it
 * is handed can be found in a folder by the name it was opened under, for a test of what a process
 * killed during a put would leave there.
 */
final class WatchingStoragePlugin implements StorageInterface
{
    /** @var list<bool> Whether each file put stood under a name, in the order put. */
    public array $named = [];

    /**
     * @param  StorageInterface  $inner  The plugin it wraps.
     */
    public function __construct(private readonly StorageInterface $inner) {}

    /**
     * As the plugin it wraps.
     */
    #[\Override]
    public function selfTest(): SelfTestOutcome|Refusal
    {
        return $this->inner->selfTest();
    }

    /**
     * Note whether the file stands under a name, then put it.
     *
     * @param  StorageObject  $object  The object.
     */
    #[\Override]
    public function put(StorageObject $object): StorageEntry|Refusal
    {
        $path = $object->content->getPathname();
        $this->named[] = $path !== '' && file_exists($path);

        return $this->inner->put($object);
    }

    /**
     * As the plugin it wraps.
     *
     * @param  StorageEntry  $entry  The object.
     */
    #[\Override]
    public function open(StorageEntry $entry): \SplFileObject|Refusal
    {
        return $this->inner->open($entry);
    }

    /**
     * As the plugin it wraps.
     *
     * @param  StorageEntry  $entry  The object.
     */
    #[\Override]
    public function holds(StorageEntry $entry): bool|Refusal
    {
        return $this->inner->holds($entry);
    }

    /**
     * As the plugin it wraps.
     *
     * @param  StorageEntry  $entry  The object.
     */
    #[\Override]
    public function remove(StorageEntry $entry): true|Refusal
    {
        return $this->inner->remove($entry);
    }

    /**
     * As the plugin it wraps.
     *
     * @param  ?string  $after  The last location of the page before.
     * @param  int  $limit  The most to answer.
     * @return list<string>|Refusal
     */
    #[\Override]
    public function held(?string $after, int $limit): array|Refusal
    {
        return $this->inner->held($after, $limit);
    }
}
