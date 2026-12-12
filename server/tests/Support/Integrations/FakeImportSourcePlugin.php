<?php

declare(strict_types=1);

namespace Tests\Support\Integrations;

use App\Contracts\Capabilities\ImportedRecord;
use App\Contracts\Capabilities\ImportPage;
use App\Contracts\Capabilities\ImportRequest;
use App\Contracts\Capabilities\ImportSourceInterface;
use App\Contracts\Capabilities\MembershipRollWriter;
use App\Contracts\Capabilities\PluginFact;
use App\Contracts\Capabilities\PluginProblem;
use App\Contracts\Capabilities\PluginStatus;
use App\Contracts\Capabilities\RollWrite;
use App\Contracts\Capabilities\RollWritten;
use App\Contracts\Capabilities\SelfTestOutcome;
use App\Enums\BillingSwitch\SourceRollWanted;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\ImportType;
use App\Support\Api\StandardRefusals;
use App\Support\Imports\ImportFields;
use App\Support\Refusal;

/**
 * A working import source in memory (docs/design.md INT-5): it reads the records it was given, a page at a
 * time, in the order it was given them, only those changed since a moment when asked, only those of
 * the people named when asked, and only the records named by its ids when asked; a type a test leaves
 * unread it gives none of, saying why. Asked for outlines, it
 * gives each invoice and payment it holds without its lines and without what it pays, and each event
 * without its description and its meetings, as a source's lists show them; it gives no outline of another
 * type.
 *
 * It writes its roll as a real source does (MIG-42), on the records it holds: it finds a person's record
 * by the linked id, refusing a link it holds no record of, and where there is no link by the email
 * address, under the person's name alone; it puts in force only a record that does not renew
 * automatically, adopts one it finds and never makes a second, writes nothing
 * where the records already show what is asked, and keeps every write it is asked. A test can take away
 * its key to write, or have it refuse every write, or those about one person, as a source that refuses or
 * cannot be reached.
 */
final class FakeImportSourcePlugin implements ImportSourceInterface, MembershipRollWriter, PluginStatus
{
    /** The front of each cursor it gives. */
    private const string CURSOR = 'fake-offset:';

    /** The front of the id of each record of a person it adds. */
    public const string ADDED = 'fake-added-';

    /** @var list<ImportedRecord> The records it holds. */
    private array $records = [];

    /** @var list<RollWrite> Every write of the roll it was asked, in order. */
    private array $writes = [];

    /** How many writes changed or made a record. */
    private int $changes = 0;

    /** Whether a key to write is set. */
    private bool $writeKey = true;

    /** What it answers every write with, as a source that refuses or cannot be reached; null to write. */
    private ?Refusal $writesRefused = null;

    /** @var array<string, Refusal> What it answers a write about one person with, by the id or the email address it names. */
    private array $refusedAbout = [];

    /** What is done as each write is asked, before it is answered; null for nothing. */
    private ?\Closure $onWrite = null;

    /** @var array<string, string> Why it gives none of a type, as a source whose own settings leave the type unread, by the type's value. */
    private array $unread = [];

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
     * Give none of a type and say why, as a source whose own settings leave the type unread.
     *
     * @param  ImportType  $type  The type.
     * @param  string  $why  Why, in words for an admin.
     */
    public function leaveUnread(ImportType $type, string $why): void
    {
        $this->unread[$type->value] = $why;
    }

    /**
     * Take away its key to write, so it writes nothing, as a real source with none set.
     */
    public function withoutWriteKey(): void
    {
        $this->writeKey = false;
    }

    /**
     * Answer every write with a refusal, writing nothing; null to write again.
     *
     * @param  ?Refusal  $refusal  The refusal.
     */
    public function refuseWrites(?Refusal $refusal): void
    {
        $this->writesRefused = $refusal;
    }

    /**
     * Answer every write that names a record's id or an email address with a refusal, writing nothing.
     *
     * @param  string  $idOrEmail  The id or the address.
     * @param  Refusal  $refusal  The refusal.
     */
    public function refuseWritesAbout(string $idOrEmail, Refusal $refusal): void
    {
        $this->refusedAbout[$idOrEmail] = $refusal;
    }

    /**
     * Do something as each write is asked, before it is answered, as a change made while a run is at work.
     *
     * @param  ?\Closure(): void  $then  What is done; null for nothing.
     */
    public function onEachWrite(?\Closure $then): void
    {
        $this->onWrite = $then;
    }

    /**
     * Have the records of a person's memberships say whether they renew automatically.
     *
     * @param  string  $personReference  Its id for the person's record.
     * @param  bool  $renews  Whether they do.
     */
    public function renewsAutomatically(string $personReference, bool $renews): void
    {
        $records = $this->records;
        foreach ($this->membershipsOf($personReference) as $index) {
            $record = $records[$index];
            $records[$index] = new ImportedRecord(ImportType::Memberships, $record->externalId, [...$record->fields, ImportFields::RENEWS_AUTOMATICALLY => $renews], $record->changedAt);
        }
        $this->records = array_values($records);
    }

