<?php

declare(strict_types=1);

namespace Tests\Feature\BillingSwitch;

use App\Enums\Memberships\MembershipBiller;
use App\Enums\Memberships\PlanTerm;
use App\Models\Items\Item;
use App\Models\Items\ItemPrice;
use App\Models\Items\ItemUnit;
use App\Models\Items\RecurringItem;
use App\Models\Items\RecurringItemPeriod;
use App\Models\People\Person;
use App\Services\Items\ItemUnits;
use App\Services\Items\RecurringItems;
use App\Services\People\PersonMergeService;
use App\Support\Memberships\MembershipDetails;
use Illuminate\Support\Facades\DB;

/**
 * The one-off bring-recurring-items (docs/design.md MIG-28, OPS-15): a CSV file of the count of the racks
 * is brought a row at a time, each a holding billed by the store, paid there through its day, its first
 * term here from the day after. A dry run writes nothing; a write run brings each good row as the command
 * line's doing, for the person named; each type of refused row is reported with its reason and the rest
 * are brought; a second run of the same file brings nothing again.
 */
final class BringRecurringItemsCommandTest extends StorageSwitchTestCase
{
    /** @var list<string> The files this test wrote, removed after it. */
    private array $files = [];

    #[\Override]
    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        parent::tearDown();
    }

    public function test_a_dry_run_writes_nothing(): void
    {
        $holder = $this->people->person();
        $term = $this->toteTerm();
        $unit = $this->unitOf($term);
        $path = $this->countFile([$this->row($holder, $term, $unit->public_id, '-20', '9')]);
        $before = $this->stored(RecurringItem::class)->count();

        [$exit, $output] = $this->runCommand('mh:oneoff:bring-recurring-items', ['path' => $path]);

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Dry run: nothing was written.', $output);
        $this->assertStringContainsString('To bring: 1. Brought already: 0. Refused: 0.', $output);
        $this->assertSame($before, $this->stored(RecurringItem::class)->count());
    }

    public function test_a_write_run_brings_each_good_row_billed_by_the_store_as_the_command_line(): void
    {
        $today = $this->billingToday();
        $holder = $this->people->person();
        $other = $this->people->person();
        $term = $this->toteTerm();
        $unit = $this->unitOf($term);
        $shelf = $this->items->term($this->items->item(yearly: 12000, monthly: 1200, numbered: false), PlanTerm::Monthly);
        $path = $this->countFile([$this->row($holder, $term, $unit->public_id, '-20', '9'), $this->row($other, $shelf, '', '-40', '3')]);
        $admin = $this->people->person();

        [$exit, $output] = $this->runCommand('mh:oneoff:bring-recurring-items', ['path' => $path, '--dry-run' => 'no', '--for' => $admin->public_id]);

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Brought: 2. Brought already: 0. Refused: 0.', $output);
        $tote = $this->stored(RecurringItem::class)->where('item_unit_id', $unit->id)->sole();
        $this->assertSame([$holder->id, $holder->id, $term->id, MembershipBiller::ImportSource, MembershipDetails::addDays($today, 10)], [$tote->holder_person_id, $tote->payer_person_id, $tote->item_price_id, $tote->billed_by, $tote->counted_from]);
        $this->assertSame([[MembershipDetails::addDays($today, -20), MembershipDetails::addDays($today, 9)]], $this->spansOf($tote));
        $shelfHolding = $this->stored(RecurringItem::class)->where('holder_person_id', $other->id)->where('item_price_id', $shelf->id)->sole();
        $this->assertSame([null, MembershipBiller::ImportSource], [$shelfHolding->item_unit_id, $shelfHolding->billed_by]);
        $entry = DB::table('audit_entries')->where('record_public_id', $tote->public_id)->orderBy('sequence')->first();
        $this->assertNotNull($entry);
        $this->assertSame(['commandLine', $admin->public_id], [$entry->actor_origin, $entry->for_person_id], 'The command line wrote it, for the person named.');
    }

    public function test_each_type_of_refused_row_is_reported_and_the_rest_are_brought(): void
    {
        $this->billingToday();
        $holder = $this->people->person();
        $term = $this->toteTerm();
        $free = $this->unitOf($term);
        $taken = $this->unitOf($term);
        $retired = $this->unitOf($term);
        $this->assertInstanceOf(ItemUnit::class, $this->app->make(ItemUnits::class)->retire($retired));
        $this->broughtToteOn($this->people->person(), $term, $taken);
        $merged = $this->people->person();
        $this->app->make(PersonMergeService::class)->merge($this->people->person(), $merged);
        $shelf = $this->items->term($this->items->item(numbered: false), PlanTerm::Yearly);
        $otherItem = $this->stored(Item::class)->whereKey($shelf->item_id)->sole();
        $rows = [
            $this->row($holder, $term, $free->public_id, '-20', '9'),
            ['personId' => 'nobodyAtAll00000000000', ...$this->row($holder, $term, $free->public_id, '-20', '9', only: true)],
            $this->row($merged, $term, $free->public_id, '-20', '9'),
            [...$this->row($holder, $term, $free->public_id, '-20', '9'), 'itemId' => $otherItem->public_id],
            [...$this->row($holder, $term, $free->public_id, '-20', '9'), 'itemPriceId' => 'noPriceAtAll0000000000'],
            [...$this->row($holder, $term, $free->public_id, '-20', '9'), 'unitId' => 'noUnitAtAll00000000000'],
            $this->row($holder, $term, $taken->public_id, '-20', '9'),
            $this->row($holder, $term, $retired->public_id, '-20', '9'),
            $this->row($holder, $term, '', '-20', '9'),
            $this->row($holder, $shelf, $free->public_id, '-20', '9'),
            [...$this->row($holder, $term, $free->public_id, '-20', '9'), 'paidThrough' => '2-31-x'],
        ];
        $path = $this->countFile($rows);
        $before = $this->stored(RecurringItem::class)->count();

        [$exit, $output] = $this->runCommand('mh:oneoff:bring-recurring-items', ['path' => $path, '--dry-run' => 'no', '--for' => $holder->public_id]);

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Brought: 1. Brought already: 0. Refused: 10.', $output);
        foreach ([
            'Row 3: refused: no person on file has the id nobodyAtAll00000000000',
            'Row 4: refused: no person on file has the id '.$merged->public_id.', or that record was merged into another.',
            'Row 5: refused: no price '.$term->public_id.' of the item '.$otherItem->public_id.' is on file.',
            'Row 6: refused: no price noPriceAtAll0000000000',
            'Row 7: refused: no unit noUnitAtAll00000000000',
            'Row 8: refused: noUnitFree',
            'Row 9: refused: noUnitFree',
            'Row 10: refused: the item',
            'Row 11: refused: no unit '.$free->public_id,
            'Row 12: refused: paidThrough \'2-31-x\' is not a day written Y-m-d.',
        ] as $said) {
            $this->assertStringContainsString($said, $output);
        }
        $this->assertSame($before + 1, $this->stored(RecurringItem::class)->count());
        $this->assertSame($holder->id, $this->stored(RecurringItem::class)->where('item_unit_id', $free->id)->sole()->holder_person_id);
    }

    public function test_a_second_run_of_the_same_file_brings_nothing_again(): void
    {
        $this->billingToday();
        $holder = $this->people->person();
        $term = $this->toteTerm();
        $unit = $this->unitOf($term);
        $shelf = $this->items->term($this->items->item(numbered: false), PlanTerm::Yearly);
        $path = $this->countFile([$this->row($holder, $term, $unit->public_id, '-20', '9'), $this->row($holder, $shelf, '', '-20', '9')]);
        $admin = $this->people->person();
        $this->runCommand('mh:oneoff:bring-recurring-items', ['path' => $path, '--dry-run' => 'no', '--for' => $admin->public_id]);
        $holdings = $this->stored(RecurringItem::class)->where('holder_person_id', $holder->id)->count();
        $spans = $this->stored(RecurringItemPeriod::class)->count();

        [$exit, $output] = $this->runCommand('mh:oneoff:bring-recurring-items', ['path' => $path, '--dry-run' => 'no', '--for' => $admin->public_id]);

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Row 2: brought already', $output);
        $this->assertStringContainsString('Row 3: brought already', $output);
        $this->assertStringContainsString('Brought: 0. Brought already: 2. Refused: 0.', $output);
        $this->assertSame([2, $spans], [$holdings, $this->stored(RecurringItemPeriod::class)->count()]);
        $this->assertSame($holdings, $this->stored(RecurringItem::class)->where('holder_person_id', $holder->id)->count());
    }

    public function test_a_second_run_after_the_holdings_were_switched_brings_nothing_again(): void
    {
        $this->billingToday();
        $holder = $this->people->person();
        $term = $this->toteTerm();
        $unit = $this->unitOf($term);
        $shelf = $this->items->term($this->items->item(numbered: false), PlanTerm::Yearly);
        $path = $this->countFile([$this->row($holder, $term, $unit->public_id, '-20', '9'), $this->row($holder, $shelf, '', '-20', '9')]);
        $admin = $this->people->person();
        $this->runCommand('mh:oneoff:bring-recurring-items', ['path' => $path, '--dry-run' => 'no', '--for' => $admin->public_id]);
        foreach ($this->stored(RecurringItem::class)->where('holder_person_id', $holder->id)->get() as $holding) {
            $this->app->make(RecurringItems::class)->switchToHere($holding);
        }

        [$exit, $output] = $this->runCommand('mh:oneoff:bring-recurring-items', ['path' => $path, '--dry-run' => 'no', '--for' => $admin->public_id]);

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Brought: 0. Brought already: 2. Refused: 0.', $output);
        $this->assertSame([2, 2], [
            $this->stored(RecurringItem::class)->where('holder_person_id', $holder->id)->count(),
            $this->stored(RecurringItem::class)->where('holder_person_id', $holder->id)->where('billed_by', MembershipBiller::Here->value)->count(),
        ], 'Each is held once, billed here.');
    }

    public function test_a_row_that_repeats_an_earlier_row_of_the_file_is_refused(): void
    {
        $this->billingToday();
        $holder = $this->people->person();
        $term = $this->toteTerm();
        $unit = $this->unitOf($term);
        $shelf = $this->items->term($this->items->item(numbered: false), PlanTerm::Yearly);
        $path = $this->countFile([
            $this->row($holder, $term, $unit->public_id, '-20', '9'),
            $this->row($holder, $term, $unit->public_id, '-20', '9'),
            $this->row($holder, $shelf, '', '-20', '9'),
            $this->row($holder, $shelf, '', '-10', '19'),
        ]);

        [$exit, $output] = $this->runCommand('mh:oneoff:bring-recurring-items', ['path' => $path, '--dry-run' => 'no', '--for' => $holder->public_id]);

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Row 3: refused: it repeats row 2, which brings the same unit '.$unit->public_id.'.', $output);
        $this->assertStringContainsString('Row 5: refused: it repeats row 4, which brings the same item for the same person.', $output);
        $this->assertStringContainsString('Brought: 2. Brought already: 0. Refused: 2.', $output);
        $this->assertSame(2, $this->stored(RecurringItem::class)->where('holder_person_id', $holder->id)->count());
    }

    /**
     * One row of the count, its days counted from today.
     *
     * @param  Person  $holder  Who holds it.
     * @param  ItemPrice  $term  Its price.
     * @param  string  $unitId  Its unit's public id; empty for none.
     * @param  string  $startedDays  The day it began, in days from today.
     * @param  string  $paidDays  The last day paid at the store, in days from today.
     * @param  bool  $only  Whether to leave the person out, for a row that names another.
     * @return array<string, string>
     */
    private function row(Person $holder, ItemPrice $term, string $unitId, string $startedDays, string $paidDays, bool $only = false): array
    {
        $today = now()->format('Y-m-d');
        $item = $this->stored(Item::class)->whereKey($term->item_id)->sole();
        $row = [
            'itemId' => $item->public_id,
            'itemPriceId' => $term->public_id,
            'unitId' => $unitId,
            'startedOn' => MembershipDetails::addDays($today, (int) $startedDays),
            'paidThrough' => MembershipDetails::addDays($today, (int) $paidDays),
        ];

        return $only ? $row : ['personId' => $holder->public_id, ...$row];
    }

    /**
     * A CSV file of the count, its columns in an order of their own, removed after the test.
     *
     * @param  list<array<string, string>>  $rows  The rows, each by column.
     */
    private function countFile(array $rows): string
    {
        $path = tempnam(sys_get_temp_dir(), 'count');
        $this->assertIsString($path);
        $this->files[] = $path;
        $columns = ['unitId', 'personId', 'itemId', 'itemPriceId', 'startedOn', 'paidThrough'];
        $handle = fopen($path, 'w');
        $this->assertNotFalse($handle);
        fputcsv($handle, $columns, escape: '');
        foreach ($rows as $row) {
            fputcsv($handle, array_map(static fn (string $column): string => $row[$column], $columns), escape: '');
        }
        fclose($handle);

        return $path;
    }

    /**
     * A tote of a unit given, brought for another holder.
     *
     * @param  Person  $holder  Who holds it.
     * @param  ItemPrice  $term  Its price.
     * @param  ItemUnit  $unit  Its unit.
     */
    private function broughtToteOn(Person $holder, ItemPrice $term, ItemUnit $unit): void
    {
        $today = now()->format('Y-m-d');
        $this->assertInstanceOf(RecurringItem::class, $this->app->make(RecurringItems::class)->bring($holder, $term, $unit, MembershipDetails::addDays($today, -30), MembershipDetails::addDays($today, 5)));
    }

    /**
     * A holding's spans, each its first and last day, the oldest first.
     *
     * @param  RecurringItem  $holding  The holding.
     * @return list<array{0: string, 1: string}>
     */
    private function spansOf(RecurringItem $holding): array
    {
        return array_map(static fn (RecurringItemPeriod $span): array => [$span->starts_on, $span->ends_on], array_values($this->stored(RecurringItemPeriod::class)->where('recurring_item_id', $holding->id)->orderBy('id')->get()->all()));
    }
}
