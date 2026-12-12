<?php

declare(strict_types=1);

namespace App\Console\Commands\OneOff;

use App\Console\OneOffCommand;
use App\Console\OneOffRun;
use App\Contracts\People\PersonRepository;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Items\ItemPriceTerm;
use App\Models\Items\ItemPrice;
use App\Models\Items\ItemUnit;
use App\Models\People\Person;
use App\Services\BillingSwitch\BroughtRecurringItems;
use App\Services\Items\Items;
use App\Services\Items\ItemUnits;
use App\Services\Items\RecurringItemReader;
use App\Services\Items\RecurringItems;
use App\Support\PublicId;
use App\Support\Refusal;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;

/**
 * Brings the storage the store bills, by a count of the racks (docs/design.md MIG-28, OPS-15): each row
 * of a CSV file of the count is one holding, recorded as billed by the store, paid there through a day,
 * its first term here from the day after, and announced to nobody. It is billed here only once it is
 * switched, one holding at a time, in the step that stops the charge at the store.
 *
 * The file has a header row naming these six columns, in any order: `personId`, the holder's public id,
 * who pays for it too; `itemId` and `itemPriceId`, the item and the recurring price it is billed on;
 * `unitId`, the unit's public id, empty for an item without numbered units; `startedOn` and `paidThrough`,
 * the day it began and the last day paid at the store, `Y-m-d`.
 *
 * Each row says brought, brought already or refused with the reason: a person not on file or merged into
 * another, an item, a price or a unit not found or not of that item, a price that does not recur, a unit
 * held by someone else or deleted, a unit missing or given where the item has none, or a day that does not
 * read, or a row that repeats an earlier row's unit, or its holder and item with no unit. A row refused
 * leaves the others. A row whose holder already holds that unit, or that item with no unit, whoever bills
 * it now, is brought already, so a second run of the same file writes nothing again, before or after a
 * holding is switched. The run ends with the counts. Its writes are the command line's, for the person named.
 *
 *     mh oneoff bring-recurring-items <path of the CSV file>                                  What would be brought
 *     mh oneoff bring-recurring-items <path of the CSV file> --dry-run=no --for=<person id>   Bring it
 */
#[Signature('mh:oneoff:bring-recurring-items {path : The path of the CSV file of the count, with its header row}')]
#[Description('Bring the storage the store bills from a CSV file of the count')]
final class BringRecurringItemsCommand extends OneOffCommand
{
    /** The columns the file's header row names. */
    public const array COLUMNS = ['personId', 'itemId', 'itemPriceId', 'unitId', 'startedOn', 'paidThrough'];

    /** What a row brought is called. */
    private const string BROUGHT = 'brought';

    /** What a row brought by an earlier run is called. */
    private const string ALREADY = 'brought already';

    /** What a row of a dry run that would be brought is called. */
    private const string TO_BRING = 'to bring';

    /**
     * @param  PersonRepository  $people  The holders.
     * @param  Items  $items  The items and their prices.
     * @param  ItemUnits  $units  The units.
     * @param  RecurringItemReader  $reader  Who holds a unit.
     * @param  RecurringItems  $holdings  Brings each holding.
     * @param  BroughtRecurringItems  $brought  What an earlier run brought.
     */
    public function __construct(
        private readonly PersonRepository $people,
        private readonly Items $items,
        private readonly ItemUnits $units,
        private readonly RecurringItemReader $reader,
        private readonly RecurringItems $holdings,
        private readonly BroughtRecurringItems $brought,
    ) {
        parent::__construct();
    }

