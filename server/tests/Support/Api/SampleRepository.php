<?php

declare(strict_types=1);

namespace Tests\Support\Api;

use App\Support\PublicId;

/**
 * The samples a test has made, held in memory, and what the sample operations did with them.
 */
final class SampleRepository
{
    /** @var array<string, SampleRecord> */
    private array $records = [];

    /** How many times an operation's own code ran. */
    public int $runs = 0;

    /** How many of those runs were committed. */
    public int $committed = 0;

    /**
     * Keep a sample.
     *
     * @param  SampleRecord  $record  The sample.
     */
    public function add(SampleRecord $record): SampleRecord
    {
        return $this->records[$record->id->value] = $record;
    }

    /**
     * A sample by its id.
     *
     * @param  string  $id  The id as sent.
     */
    public function find(string $id): ?SampleRecord
    {
        $publicId = PublicId::fromText($id);

        return $publicId instanceof PublicId ? $this->records[$publicId->value] ?? null : null;
    }
}
