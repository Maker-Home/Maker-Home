<?php

declare(strict_types=1);

namespace Tests\Support\Audit;

use App\Contracts\ChangedRecordsListener;
use App\Support\Audit\ChangedRecord;

/**
 * A listener to changed records that keeps what each commit told it, and does as the test says while it
 * hears: save a thing of its own, then throw, or not.
 */
final class RecordingChangedRecords implements ChangedRecordsListener
{
    /** @var list<list<ChangedRecord>> What each commit told it, in order. */
    public array $told = [];

    /** @var ?string The name of a thing it saves as it hears; null for none. */
    public ?string $saves = null;

    /** Whether it throws as it hears, after saving. */
    public bool $throws = false;

    /**
     * Forget what it was told so far.
     */
    public function forget(): void
    {
        $this->told = [];
    }

    /**
     * Keep what it was told, and do as the test says.
     *
     * @param  non-empty-list<ChangedRecord>  $records  The records changed.
     *
     * @throws \RuntimeException When the test says it throws.
     */
    #[\Override]
    public function handleChanges(array $records): void
    {
        $this->told[] = $records;
        if ($this->saves !== null) {
            Things::create(['name' => $this->saves]);
        }
        if ($this->throws) {
            throw new \RuntimeException('The listener failed on purpose.');
        }
    }
}
