<?php

declare(strict_types=1);

namespace Tests\Support\Integrations\Conformance;

use App\Contracts\Capabilities\ImportPage;
use App\Contracts\Capabilities\ImportRequest;
use App\Contracts\Capabilities\ImportSourceInterface;
use App\Contracts\Capabilities\MembershipRollWriter;
use App\Contracts\Capabilities\RollWrite;
use App\Contracts\Capabilities\RollWritten;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\ImportSourceAbility;
use App\Enums\Integrations\ImportType;
use App\Support\Refusal;
use PHPUnit\Framework\TestCase;
use Tests\ApiTestCase;

/**
 * The conformance suite of the `importSourceInterface` contract (docs/design.md INT-5): a source's own test extends
 * it. Each type it declares is read to its end, a page at a time, every record of that type and no other,
 * none twice; a cursor it did not give is refused; and its own test answers without throwing. A source
 * that declares `readsOutlines` gives every invoice and payment it reads as an outline too, the same
 * records to the end, each with the moment it last changed and none with a line or what it pays, and
 * every event it reads as an outline with no description and no meeting; a source that does not declare
 * it is never asked for one, since the guard refuses that first. A source that reads events gives, asked
 * for some of them by its ids, those and no other.
 *
 * A source that declares `writesMemberships` writes its roll as the contract says (MIG-42): a record put
 * not in force and in force, paid through the day given, and one that already shows it written no more;
 * a person with no link found by the email address and their names adopted and no second record made,
 * and one found by the address under another name refused; a link to a record the source no longer
 * holds refused as not found, with nothing written; a record that renews automatically never put in
 * force; a person with none added once;
 * a write the source refuses answered as a refusal that is not `unavailable`, changing nothing; and a
 * source that cannot be reached answered `unavailable`.
 */
abstract class ImportSourceInterfaceConformance extends TestCase
{
    use DetailCases;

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
     * A source to try, holding more than one page of records of each type it declares.
     */
    abstract protected function source(): ImportSourceInterface;

    /**
     * The abilities its manifest declares.
     *
     * @return list<ImportSourceAbility>
     */
    abstract protected function abilities(): array;

    /**
     * How many records of a type the source holds.
     *
     * @param  ImportType  $type  The type.
     */
    abstract protected function heldOf(ImportType $type): int;

    /**
     * The source as a writer of its roll, holding the record of one person, {@see heldPerson()}, whose
     * membership is in force on a level; the same writer each time it is asked in one test. Asked only of
     * a source that declares `writesMemberships`.
     */
    abstract protected function rollWriter(): MembershipRollWriter;

    /**
     * The person whose record {@see rollWriter()} holds: the source's id for it, its email address and
     * the names it carries.
     *
     * @return array{id: string, email: string, firstName: string, lastName: string}
     */
    abstract protected function heldPerson(): array;

    /**
     * The source's id for a level a person is added on.
     */
    abstract protected function sourceLevel(): string;

    /**
     * What the source shows now of a person's record: whether its membership is in force, and its last
     * paid day, `Y-m-d`; null where it holds no such record.
     *
     * @param  string  $sourcePersonId  The source's id for the record.
     * @return ?array{inForce: bool, paidThrough: ?string}
     */
    abstract protected function rollShows(string $sourcePersonId): ?array;

    /**
     * How many writes reached the source: each update or record made.
     */
    abstract protected function writesSent(): int;

    /**
     * Have the source refuse every write as it is asked, changing nothing.
     */
    abstract protected function refuseWrites(): void;

    /**
     * Have the source be one that cannot be reached.
     */
    abstract protected function cannotBeReached(): void;

    /**
     * Have the record {@see rollWriter()} holds renew automatically at the source.
     */
    abstract protected function heldRenewsAutomatically(): void;

    /**
     * Whether the source declares that it writes its roll; where it does not, the write's cases say so
     * and stop.
     */
    private function writesRoll(): bool
    {
        if (! in_array(ImportSourceAbility::WritesMemberships, $this->abilities(), true)) {
            $this->assertNotContains(ImportSourceAbility::WritesMemberships, $this->abilities(), 'A source that does not write its roll is never asked to.');

            return false;
        }

        return true;
    }