    /**
     * Every write of the roll it was asked, in order.
     *
     * @return list<RollWrite>
     */
    public function writes(): array
    {
        return $this->writes;
    }

    /**
     * How many writes changed or made a record.
     */
    public function changes(): int
    {
        return $this->changes;
    }

    /**
     * Whether the records of memberships of a person's record are in force, and the last day they are paid
     * through; null where it holds none of that person.
     *
     * @param  string  $personReference  Its id for the person's record.
     * @return ?array{inForce: bool, paidThrough: ?string}
     */
    public function rollOf(string $personReference): ?array
    {
        $held = $this->membershipsOf($personReference);
        if ($held === []) {
            return null;
        }
        $record = $this->records[$held[0]];

        return ['inForce' => ($record->fields[ImportFields::IN_FORCE] ?? null) === true, 'paidThrough' => ImportFields::text($record->fields, ImportFields::PAID_THROUGH)];
    }

    /**
     * Make one person's records show what is asked, as a real source does.
     *
     * @param  RollWrite  $write  What they should show, and how they are found.
     */
    #[\Override]
    public function writeMembership(RollWrite $write): RollWritten|Refusal
    {
        $this->writes[] = $write;
        if ($this->onWrite !== null) {
            ($this->onWrite)();
        }
        if (! $this->writeKey) {
            return new Refusal(RefusalCode::Unavailable, 'No key to write the roll is set.', 'The fake source was given no key to write.');
        }
        if ($this->writesRefused !== null) {
            return $this->writesRefused;
        }
        $about = $this->refusedAbout[(string) $write->sourcePersonId] ?? $this->refusedAbout[(string) $write->email] ?? null;
        if ($about !== null) {
            return $about;
        }
        $person = $this->personOf($write);
        if ($person instanceof Refusal) {
            return $person;
        }
        if ($write->wanted === SourceRollWanted::Added) {
            return $person === null ? $this->add($write) : new RollWritten($person, false);
        }
        if ($person === null) {
            return new Refusal(RefusalCode::NotFound, 'The source holds no record for this person, so there is nothing to change.', 'The fake source found no record by the id or the email address.');
        }
        $held = $this->membershipsOf($person);
        $inForce = $write->wanted === SourceRollWanted::InForce;
        if ($inForce && $held === []) {
            return new Refusal(RefusalCode::InvalidArgument, 'The record holds no membership at the source, so it is not put in force there.', 'The write in force keeps the level a record has.');
        }
        foreach ($held as $index) {
            if ($inForce && ($this->records[$index]->fields[ImportFields::RENEWS_AUTOMATICALLY] ?? null) !== false) {
                return new Refusal(RefusalCode::InvalidArgument, 'The record renews automatically at the source, or whether it does is not given, so it is not put in force there.', 'The fake source puts in force only a record that says it does not renew automatically.');
            }
        }
        $changed = false;
        $records = $this->records;
        foreach ($held as $index) {
            $fields = $records[$index]->fields;
            $wantedFields = $inForce
                ? [...$fields, ImportFields::IN_FORCE => true, ImportFields::PAID_THROUGH => $write->paidThrough, ImportFields::STANDING => 'good']
                : [...$fields, ImportFields::IN_FORCE => false];
            if ($wantedFields !== $fields) {
                $records[$index] = new ImportedRecord(ImportType::Memberships, $records[$index]->externalId, $wantedFields, $records[$index]->changedAt);
                $changed = true;
            }
        }
        $this->records = array_values($records);
        if ($changed) {
            $this->changes++;
        }

        return new RollWritten($person, $changed);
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
     * Fetch one page of the records of a type.
     *
     * @param  ImportRequest  $request  What to read.
     */
    #[\Override]
    public function fetch(ImportRequest $request): ImportPage|Refusal
    {
        $offset = 0;
        if ($request->cursor !== null) {
            if (preg_match('/^'.self::CURSOR.'(\d+)$/', $request->cursor, $match) !== 1) {
                return StandardRefusals::invalidArgument(['cursor' => 'This is not a cursor this source gave.']);
            }
            $offset = (int) $match[1];
        }
        if (isset($this->unread[$request->type->value])) {
            return new ImportPage([], null, $this->unread[$request->type->value]);
        }
        if ($request->outline && ! in_array($request->type, [ImportType::Invoices, ImportType::Payments, ImportType::Events], true)) {
            return StandardRefusals::invalidArgument(['outline' => 'This source gives no outline of '.$request->type->value.'.']);
        }
        $people = $request->onlyPeople === null ? null : array_fill_keys($request->onlyPeople, true);
        $only = $request->onlyRecords === null ? null : array_fill_keys($request->onlyRecords, true);
        $matching = array_values(array_filter($this->records, static fn (ImportedRecord $record): bool => $record->type === $request->type
            && ($only === null || isset($only[$record->externalId]))
            && ($request->changedSince === null || ($record->changedAt !== null && $record->changedAt > $request->changedSince))
            && ($people === null || isset($people[$record->type === ImportType::People ? $record->externalId : (string) ImportFields::text($record->fields, ImportFields::PERSON_REFERENCE)]))));
        $records = array_slice($matching, $offset, $request->limit);
        if ($request->outline) {
            $records = array_map(self::outlineOf(...), $records);
        }
        $next = $offset + count($records);

        return new ImportPage($records, $next < count($matching) ? self::CURSOR.$next : null);
    }

    /**
     * A record as its source's list shows it: without the lines of an invoice, without what a payment
     * pays, and without an event's description and meetings.
     *
     * @param  ImportedRecord  $record  The record in full.
     */
    private static function outlineOf(ImportedRecord $record): ImportedRecord
    {
        $fields = array_filter($record->fields, static fn (string $name): bool => ! str_starts_with($name, 'lines.') && ! str_starts_with($name, 'pays.')
            && ($record->type !== ImportType::Events || ($name !== ImportFields::DESCRIPTION && ! str_starts_with($name, 'meetings.'))), ARRAY_FILTER_USE_KEY);

        return new ImportedRecord($record->type, $record->externalId, $fields, $record->changedAt);
    }

    /**
     * It gives one line of detail of itself, as a plugin that declares it may.
     *
     * @return list<PluginFact>
     */
    #[\Override]
    public function details(): array
    {
        return [new PluginFact('Type', 'A fake source in memory')];
    }

    /**
     * None: it meets no problem with its settings that it keeps.
     *
     * @return list<PluginProblem>
     */
    #[\Override]
    public function problems(): array
    {
        return [];
    }

    /**
     * Its id for the record of the person a write is about: by the id given, and else by the email address.
     *
     * @param  RollWrite  $write  The write.
     * @return string|Refusal|null Null where it holds none; a refusal where two have the address.
     */
    private function personOf(RollWrite $write): string|Refusal|null
    {
        $people = array_values(array_filter($this->records, static fn (ImportedRecord $record): bool => $record->type === ImportType::People));
        if ($write->byLink()) {
            foreach ($people as $record) {
                if ($record->externalId === $write->sourcePersonId) {
                    return $record->externalId;
                }
            }

            return new Refusal(RefusalCode::NotFound, 'The record this person is linked to is no longer at the source, so nothing is written for them.', 'The fake source holds no record of the linked id.');
        }
        $found = array_values(array_filter($people, static fn (ImportedRecord $record): bool => mb_strtolower((string) ImportFields::text($record->fields, ImportFields::EMAIL)) === mb_strtolower((string) $write->email)));
        if (count($found) > 1) {
            return new Refusal(RefusalCode::InvalidArgument, 'More than one record at the source has this person\'s email address, and none is chosen.', 'The fake source holds two records of one address.');
        }
        $record = $found[0] ?? null;
        if ($record !== null && ! $write->namesMatch((string) ImportFields::text($record->fields, ImportFields::NAME), '')) {
            return new Refusal(RefusalCode::InvalidArgument, 'A record at the source has this person\'s email address under another name, so it is not taken for theirs.', 'The fake source holds the address under another name.');
        }

        return $record?->externalId;
    }

    /**
     * The record a write would be made to, found as the write finds it, with nothing written and no write
     * counted.
     *
     * @param  RollWrite  $write  The write.
     */
    #[\Override]
    public function findMembership(RollWrite $write): string|Refusal|null
    {
        if (! $this->writeKey) {
            return new Refusal(RefusalCode::Unavailable, 'No key to write the roll is set.', 'The fake source was given no key to write.');
        }

        return $this->personOf($write);
    }

    /**
     * Add a record of a person, with a record of their membership in force on the level asked.
     *
     * @param  RollWrite  $write  The write, to add.
     */
    private function add(RollWrite $write): RollWritten
    {
        $id = self::ADDED.(count($this->writes)).'-'.substr(hash('sha256', (string) $write->email), 0, 8);
        $this->records[] = new ImportedRecord(ImportType::People, $id, [ImportFields::NAME => trim($write->firstName.' '.$write->lastName), ImportFields::EMAIL => $write->email]);
        $this->records[] = new ImportedRecord(ImportType::Memberships, $id.':'.$write->sourcePlanId, [ImportFields::PERSON_REFERENCE => $id, ImportFields::PLAN_REFERENCE => $write->sourcePlanId, ImportFields::IN_FORCE => true, ImportFields::RENEWS_AUTOMATICALLY => false, ImportFields::STANDING => 'good']);
        $this->changes++;

        return new RollWritten($id, true);
    }

    /**
     * Where its records of memberships of a person's record are, in its list.
     *
     * @param  string  $personReference  Its id for the person's record.
     * @return list<int>
     */
    private function membershipsOf(string $personReference): array
    {
        $found = [];
        foreach ($this->records as $index => $record) {
            if ($record->type === ImportType::Memberships && ImportFields::text($record->fields, ImportFields::PERSON_REFERENCE) === $personReference) {
                $found[] = $index;
            }
        }

        return $found;
    }
}
