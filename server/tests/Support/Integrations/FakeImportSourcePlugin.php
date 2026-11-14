<?php

declare(strict_types=1);

namespace Tests\Support\Integrations;

use App\Contracts\Capabilities\ImportedRecord;
use App\Contracts\Capabilities\ImportPage;
use App\Contracts\Capabilities\ImportRequest;
use App\Contracts\Capabilities\ImportSourceInterface;
use App\Contracts\Capabilities\SelfTestOutcome;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * A working import source in memory (docs/design.md INT-5): it reads the records it was given, a page at a
 * time, in the order it was given them, and only those changed since a moment when asked.
 */
final class FakeImportSourcePlugin implements ImportSourceInterface
{
    /** The front of each cursor it gives. */
    private const string CURSOR = 'fake-offset:';

    /** @var list<ImportedRecord> The records it holds. */
    private array $records = [];

    /**
     * Hold a record.
     *
     * @param  ImportedRecord  $record  The record.
     */
    public function hold(ImportedRecord $record): void
    {
        $this->records[] = $record;
    }

    /**
     * It always passes.
     */
    #[\Override]
    public function selfTest(): SelfTestOutcome
    {
        return new SelfTestOutcome(true, 'The fake source is ready.');
    }

    /**
     * Read one page of the records of a kind.
     *
     * @param  ImportRequest  $request  What to read.
     */
    #[\Override]
    public function read(ImportRequest $request): ImportPage|Refusal
    {
        $offset = 0;
        if ($request->cursor !== null) {
            if (preg_match('/^'.self::CURSOR.'(\d+)$/', $request->cursor, $match) !== 1) {
                return StandardRefusals::malformed(['cursor' => 'This is not a cursor this source gave.']);
            }
            $offset = (int) $match[1];
        }
        $matching = array_values(array_filter($this->records, static fn (ImportedRecord $record): bool => $record->kind === $request->kind
            && ($request->changedSince === null || ($record->changedAt !== null && $record->changedAt > $request->changedSince))));
        $records = array_slice($matching, $offset, $request->limit);
        $next = $offset + count($records);

        return new ImportPage($records, $next < count($matching) ? self::CURSOR.$next : null);
    }
}