    public function test_a_record_is_put_not_in_force_and_in_force_and_one_that_already_shows_it_is_not_written(): void
    {
        if (! $this->writesRoll()) {
            return;
        }
        $writer = $this->rollWriter();
        $held = $this->heldPerson();
        $day = (new \DateTimeImmutable('+40 days'))->format('Y-m-d');

        $off = $writer->writeMembership(RollWrite::notInForce($held['id'], null));
        $this->assertInstanceOf(RollWritten::class, $off);
        $this->assertSame([$held['id'], true], [$off->sourcePersonId, $off->changed]);
        $this->assertFalse($this->rollShows($held['id'])['inForce'] ?? null);
        $on = $writer->writeMembership(RollWrite::inForce($held['id'], null, $day));
        $this->assertInstanceOf(RollWritten::class, $on);
        $this->assertSame([$held['id'], true], [$on->sourcePersonId, $on->changed]);
        $this->assertSame(['inForce' => true, 'paidThrough' => $day], ApiTestCase::withoutTags($this->rollShows($held['id'])));
        $sent = $this->writesSent();

        $again = $writer->writeMembership(RollWrite::inForce($held['id'], null, $day));
        $this->assertInstanceOf(RollWritten::class, $again);
        $this->assertSame([$held['id'], false], [$again->sourcePersonId, $again->changed], 'A record that shows it already is not written.');
        $this->assertSame($sent, $this->writesSent());
    }

    public function test_a_person_found_by_their_email_address_is_adopted_and_no_second_record_is_made(): void
    {
        if (! $this->writesRoll()) {
            return;
        }
        $writer = $this->rollWriter();
        $held = $this->heldPerson();

        $adopted = $writer->writeMembership(RollWrite::added($held['email'], mb_strtoupper($held['firstName']), $held['lastName'], $this->sourceLevel()));
        $byEmail = $writer->writeMembership(RollWrite::notInForce(null, $held['email'], $held['firstName'], $held['lastName']));

        $this->assertInstanceOf(RollWritten::class, $adopted);
        $this->assertSame([$held['id'], false], [$adopted->sourcePersonId, $adopted->changed], 'Found by the address, it is adopted.');
        $this->assertInstanceOf(RollWritten::class, $byEmail);
        $this->assertSame($held['id'], $byEmail->sourcePersonId, 'With no id, the record is found by the address.');
        $this->assertSame(1, $this->writesSent(), 'Only the write not in force reached the source.');
    }

    public function test_the_record_a_write_would_be_made_to_is_found_alone_and_nothing_is_written(): void
    {
        if (! $this->writesRoll()) {
            return;
        }
        $writer = $this->rollWriter();
        $held = $this->heldPerson();

        $byEmail = $writer->findMembership(RollWrite::notInForce(null, $held['email'], $held['firstName'], $held['lastName']));
        $byLink = $writer->findMembership(RollWrite::notInForce($held['id'], null));
        $none = $writer->findMembership(RollWrite::added('nobody-held@example.org', 'Nobody', 'Held', $this->sourceLevel()));
        $otherName = $writer->findMembership(RollWrite::notInForce(null, $held['email'], 'Another', 'Person'));

        $this->assertSame([$held['id'], $held['id'], null], [$byEmail, $byLink, $none], 'Found by the address held to the names, or by the id; none where none is held.');
        $this->assertInstanceOf(Refusal::class, $otherName, 'A record of the address under another name is not taken.');
        $this->assertSame(0, $this->writesSent(), 'Finding writes nothing.');
    }

    public function test_a_record_of_the_address_under_another_name_is_not_taken_and_nothing_is_written_or_made(): void
    {
        if (! $this->writesRoll()) {
            return;
        }
        $writer = $this->rollWriter();
        $held = $this->heldPerson();

        $added = $writer->writeMembership(RollWrite::added($held['email'], 'Another', 'Person', $this->sourceLevel()));
        $ended = $writer->writeMembership(RollWrite::notInForce(null, $held['email'], 'Another', 'Person'));

        foreach ([$added, $ended] as $refused) {
            $this->assertInstanceOf(Refusal::class, $refused);
            $this->assertNotSame(RefusalCode::Unavailable, $refused->code);
        }
        $this->assertSame(0, $this->writesSent(), 'Nothing is written, and no record made.');
        $this->assertTrue($this->rollShows($held['id'])['inForce'] ?? null);
    }

