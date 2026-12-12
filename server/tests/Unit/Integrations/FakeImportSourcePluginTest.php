<?php

declare(strict_types=1);

namespace Tests\Unit\Integrations;

use App\Contracts\Capabilities\ImportedRecord;
use App\Contracts\Capabilities\ImportSourceInterface;
use App\Contracts\Capabilities\MembershipRollWriter;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\ImportSourceAbility;
use App\Enums\Integrations\ImportType;
use App\Support\Imports\ImportFields;
use App\Support\Refusal;
use Tests\Support\Integrations\Conformance\ImportSourceInterfaceConformance;
use Tests\Support\Integrations\FakeImportSourcePlugin;

/**
 * The fake import source passes its contract's conformance suite (docs/design.md INT-5).
 */
final class FakeImportSourcePluginTest extends ImportSourceInterfaceConformance
{
    /** How many records of each type the fake holds: more than one page of two. */
    private const int HELD = 5;

    /** The fake's id for the record of the person its writer holds. */
    private const string HELD_PERSON = 'person-held';

    /** The level the person it holds is on, and others are added on. */
    private const string LEVEL = 'level-7';

    /** The fake as a writer of its roll, made at its first use in a test. */
    private ?FakeImportSourcePlugin $writer = null;

    /**
     * A fake source holding several pages of each type.
     */
    #[\Override]
    protected function source(): ImportSourceInterface
    {
        $source = new FakeImportSourcePlugin;
        foreach (ImportType::cases() as $type) {
            for ($n = 1; $n <= self::HELD; $n++) {
                $source->hold(new ImportedRecord($type, $type->value.'-'.$n, ['name' => 'Record '.$n, 'lines.0.words' => 'Line '.$n, 'pays.0' => 'invoices-'.$n, 'description' => 'Text '.$n, 'meetings.0.startsAt' => (new \DateTimeImmutable('+1 day'))->format(\DateTimeInterface::ATOM)], new \DateTimeImmutable('-1 day')));
            }
        }

        return $source;
    }

    /**
     * The abilities the fake declares: all of them.
     *
     * @return list<ImportSourceAbility>
     */
    #[\Override]
    protected function abilities(): array
    {
        return ImportSourceAbility::cases();
    }

    /**
     * How many records of a type the fake holds.
     *
     * @param  ImportType  $type  The type.
     */
    #[\Override]
    protected function heldOf(ImportType $type): int
    {
        return self::HELD;
    }

    /**
     * The fake holding one person's record and their membership in force.
     */
    #[\Override]
    protected function rollWriter(): MembershipRollWriter
    {
        return $this->writer();
    }

    /**
     * The person the writer holds.
     *
     * @return array{id: string, email: string, firstName: string, lastName: string}
     */
    #[\Override]
    protected function heldPerson(): array
    {
        return ['id' => self::HELD_PERSON, 'email' => 'held-person@example.org', 'firstName' => 'Held', 'lastName' => 'Person'];
    }

    /**
     * Have the fake's held membership renew automatically.
     */
    #[\Override]
    protected function heldRenewsAutomatically(): void
    {
        $this->writer()->renewsAutomatically(self::HELD_PERSON, true);
    }

    /**
     * The level a person is added on.
     */
    #[\Override]
    protected function sourceLevel(): string
    {
        return self::LEVEL;
    }

    /**
     * What the fake shows of a person's record now.
     *
     * @param  string  $sourcePersonId  Its id for the record.
     * @return ?array{inForce: bool, paidThrough: ?string}
     */
    #[\Override]
    protected function rollShows(string $sourcePersonId): ?array
    {
        return $this->writer()->rollOf($sourcePersonId);
    }

    /**
     * How many writes changed or made a record.
     */
    #[\Override]
    protected function writesSent(): int
    {
        return $this->writer()->changes();
    }

    /**
     * Have the fake refuse every write as asked.
     */
    #[\Override]
    protected function refuseWrites(): void
    {
        $this->writer()->refuseWrites(new Refusal(RefusalCode::InvalidArgument, 'The source refused the write.', 'A test of a refused write.'));
    }

    /**
     * Have the fake be one that cannot be reached.
     */
    #[\Override]
    protected function cannotBeReached(): void
    {
        $this->writer()->refuseWrites(new Refusal(RefusalCode::Unavailable, 'The source cannot be reached.', 'A test of a source that cannot be reached.'));
    }

    /**
     * The fake its write cases use, made once in a test.
     */
    private function writer(): FakeImportSourcePlugin
    {
        if ($this->writer === null) {
            $this->writer = new FakeImportSourcePlugin;
            $this->writer->hold(new ImportedRecord(ImportType::People, self::HELD_PERSON, [ImportFields::NAME => 'Held Person', ImportFields::EMAIL => $this->heldPerson()['email']]));
            $this->writer->hold(new ImportedRecord(ImportType::Memberships, self::HELD_PERSON.':'.self::LEVEL, [ImportFields::PERSON_REFERENCE => self::HELD_PERSON, ImportFields::PLAN_REFERENCE => self::LEVEL, ImportFields::IN_FORCE => true, ImportFields::RENEWS_AUTOMATICALLY => false, ImportFields::PAID_THROUGH => (new \DateTimeImmutable('+10 days'))->format('Y-m-d')]));
        }

        return $this->writer;
    }
}