    /**
     * Read the file, say what each row would do, and, when told to, bring each row that can be.
     *
     * @param  OneOffRun  $run  The run.
     */
    #[\Override]
    protected function perform(OneOffRun $run): int
    {
        $rows = $this->rows((string) $this->argument('path'));
        if (is_string($rows)) {
            $this->error($rows.' Nothing was done.');

            return self::FAILURE;
        }
        $outcomes = [];
        $toBring = [];
        $planned = [];
        foreach ($rows as $line => $values) {
            $row = $this->read($values);
            if (is_string($row)) {
                $outcomes[$line] = 'refused: '.$row;

                continue;
            }
            $outcome = $this->plan($line, $row, $planned);
            $outcomes[$line] = $outcome ?? self::TO_BRING;
            if ($outcome === null) {
                $toBring[$line] = $row;
            }
        }
        foreach ($outcomes as $line => $outcome) {
            if ($outcome !== self::TO_BRING) {
                $this->line("Row {$line}: {$outcome}");
            }
        }
        $shown = [];
        foreach ($toBring as $line => $row) {
            $shown[] = [(string) $line, $row['holder']->public_id, $row['term']->public_id, $row['unit']->public_id ?? '', $row['startedOn'], $row['paidThrough']];
        }
        if ($this->confirmChanges($run, ['Row', 'Person', 'Price', 'Unit', 'Started on', 'Paid through'], $shown)) {
            foreach ($toBring as $line => $row) {
                $brought = $this->holdings->bring($row['holder'], $row['term'], $row['unit'], $row['startedOn'], $row['paidThrough']);
                $outcomes[$line] = $brought instanceof Refusal ? 'refused: '.self::refusalWords($brought) : self::BROUGHT;
                $this->line("Row {$line}: ".($brought instanceof Refusal ? $outcomes[$line] : self::BROUGHT.", recurring item {$brought->public_id}"));
            }
        }
        $this->info($this->counts($outcomes, $run->dryRun));

        return self::SUCCESS;
    }

    /**
     * The file's rows by their line, each by its column, or why the file does not read.
     *
     * @param  string  $path  The file's path.
     * @return array<int, array<string, string>>|string
     */
    private function rows(string $path): array|string
    {
        if (! is_file($path) || ! is_readable($path)) {
            return "No file can be read at {$path}.";
        }
        $file = new \SplFileObject($path, 'r');
        $file->setFlags(\SplFileObject::READ_CSV | \SplFileObject::SKIP_EMPTY | \SplFileObject::READ_AHEAD | \SplFileObject::DROP_NEW_LINE);
        $header = null;
        $rows = [];
        foreach ($file as $index => $fields) {
            if (! is_array($fields) || $fields === [null]) {
                continue;
            }
            $values = array_map(static fn (mixed $field): string => trim((string) $field), $fields);
            if ($header === null) {
                $header = $values;
                $missing = array_diff(self::COLUMNS, $header);
                $unknown = array_diff($header, self::COLUMNS);
                if ($missing !== [] || $unknown !== [] || count($header) !== count(self::COLUMNS)) {
                    return 'The header row names the columns '.implode(', ', self::COLUMNS).', each once.';
                }

                continue;
            }
            if (count($values) !== count($header)) {
                $rows[(int) $index + 1] = [];

                continue;
            }
            $rows[(int) $index + 1] = array_combine($header, $values);
        }
        if ($header === null) {
            return 'The file is empty: it has no header row.';
        }

        return $rows;
    }