    public function test_a_link_to_a_record_the_source_no_longer_holds_is_not_found_and_nothing_is_written(): void
    {
        if (! $this->writesRoll()) {
            return;
        }
        $writer = $this->rollWriter();
        $held = $this->heldPerson();

        $refused = $writer->writeMembership(RollWrite::inForce('987654321', null, (new \DateTimeImmutable('+40 days'))->format('Y-m-d')));

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::NotFound, $refused->code);
        $this->assertSame(0, $this->writesSent());
        $this->assertTrue($this->rollShows($held['id'])['inForce'] ?? null);
    }

    public function test_a_record_that_renews_automatically_is_never_put_in_force(): void
    {
        if (! $this->writesRoll()) {
            return;
        }
        $writer = $this->rollWriter();
        $held = $this->heldPerson();
        $this->assertInstanceOf(RollWritten::class, $writer->writeMembership(RollWrite::notInForce($held['id'], null)));
        $this->heldRenewsAutomatically();
        $sent = $this->writesSent();

        $refused = $writer->writeMembership(RollWrite::inForce($held['id'], null, (new \DateTimeImmutable('+40 days'))->format('Y-m-d')));

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertNotSame(RefusalCode::Unavailable, $refused->code);
        $this->assertSame($sent, $this->writesSent());
        $this->assertFalse($this->rollShows($held['id'])['inForce'] ?? null);
    }

    public function test_a_person_with_no_record_is_added_once(): void
    {
        if (! $this->writesRoll()) {
            return;
        }
        $writer = $this->rollWriter();

        $added = $writer->writeMembership(RollWrite::added('new-person@example.org', 'New', 'Person', $this->sourceLevel()));
        $again = $writer->writeMembership(RollWrite::added('new-person@example.org', 'New', 'Person', $this->sourceLevel()));

        $this->assertInstanceOf(RollWritten::class, $added);
        $this->assertTrue($added->changed);
        $this->assertNotSame($this->heldPerson()['id'], $added->sourcePersonId);
        $this->assertTrue($this->rollShows($added->sourcePersonId)['inForce'] ?? null, 'Added in force.');
        $this->assertInstanceOf(RollWritten::class, $again);
        $this->assertSame([$added->sourcePersonId, false], [$again->sourcePersonId, $again->changed], 'The second time it is found, and none is made.');
        $this->assertSame(1, $this->writesSent());
    }

    public function test_a_write_the_source_refuses_is_a_refusal_that_is_not_unavailable_and_changes_nothing(): void
    {
        if (! $this->writesRoll()) {
            return;
        }
        $writer = $this->rollWriter();
        $held = $this->heldPerson();
        $this->refuseWrites();

        $refused = $writer->writeMembership(RollWrite::notInForce($held['id'], null));

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertNotSame(RefusalCode::Unavailable, $refused->code, 'Refused as asked: the next write may go on.');
        $this->assertTrue($this->rollShows($held['id'])['inForce'] ?? null);
    }

    public function test_a_source_that_cannot_be_reached_answers_unavailable(): void
    {
        if (! $this->writesRoll()) {
            return;
        }
        $writer = $this->rollWriter();
        $held = $this->heldPerson();
        $this->cannotBeReached();

        $refused = $writer->writeMembership(RollWrite::notInForce($held['id'], null));

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::Unavailable, $refused->code);
    }

    /**
     * The source's ids of every record of a type, read to the end in full or as outlines.
     *
     * @param  ImportSourceInterface  $source  The source.
     * @param  ImportType  $type  The type.
     * @param  bool  $outline  Whether it reads outlines.
     * @return list<string>
     */
    private function idsOf(ImportSourceInterface $source, ImportType $type, bool $outline): array
    {
        $ids = [];
        $cursor = null;
        $pages = 0;
        do {
            $page = $source->fetch(new ImportRequest($type, $cursor, null, 2, null, $outline));
            $this->assertInstanceOf(ImportPage::class, $page);
            foreach ($page->records as $record) {
                $ids[] = $record->externalId;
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

    public function test_each_type_it_declares_is_read_to_its_end_once_and_whole(): void
    {
        $source = $this->source();
        $read = 0;
        foreach (ImportType::cases() as $type) {
            if (! in_array($type->ability(), $this->abilities(), true)) {
                continue;
            }
            $ids = [];
            $cursor = null;
            $pages = 0;
            do {
                $page = $source->fetch(new ImportRequest($type, $cursor, null, 2));
                $this->assertInstanceOf(ImportPage::class, $page);
                foreach ($page->records as $record) {
                    $this->assertSame($type, $record->type);
                    $ids[] = $record->externalId;
                }
                $cursor = $page->nextCursor;
                $pages++;
            } while ($cursor !== null && $pages < self::MAXIMUM_PAGES);

            $this->assertNull($cursor, "The {$type->value} pages come to an end.");
            $this->assertSame($this->heldOf($type), count($ids));
            $this->assertSame($ids, array_values(array_unique($ids)), 'No record is read twice.');
            $read++;
        }
        $this->assertGreaterThan(0, $read, 'A source reads at least one type.');
    }

    public function test_an_outline_is_every_invoice_and_payment_without_its_lines_with_its_moment_where_it_gives_outlines(): void
    {
        if (! in_array(ImportSourceAbility::ReadsOutlines, $this->abilities(), true)) {
            $this->assertNotContains(ImportSourceAbility::ReadsOutlines, $this->abilities(), 'A source that gives no outline is read in full alone.');

            return;
        }
        $source = $this->source();
        $read = 0;
        foreach ([ImportType::Invoices, ImportType::Payments] as $type) {
            if (! in_array($type->ability(), $this->abilities(), true)) {
                continue;
            }
            $whole = $this->idsOf($source, $type, false);
            $outlines = [];
            $cursor = null;
            $pages = 0;
            do {
                $page = $source->fetch(new ImportRequest($type, $cursor, null, 2, null, true));
                $this->assertInstanceOf(ImportPage::class, $page);
                foreach ($page->records as $record) {
                    $this->assertSame($type, $record->type);
                    $this->assertNotNull($record->changedAt, 'An outline carries the moment the source says it last changed.');
                    foreach (array_keys($record->fields) as $name) {
                        $this->assertDoesNotMatchRegularExpression('/^(lines|pays)\./', $name, 'An outline carries no line and nothing of what a payment pays.');
                    }
                    $outlines[] = $record->externalId;
                }
                $cursor = $page->nextCursor;
                $pages++;
            } while ($cursor !== null && $pages < self::MAXIMUM_PAGES);

            $this->assertNull($cursor, "The {$type->value} outlines come to an end.");
            $this->assertSame($outlines, array_values(array_unique($outlines)), 'No outline is given twice.');
            $this->assertEqualsCanonicalizing($whole, $outlines, 'The outlines are the whole list, every record the full read gives.');
            $read++;
        }
        $this->assertGreaterThan(0, $read, 'A source that gives outlines reads invoices or payments.');
    }

    public function test_events_asked_for_by_their_ids_are_those_alone_and_their_outlines_are_the_whole_list(): void
    {
        if (! in_array(ImportSourceAbility::ReadsEvents, $this->abilities(), true)) {
            $this->assertNotContains(ImportSourceAbility::ReadsEvents, $this->abilities(), 'A source that reads no events is never asked for them.');

            return;
        }
        $source = $this->source();
        $whole = $this->idsOf($source, ImportType::Events, false);
        $this->assertGreaterThan(1, count($whole));
        $asked = [$whole[0], $whole[count($whole) - 1]];

        $given = [];
        $cursor = null;
        $pages = 0;
        do {
            $page = $source->fetch(new ImportRequest(ImportType::Events, $cursor, null, 2, null, false, $asked));
            $this->assertInstanceOf(ImportPage::class, $page);
            foreach ($page->records as $record) {
                $given[] = $record->externalId;
            }
            $cursor = $page->nextCursor;
            $pages++;
        } while ($cursor !== null && $pages < self::MAXIMUM_PAGES);

        $this->assertEqualsCanonicalizing($asked, $given, 'The events asked for by their ids are given, and no other.');
        if (! in_array(ImportSourceAbility::ReadsOutlines, $this->abilities(), true)) {
            return;
        }
        $outlines = [];
        $cursor = null;
        $pages = 0;
        do {
            $page = $source->fetch(new ImportRequest(ImportType::Events, $cursor, null, 2, null, true));
            $this->assertInstanceOf(ImportPage::class, $page);
            foreach ($page->records as $record) {
                $this->assertSame(ImportType::Events, $record->type);
                foreach (array_keys($record->fields) as $name) {
                    $this->assertDoesNotMatchRegularExpression('/^(description$|meetings\.)/', $name, 'An outline of an event carries no description and no meeting.');
                }
                $outlines[] = $record->externalId;
            }
            $cursor = $page->nextCursor;
            $pages++;
        } while ($cursor !== null && $pages < self::MAXIMUM_PAGES);
        $this->assertEqualsCanonicalizing($whole, $outlines, 'The outlines of events are the whole list.');
    }

    public function test_a_cursor_it_did_not_give_is_refused(): void
    {
        $type = null;
        foreach (ImportType::cases() as $one) {
            if ($type === null && in_array($one->ability(), $this->abilities(), true)) {
                $type = $one;
            }
        }
        $this->assertNotNull($type);

        $page = $this->source()->fetch(new ImportRequest($type, 'not-a-cursor-it-gave'));

        $this->assertInstanceOf(Refusal::class, $page);
        $this->assertSame(RefusalCode::InvalidArgument, $page->code);
    }
}
