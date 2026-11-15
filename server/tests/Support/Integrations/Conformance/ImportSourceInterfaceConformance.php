<?php

declare(strict_types=1);

namespace Tests\Support\Integrations\Conformance;

use App\Contracts\Capabilities\ImportPage;
use App\Contracts\Capabilities\ImportRequest;
use App\Contracts\Capabilities\ImportSourceInterface;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\ImportKind;
use App\Enums\Integrations\ImportSourceAbility;
use App\Support\Refusal;
use PHPUnit\Framework\TestCase;

/**
 * The conformance suite of the `importSourceInterface` contract (docs/design.md INT-5): a source's own test extends
 * it. Each kind it declares is read to its end, a page at a time, every record of that kind and no other,
 * none twice; a cursor it did not give is refused; and its own test answers without throwing. A source
 * that declares `readsOutlines` gives every invoice and payment it reads as an outline too, the same
 * records to the end, each with the moment it last changed and none with a line or what it pays; a
 * source that does not declare it is never asked for one, since the guard refuses that first.
 */
abstract class ImportSourceInterfaceConformance extends TestCase
{
    use FactCases;

    /**
     * The plugin under test, for what it says of itself.
     */
    #[\Override]
    protected function reportingPlugin(): object
    {
        return $this->source();
    }

    /** The most pages the suite follows before it calls a source endless. */
    private const int MAXIMUM_PAGES = 1000;

    /**
     * A source to try, holding more than one page of records of each kind it declares.
     */
    abstract protected function source(): ImportSourceInterface;

    /**
     * The abilities its manifest declares.
     *
     * @return list<ImportSourceAbility>
     */
    abstract protected function abilities(): array;

    /**
     * How many records of a kind the source holds.
     *
     * @param  ImportKind  $kind  The kind.
     */
    abstract protected function heldOf(ImportKind $kind): int;

    /**
     * The source's ids of every record of a kind, read to the end in full or as outlines.
     *
     * @param  ImportSourceInterface  $source  The source.
     * @param  ImportKind  $kind  The kind.
     * @param  bool  $outline  Whether it reads outlines.
     * @return list<string>
     */
    private function idsOf(ImportSourceInterface $source, ImportKind $kind, bool $outline): array
    {
        $ids = [];
        $cursor = null;
        $pages = 0;
        do {
            $page = $source->read(new ImportRequest($kind, $cursor, null, 2, null, $outline));
            $this->assertInstanceOf(ImportPage::class, $page);
            foreach ($page->records as $record) {
                $ids[] = $record->outsideId;
            }
            $cursor = $page->nextCursor;
            $pages++;
        } while ($cursor !== null && $pages < self::MAXIMUM_PAGES);

        return $ids;
    }

    public function test_its_own_test_says_what_it_found_or_why_it_could_not_test(): void
    {
        $outcome = $this->source()->selfTest();

        $this->assertNotSame('', trim($outcome instanceof Refusal ? $outcome->message : $outcome->detail), 'It says what it found, or why it could not test.');
    }

    public function test_each_kind_it_declares_is_read_to_its_end_once_and_whole(): void
    {
        $source = $this->source();
        $read = 0;
        foreach (ImportKind::cases() as $kind) {
            if (! in_array($kind->ability(), $this->abilities(), true)) {
                continue;
            }
            $ids = [];
            $cursor = null;
            $pages = 0;
            do {
                $page = $source->read(new ImportRequest($kind, $cursor, null, 2));
                $this->assertInstanceOf(ImportPage::class, $page);
                foreach ($page->records as $record) {
                    $this->assertSame($kind, $record->kind);
                    $ids[] = $record->outsideId;
                }
                $cursor = $page->nextCursor;
                $pages++;
            } while ($cursor !== null && $pages < self::MAXIMUM_PAGES);

            $this->assertNull($cursor, "The {$kind->value} pages come to an end.");
            $this->assertSame($this->heldOf($kind), count($ids));
            $this->assertSame($ids, array_values(array_unique($ids)), 'No record is read twice.');
            $read++;
        }
        $this->assertGreaterThan(0, $read, 'A source reads at least one kind.');
    }

    public function test_an_outline_is_every_invoice_and_payment_without_its_lines_with_its_moment_where_it_gives_outlines(): void
    {
        if (! in_array(ImportSourceAbility::ReadsOutlines, $this->abilities(), true)) {
            $this->assertNotContains(ImportSourceAbility::ReadsOutlines, $this->abilities(), 'A source that gives no outline is read in full alone.');

            return;
        }
        $source = $this->source();
        $read = 0;
        foreach ([ImportKind::Invoices, ImportKind::Payments] as $kind) {
            if (! in_array($kind->ability(), $this->abilities(), true)) {
                continue;
            }
            $whole = $this->idsOf($source, $kind, false);
            $outlines = [];
            $cursor = null;
            $pages = 0;
            do {
                $page = $source->read(new ImportRequest($kind, $cursor, null, 2, null, true));
                $this->assertInstanceOf(ImportPage::class, $page);
                foreach ($page->records as $record) {
                    $this->assertSame($kind, $record->kind);
                    $this->assertNotNull($record->changedAt, 'An outline carries the moment the source says it last changed.');
                    foreach (array_keys($record->fields) as $name) {
                        $this->assertDoesNotMatchRegularExpression('/^(lines|pays)\./', $name, 'An outline carries no line and nothing of what a payment pays.');
                    }
                    $outlines[] = $record->outsideId;
                }
                $cursor = $page->nextCursor;
                $pages++;
            } while ($cursor !== null && $pages < self::MAXIMUM_PAGES);

            $this->assertNull($cursor, "The {$kind->value} outlines come to an end.");
            $this->assertSame($outlines, array_values(array_unique($outlines)), 'No outline is given twice.');
            $this->assertEqualsCanonicalizing($whole, $outlines, 'The outlines are the whole list, every record the full read gives.');
            $read++;
        }
        $this->assertGreaterThan(0, $read, 'A source that gives outlines reads invoices or payments.');
    }

    public function test_a_cursor_it_did_not_give_is_refused(): void
    {
        $kind = null;
        foreach (ImportKind::cases() as $one) {
            if ($kind === null && in_array($one->ability(), $this->abilities(), true)) {
                $kind = $one;
            }
        }
        $this->assertNotNull($kind);

        $page = $this->source()->read(new ImportRequest($kind, 'not-a-cursor-it-gave'));

        $this->assertInstanceOf(Refusal::class, $page);
        $this->assertSame(RefusalCode::Malformed, $page->code);
    }
}
