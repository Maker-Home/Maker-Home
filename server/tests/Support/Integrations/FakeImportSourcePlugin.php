<?php

declare(strict_types=1);

namespace Tests\Support\Integrations;

use App\Contracts\Capabilities\ImportedRecord;
use App\Contracts\Capabilities\ImportPage;
use App\Contracts\Capabilities\ImportRequest;
use App\Contracts\Capabilities\ImportSourceInterface;
use App\Contracts\Capabilities\PluginFact;
use App\Contracts\Capabilities\PluginFactReporter;
use App\Contracts\Capabilities\SelfTestOutcome;
use App\Enums\Integrations\ImportType;
use App\Support\Api\StandardRefusals;
use App\Support\Imports\ImportFields;
use App\Support\Refusal;

/**
 * A working import source in memory (docs/design.md INT-5): it reads the records it was given, a page at a
 * time, in the order it was given them, only those changed since a moment when asked, and only those of
 * the people named when asked. Asked for outlines, it gives each invoice and payment it holds without its
 * lines and without what it pays, as a source's lists show them; it gives no outline of another type.
 */
final class FakeImportSourcePlugin implements ImportSourceInterface, PluginFactReporter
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
     * Read one page of the records of a type.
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
        if ($request->outline && $request->type !== ImportType::Invoices && $request->type !== ImportType::Payments) {
            return StandardRefusals::malformed(['outline' => 'This source gives no outline of '.$request->type->value.'.']);
        }
        $people = $request->onlyPeople === null ? null : array_fill_keys($request->onlyPeople, true);
        $matching = array_values(array_filter($this->records, static fn (ImportedRecord $record): bool => $record->type === $request->type
            && ($request->changedSince === null || ($record->changedAt !== null && $record->changedAt > $request->changedSince))
            && ($people === null || isset($people[$record->type === ImportType::People ? $record->outsideId : (string) ImportFields::text($record->fields, ImportFields::PERSON_REFERENCE)]))));
        $records = array_slice($matching, $offset, $request->limit);
        if ($request->outline) {
            $records = array_map(self::outlineOf(...), $records);
        }
        $next = $offset + count($records);

        return new ImportPage($records, $next < count($matching) ? self::CURSOR.$next : null);
    }

    /**
     * A record as its source's list shows it: without the lines of an invoice and without what a payment
     * pays.
     *
     * @param  ImportedRecord  $record  The record in full.
     */
    private static function outlineOf(ImportedRecord $record): ImportedRecord
    {
        $fields = array_filter($record->fields, static fn (string $name): bool => ! str_starts_with($name, 'lines.') && ! str_starts_with($name, 'pays.'), ARRAY_FILTER_USE_KEY);

        return new ImportedRecord($record->type, $record->outsideId, $fields, $record->changedAt);
    }

    /**
     * It says one line of itself, as a plugin that declares it may.
     *
     * @return list<PluginFact>
     */
    #[\Override]
    public function facts(): array
    {
        return [new PluginFact('Type', 'A fake source in memory')];
    }
}
