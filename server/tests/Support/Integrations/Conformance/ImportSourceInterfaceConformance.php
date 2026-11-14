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
 * none twice; a cursor it did not give is refused; and its own test answers without throwing.
 */
abstract class ImportSourceInterfaceConformance extends TestCase
{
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