    /**
     * A row read into what bringing it takes, or why it is refused.
     *
     * @param  array<string, string>  $values  The row's values by column; empty for a row of the wrong length.
     * @return array{holder: Person, term: ItemPrice, unit: ?ItemUnit, startedOn: string, paidThrough: string}|string
     */
    private function read(array $values): array|string
    {
        if ($values === []) {
            return 'the row does not have '.count(self::COLUMNS).' values.';
        }
        foreach (['startedOn', 'paidThrough'] as $column) {
            if (! self::isDay($values[$column])) {
                return "{$column} '{$values[$column]}' is not a day written Y-m-d.";
            }
        }
        if ($values['paidThrough'] < $values['startedOn']) {
            return 'paidThrough is before startedOn.';
        }
        $holder = $this->people->find($values['personId']);
        if ($holder === null) {
            return "no person on file has the id {$values['personId']}, or that record was merged into another.";
        }
        $found = PublicId::fromText($values['itemPriceId']) instanceof Refusal ? null : $this->items->findTerm($values['itemPriceId']);
        if ($found === null || $found[1]->public_id !== $values['itemId']) {
            return "no price {$values['itemPriceId']} of the item {$values['itemId']} is on file.";
        }
        [$term, $item] = $found;
        if ($term->term === ItemPriceTerm::Once || $term->price_amount === null) {
            return "the price {$term->public_id} is not billed by the month or the year at an amount of its own.";
        }
        $unit = null;
        if ($values['unitId'] !== '') {
            $unit = $this->units->find($values['unitId']);
            if ($unit === null || $unit->item_id !== $item->id) {
                return "no unit {$values['unitId']} of the item {$item->public_id} is on file.";
            }
        }
        if ($item->numbered && $unit === null) {
            return "the item {$item->public_id} has numbered units, and the row names none.";
        }
        if (! $item->numbered && $unit !== null) {
            return "the item {$item->public_id} has no numbered units, and the row names one.";
        }

        return ['holder' => $holder, 'term' => $term, 'unit' => $unit, 'startedOn' => $values['startedOn'], 'paidThrough' => $values['paidThrough']];
    }

    /**
     * What a row read whole would do: brought already by an earlier run; refused where an earlier row of the
     * file names the same unit, or the same holder and item with no unit, or where its unit is held by
     * someone else or deleted; null where it would be brought.
     *
     * @param  int  $line  The row's line in the file.
     * @param  array{holder: Person, term: ItemPrice, unit: ?ItemUnit, startedOn: string, paidThrough: string}  $row  The row.
     * @param  array<string, int>  $planned  The line of each earlier row that would be brought, by its unit or its holder and item; added to.
     */
    private function plan(int $line, array $row, array &$planned): ?string
    {
        $unit = $row['unit'];
        $holderKey = $row['holder']->id;
        $key = $unit !== null ? 'unit:'.$unit->id : 'item:'.$holderKey.':'.$row['term']->item_id;
        if (isset($planned[$key])) {
            return "refused: it repeats row {$planned[$key]}, which brings the same ".($unit !== null ? "unit {$unit->public_id}." : 'item for the same person.');
        }
        if ($unit !== null) {
            $held = $this->reader->holdingOfUnit($unit);
            if ($held !== null && $held->holder_person_id === $holderKey) {
                return self::ALREADY;
            }
            if ($held !== null || $unit->isRetired()) {
                return 'refused: '.RefusalCode::NoUnitFree->value.', the unit '.$unit->public_id.' is held by someone else or deleted.';
            }
        } elseif ($this->brought->holds($row['holder'], $row['term']->item_id)) {
            return self::ALREADY;
        }
        $planned[$key] = $line;

        return null;
    }

    /**
     * The counts that end the run.
     *
     * @param  array<int, string>  $outcomes  What each row did, by its line.
     * @param  bool  $dryRun  Whether nothing was written.
     */
    private function counts(array $outcomes, bool $dryRun): string
    {
        $toBring = count(array_filter($outcomes, static fn (string $outcome): bool => $outcome === self::TO_BRING));
        $brought = count(array_filter($outcomes, static fn (string $outcome): bool => $outcome === self::BROUGHT));
        $already = count(array_filter($outcomes, static fn (string $outcome): bool => $outcome === self::ALREADY));
        $refused = count($outcomes) - $toBring - $brought - $already;

        return ($dryRun ? "To bring: {$toBring}." : "Brought: {$brought}.")." Brought already: {$already}. Refused: {$refused}.";
    }

    /**
     * Whether a text is a day written `Y-m-d`.
     *
     * @param  string  $text  The text.
     */
    private static function isDay(string $text): bool
    {
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $text, new \DateTimeZone('UTC'));

        return $day !== false && $day->format('Y-m-d') === $text;
    }

    /**
     * A refusal of bringing a row, in the words a row is refused with.
     *
     * @param  Refusal  $refusal  The refusal.
     */
    private static function refusalWords(Refusal $refusal): string
    {
        return $refusal->code->value.', '.lcfirst($refusal->message);
    }
}
