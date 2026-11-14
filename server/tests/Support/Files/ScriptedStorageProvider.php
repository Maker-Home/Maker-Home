<?php

declare(strict_types=1);

namespace Tests\Support\Files;

use App\Contracts\Capabilities\SelfTestOutcome;
use App\Contracts\Capabilities\StorageEntry;
use App\Contracts\Capabilities\StorageObject;
use App\Contracts\Capabilities\StorageProvider;
use App\Support\Refusal;
use Closure;
use Tests\Support\Integrations\FakeStorageProvider;

/**
 * A storage provider that does what the fake does after a step the test gives, run before every call
 * (moving the clock, so a call takes as long as the test says), and that can be told to answer a put
 * with an entry that is not what it was given.
 */
final class ScriptedStorageProvider implements StorageProvider
{
    /** Whether a put answers with another checksum than it was given. */
    public bool $answersOtherBytes = false;

    /** What it keeps. */
    private readonly FakeStorageProvider $inner;

    /**
     * @param  Closure(): void  $before  Run before every call.
     */
    public function __construct(private readonly Closure $before)
    {
        $this->inner = new FakeStorageProvider;
    }

    /**
     * As the fake.
     */
    #[\Override]
    public function selfTest(): SelfTestOutcome
    {
        ($this->before)();

        return $this->inner->selfTest();
    }

    /**
     * As the fake, or with another checksum.
     *
     * @param  StorageObject  $object  The object.
     */
    #[\Override]
    public function put(StorageObject $object): StorageEntry|Refusal
    {
        ($this->before)();
        $entry = $this->inner->put($object);

        return $this->answersOtherBytes && $entry instanceof StorageEntry ? new StorageEntry($entry->location, $entry->sizeBytes, hash('sha256', 'other bytes')) : $entry;
    }

    /**
     * As the fake.
     *
     * @param  StorageEntry  $entry  The object.
     */
    #[\Override]
    public function open(StorageEntry $entry): \SplFileObject|Refusal
    {
        ($this->before)();

        return $this->inner->open($entry);
    }

    /**
     * As the fake.
     *
     * @param  StorageEntry  $entry  The object.
     */
    #[\Override]
    public function holds(StorageEntry $entry): bool|Refusal
    {
        ($this->before)();

        return $this->inner->holds($entry);
    }

    /**
     * As the fake.
     *
     * @param  StorageEntry  $entry  The object.
     */
    #[\Override]
    public function remove(StorageEntry $entry): true|Refusal
    {
        ($this->before)();

        return $this->inner->remove($entry);
    }

    /**
     * As the fake.
     *
     * @param  ?string  $after  The last location of the page before.
     * @param  int  $limit  The most to answer.
     * @return list<string>
     */
    #[\Override]
    public function held(?string $after, int $limit): array
    {
        ($this->before)();

        return $this->inner->held($after, $limit);
    }
}
