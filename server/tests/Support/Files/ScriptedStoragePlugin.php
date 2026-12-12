<?php

declare(strict_types=1);

namespace Tests\Support\Files;

use App\Contracts\Capabilities\SelfTestOutcome;
use App\Contracts\Capabilities\StorageInterface;
use App\Contracts\Capabilities\StorageObject;
use App\Contracts\Capabilities\StoredObject;
use App\Support\Refusal;
use Closure;
use Tests\Support\Integrations\FakeStoragePlugin;

/**
 * A storage plugin that does what the fake does after a step the test gives, run before every call
 * (moving the clock, so a call takes as long as the test says), and that can be told to answer a put
 * with an entry that is not what it was given.
 */
final class ScriptedStoragePlugin implements StorageInterface
{
    /** Whether a put answers with another checksum than it was given. */
    public bool $answersOtherBytes = false;

    /** What it keeps. */
    private readonly FakeStoragePlugin $inner;

    /**
     * @param  Closure(): void  $before  Run before every call.
     */
    public function __construct(private readonly Closure $before)
    {
        $this->inner = new FakeStoragePlugin;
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
    public function put(StorageObject $object): StoredObject|Refusal
    {
        ($this->before)();
        $entry = $this->inner->put($object);

        return $this->answersOtherBytes && $entry instanceof StoredObject ? new StoredObject($entry->path, $entry->sizeBytes, hash('sha256', 'other bytes')) : $entry;
    }

    /**
     * As the fake.
     *
     * @param  StoredObject  $entry  The object.
     */
    #[\Override]
    public function readStream(StoredObject $entry): \SplFileObject|Refusal
    {
        ($this->before)();

        return $this->inner->readStream($entry);
    }

    /**
     * As the fake.
     *
     * @param  StoredObject  $entry  The object.
     */
    #[\Override]
    public function exists(StoredObject $entry): bool|Refusal
    {
        ($this->before)();

        return $this->inner->exists($entry);
    }

    /**
     * As the fake.
     *
     * @param  StoredObject  $entry  The object.
     */
    #[\Override]
    public function delete(StoredObject $entry): true|Refusal
    {
        ($this->before)();

        return $this->inner->delete($entry);
    }

    /**
     * As the fake.
     *
     * @param  ?string  $after  The last location of the page before.
     * @param  int  $limit  The most to answer.
     * @return list<string>
     */
    #[\Override]
    public function list(?string $after, int $limit): array
    {
        ($this->before)();

        return $this->inner->list($after, $limit);
    }
}
