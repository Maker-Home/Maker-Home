<?php

declare(strict_types=1);

namespace App\Services\Audit;

use App\Contracts\AuditReadAllowance;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\AddressVoucher;
use App\Enums\AuditAction;
use App\Enums\AuditClass;
use App\Enums\AuditEntryType;
use App\Enums\CredentialType;
use App\Support\Api\CursorPager;
use App\Support\Api\PageRequest;
use App\Support\Audit\Actor;
use App\Support\Audit\AuditEntryView;
use App\Support\Audit\AuditFieldChange;
use App\Support\Audit\AuditFilter;
use App\Support\Audit\AuditPage;
use App\Support\Audit\AuditTransactionPage;
use App\Support\Audit\AuditTransactionView;
use App\Support\Audit\PersonFieldRecords;
use App\Support\Audit\PersonRecordReferences;
use App\Support\Refusal;
use App\Support\Secrets\Keyring;
use App\Support\Secrets\UnreadableSecret;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;
use Psr\Log\LoggerInterface;

/**
 * Reads the audit trail (docs/design.md AUD-7, AUD-9): one record's history, one person's, a span of
 * time, or any mix of the contract's filters, newest first, a page at a time.
 *
 * A page ends where the next begins: it is paged by the shared pager on the entries' positions, and the
 * caller passes back the cursor the page gave. The reader decides nothing about permission. The operation's permission
 * has already let the caller read the trail. A sensitive field's kept-apart values are shown only where
 * the field is a person's ({@see PersonFieldRecords}) and the allowance it is handed says the caller may
 * see that field on that person, as the record stood at that entry: those are decrypted and shown, and
 * every other sensitive change is shown without values, as one whose values were removed is. A value of
 * an entry that moved its record from one person to another belonged to both, and is shown only to a
 * caller who may see it on each. A secret field never has values to show.
 *
 * What is about a person is their own record, what they did, what was done for them, and every record
 * of theirs: one whose `personId` named them at any entry (a contact point, a membership, a role given,
 * a suspension, a second factor), or another field its model declares names a person it belongs to (a
 * household or a membership they pay for, a guardianship of theirs as guardian), one their household
 * member's place names (the household), and one that refers to a record of theirs, followed a few steps
 * down (the household's memberships, a membership's paid period, a period's correction). An entry keeps a reference as the
 * referred record's public id and keeps no other value that is one, so a record refers to another when
 * one of its entries holds that id as a field's before or after. The person's records are found first,
 * through the index on what entries changed, and the page is then read from each type of their records,
 * from what they did and from what was done for them, each through its own index, newest first.
 *
 * The trail is also read by transaction (AUD-1): every entry one commit wrote carries the transaction's
 * id, and a page of transactions is paged on the first entry of each that the filter finds, an entry no
 * entry of its transaction before it matches, so each transaction is found once and the page is read
 * through the same indexes as a page of entries, whatever the trail holds. The transactions found are then
 * read in one query, each to as many entries as the page's limit, those the filter matched first, so what
 * was asked for is always among them, with the count of all it holds. An entry
 * written before the trail kept the id is a transaction of its own.
 */
final readonly class AuditReader
{
    /** The page size when none is asked for. */
    public const int DEFAULT_LIMIT = 50;

    /** The largest page (SEC-48). */
    public const int MAXIMUM_LIMIT = 200;

    /** The field, as the trail names it, by which a record names the person it belongs to. */
    private const string PERSON_FIELD = 'personId';

    /** How many steps down from a person's own records the records that refer to them are followed. */
    private const int REFERENCE_STEPS = 3;

    /** The columns a page reads of the entries it finds before it reads them whole. */
    private const array FIRST_COLUMNS = ['id', 'sequence', 'public_id', 'transaction_id'];

    /** How many of a person's records one call follows to the records that refer to them, by default. */
    public const int RECORD_CEILING = 10_000;

    /**
     * @param  ConnectionResolverInterface  $connections  The database.
     * @param  Keyring  $keyring  Decrypts the values kept apart.
     * @param  PersonFieldRecords  $personFields  Which kept-apart values are a person's, and whose.
     * @param  LoggerInterface  $log  Where a kept-apart value that does not decrypt is reported.
     * @param  PersonRecordReferences  $references  Which references make a record a person's, beside `personId`.
     * @param  CursorPager  $pager  Counts the entries a filter asks for, where a page's total is asked.
     * @param  int  $recordCeiling  How many of a person's records one call follows to the records that refer
     *                              to them; past it the search stops, and a warning says so.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private Keyring $keyring,
        private PersonFieldRecords $personFields,
        private LoggerInterface $log,
        private PersonRecordReferences $references,
        private CursorPager $pager,
        private int $recordCeiling = self::RECORD_CEILING,
    ) {}

    /**
     * When records of one type that referred to records by one of their fields were last removed: the
     * history a derived fact reads when the row that held it is gone, such as when a person last lost a
     * guardian. A reference is matched as the entry keeps it, by the public id of the record referred
     * to, and only in an ordinary field. One query answers for every record asked, so what it costs does
     * not grow with how many are asked.
     *
     * @param  string  $recordType  The type of the record removed, as entries name it.
     * @param  string  $field  The field that referred, as entries name it (`personId`).
     * @param  list<string>  $publicIds  The public ids referred to.
     * @return array<string, CarbonImmutable> When each was last referred to by a record removed, by the
     *                                        public id; one never referred to so is not there.
     */
    public function lastRemovalsReferring(string $recordType, string $field, array $publicIds): array
    {
        if ($publicIds === []) {
            return [];
        }
        $rows = $this->connections->connection()->table(WriteGuard::AUDIT_ENTRIES)
            ->crossJoin(new Expression('LATERAL jsonb_array_elements('.WriteGuard::AUDIT_ENTRIES.'.changes) AS change'))
            ->where('record_type', $recordType)->where('action', AuditAction::Deleted->value)
            ->whereRaw("change->>'field' = ?", [$field])
            ->whereIn(new Expression("change->>'before'"), $publicIds)
            ->groupByRaw("change->>'before'")
            ->selectRaw("change->>'before' AS referred, max(".WriteGuard::AUDIT_ENTRIES.'.created_at) AS at')
            ->get();
        $last = [];
        foreach ($rows as $row) {
            /** @var object{referred: string, at: string} $row */
            $last[(string) $row->referred] = CarbonImmutable::parse((string) $row->at)->utc();
        }

        return $last;
    }

    /**
     * What one field of some records of one type referred to when each was made: the history a part reads
     * of a record that is gone by the time it hears of the change, such as the registration a check-in
     * removed was of. A reference is matched as the entry keeps it, by the public id of the record referred
     * to, and only in an ordinary field. One query answers for every record asked.
     *
     * @param  string  $recordType  The type of the records, as entries name it.
     * @param  string  $field  The field that referred, as entries name it (`registrationId`).
     * @param  list<string>  $publicIds  The records' public ids.
     * @return array<string, string> The public id referred to, by the record's public id; a record whose
     *                               making is not on the trail, or that referred to nothing, is not there.
     */
    public function referredWhenMade(string $recordType, string $field, array $publicIds): array
    {
        if ($publicIds === []) {
            return [];
        }
        $rows = $this->connections->connection()->table(WriteGuard::AUDIT_ENTRIES)
            ->crossJoin(new Expression('LATERAL jsonb_array_elements('.WriteGuard::AUDIT_ENTRIES.'.changes) AS change'))
            ->where('record_type', $recordType)->where('action', AuditAction::Created->value)
            ->whereIn('record_public_id', $publicIds)
            ->whereRaw("change->>'field' = ?", [$field])
            ->whereRaw("change->>'after' IS NOT NULL")
            ->selectRaw("record_public_id, change->>'after' AS referred")
            ->get();
        $referred = [];
        foreach ($rows as $row) {
            /** @var object{record_public_id: string, referred: string} $row */
            $referred[(string) $row->record_public_id] = (string) $row->referred;
        }

        return $referred;
    }

    /**
     * The records of one type that had one field changed in a span of time: the history a summary reads,
     * such as which integration keys were given a new secret on a day. A secret field is matched by its
     * name alone; its value is never read. One query answers, whatever the span holds.
     *
     * @param  string  $recordType  The type of record, as entries name it.
     * @param  string  $field  The field, as entries name it (`secretHash`).
     * @param  \DateTimeInterface  $from  From this moment.
     * @param  \DateTimeInterface  $to  To before this one.
     * @return list<string> The records' public ids, each once, in the order of their first such change.
     */
    public function changedBetween(string $recordType, string $field, \DateTimeInterface $from, \DateTimeInterface $to): array
    {
        $rows = $this->connections->connection()->table(WriteGuard::AUDIT_ENTRIES)
            ->crossJoin(new Expression('LATERAL jsonb_array_elements('.WriteGuard::AUDIT_ENTRIES.'.changes) AS change'))
            ->where('record_type', $recordType)->where('action', AuditAction::Updated->value)
            ->whereRaw("change->>'field' = ?", [$field])
            ->where(WriteGuard::AUDIT_ENTRIES.'.created_at', '>=', CarbonImmutable::instance($from)->utc()->format('Y-m-d H:i:s.uP'))
            ->where(WriteGuard::AUDIT_ENTRIES.'.created_at', '<', CarbonImmutable::instance($to)->utc()->format('Y-m-d H:i:s.uP'))
            ->groupBy('record_public_id')
            ->selectRaw('record_public_id, min(sequence) AS first')
            ->orderBy('first')
            ->get();

        return array_values(array_map(static fn (object $row): string => (string) ($row->record_public_id ?? ''), $rows->all()));
    }

    /**
     * Of some records of one type, those that a change of one field after they were made reached, from
     * anywhere but one origin: the history a one-off reads to leave alone what a person has written since
     * a record was made, such as a program's description since the import made it. A secret field is matched
     * by its name alone; its value is never read. One query answers for every record asked.
     *
     * @param  string  $recordType  The type of the records, as entries name it.
     * @param  string  $field  The field, as entries name it (`description`).
     * @param  list<string>  $publicIds  The records' public ids.
     * @param  ActorOrigin  $except  The origin whose changes are not counted.
     * @return list<string> The public ids of those a change reached, each once, in ascending order.
     */
    public function changedSinceMade(string $recordType, string $field, array $publicIds, ActorOrigin $except): array
    {
        if ($publicIds === []) {
            return [];
        }
        $rows = $this->connections->connection()->table(WriteGuard::AUDIT_ENTRIES)
            ->crossJoin(new Expression('LATERAL jsonb_array_elements('.WriteGuard::AUDIT_ENTRIES.'.changes) AS change'))
            ->where('record_type', $recordType)->where('action', AuditAction::Updated->value)
            ->whereIn('record_public_id', $publicIds)
            ->where('actor_origin', '<>', $except->value)
            ->whereRaw("change->>'field' = ?", [$field])
            ->distinct()->orderBy('record_public_id')
            ->pluck('record_public_id');

        return array_values(array_map(strval(...), $rows->all()));
    }

    /**
     * Every change of one ordinary field of the records of one type in a span of time, and for each record
     * the last change before the span: the history a report reads of how long a field held a value, such
     * as how long a tool was out of service. Only an ordinary field keeps its values on the trail, so a
     * sensitive or a secret one gives nothing. One query answers, whatever the span holds.
     *
     * @param  string  $recordType  The type of record, as entries name it.
     * @param  string  $field  The field, as entries name it (`outOfServiceSince`).
     * @param  \DateTimeInterface  $from  The span starts at this moment.
     * @param  \DateTimeInterface  $to  It ends before this one.
     * @return list<array{recordId: string, at: CarbonImmutable, after: ?string}> Each change with its
     *                                                                            record's public id, its
     *                                                                            moment and the value
     *                                                                            after, null for none; by
     *                                                                            record, then in the
     *                                                                            trail's order.
     */
    public function changesWithLastBefore(string $recordType, string $field, \DateTimeInterface $from, \DateTimeInterface $to): array
    {
        $start = CarbonImmutable::instance($from)->utc()->format('Y-m-d H:i:s.uP');
        $found = $this->connections->connection()->table(WriteGuard::AUDIT_ENTRIES)
            ->crossJoin(new Expression('LATERAL jsonb_array_elements('.WriteGuard::AUDIT_ENTRIES.'.changes) AS change'))
            ->where('record_type', $recordType)
            ->whereRaw("change->>'field' = ?", [$field])
            ->whereRaw("change->>'auditClass' = ?", [AuditClass::Ordinary->value])
            ->where(WriteGuard::AUDIT_ENTRIES.'.created_at', '<', CarbonImmutable::instance($to)->utc()->format('Y-m-d H:i:s.uP'))
            ->selectRaw(
                "record_public_id, created_at, sequence, change->>'after' AS after, created_at >= ? AS within, "
                .'row_number() OVER (PARTITION BY record_public_id, created_at >= ? ORDER BY sequence DESC) AS back',
                [$start, $start],
            );
        $rows = $this->connections->connection()->table($found, 'found')
            ->where(static fn (Builder $query): Builder => $query->where('within', true)->orWhere('back', 1))
            ->orderBy('record_public_id')->orderBy('sequence')
            ->get(['record_public_id', 'created_at', 'after']);
        $changes = [];
        foreach ($rows as $row) {
            /** @var object{record_public_id: ?string, created_at: string, after: ?string} $row */
            $changes[] = ['recordId' => (string) $row->record_public_id, 'at' => CarbonImmutable::parse($row->created_at)->utc(), 'after' => $row->after];
        }

        return $changes;
    }

    /**
     * What an integration key vouched for since a moment, of some types of records made or changed: the
     * history the written response to a frontend's host that was read takes, to find who typed or was
     * shown a secret through that frontend (docs/design.md SEC-29, SEC-19). Each entry is given with the
     * person whose record it was: the `personId` its own changes name, else the one the record's earliest
     * entry named, else the person who acted. A secret field is never read. One query answers, oldest
     * first.
     *
     * @param  string  $integrationKeyId  The key's public id, as entries name the key that vouched.
     * @param  \DateTimeInterface  $since  From this moment.
     * @param  list<string>  $recordTypes  The types of record, as entries name them (`signInSession`).
     * @return list<array{personId: ?string, recordType: string, action: string, at: CarbonImmutable}>
     */
    public function vouchedBy(string $integrationKeyId, \DateTimeInterface $since, array $recordTypes): array
    {
        if ($recordTypes === []) {
            return [];
        }
        $entries = WriteGuard::AUDIT_ENTRIES;
        $rows = $this->connections->connection()->table($entries.' AS vouched')
            ->where('vouched.vouching_integration_key_id', $integrationKeyId)
            ->where('vouched.created_at', '>=', CarbonImmutable::instance($since)->utc()->format('Y-m-d H:i:s.uP'))
            ->whereIn('vouched.record_type', $recordTypes)
            ->orderBy('vouched.sequence')
            ->selectRaw('vouched.record_type, vouched.action, vouched.created_at, COALESCE('
                ."(SELECT own->>'after' FROM jsonb_array_elements(vouched.changes) AS own WHERE own->>'field' = ? LIMIT 1), "
                ."(SELECT made->>'after' FROM {$entries} AS earliest CROSS JOIN LATERAL jsonb_array_elements(earliest.changes) AS made "
                ."WHERE earliest.record_type = vouched.record_type AND earliest.record_public_id = vouched.record_public_id AND made->>'field' = ? "
                .'ORDER BY earliest.sequence LIMIT 1), vouched.actor_person_id) AS person_id', [self::PERSON_FIELD, self::PERSON_FIELD])
            ->get();
        $found = [];
        foreach ($rows as $row) {
            /** @var object{record_type: string, action: string, created_at: string, person_id: ?string} $row */
            $found[] = [
                'personId' => $row->person_id,
                'recordType' => $row->record_type,
                'action' => $row->action,
                'at' => CarbonImmutable::parse($row->created_at)->utc(),
            ];
        }

        return $found;
    }

    /**
     * One page of the entries a filter asks for, newest first, paged by the shared pager on the
     * entries' positions.
     *
     * @param  AuditFilter  $filter  Which entries.
     * @param  AuditReadAllowance  $allowance  What the caller may see.
     * @param  PageRequest  $page  The page asked for: its cursor, its limit, and whether it carries how many
     *                             entries the filter asks for on every page, counted to one past the count's
     *                             limit ({@see CursorPager::countUpTo()}).
     * @return AuditPage|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     *
     * @throws \JsonException When an entry's changes are not JSON, or a filter cannot be written as JSON.
     */
    public function read(AuditFilter $filter, AuditReadAllowance $allowance, PageRequest $page = new PageRequest(null, self::DEFAULT_LIMIT)): AuditPage|Refusal
    {
        $notFollowed = 0;
        if ($filter->aboutPersonId === null) {
            $query = $this->connections->connection()->table(WriteGuard::AUDIT_ENTRIES);
            $this->applyFilter($query, $filter);
            $paged = $this->pager->page($query->orderByDesc('sequence'), $page);
            if ($paged instanceof Refusal) {
                return $paged;
            }
            $rows = $paged->items;
        } else {
            $ids = array_values(array_unique([$filter->aboutPersonId, ...$filter->mergedPersonIds]));
            [$records, $notFollowed] = $this->recordsOf($ids, $filter->personRecordType);
            $paged = $this->pager->page(
                $this->personUnion($filter, $ids, $records, $page->limit)->orderByDesc('sequence'),
                $page,
                $this->personUnion($filter, $ids, $records, CursorPager::COUNT_LIMIT),
            );
            if ($paged instanceof Refusal) {
                return $paged;
            }
            $found = array_map(static fn (object $row): int => (int) ((array) $row)['id'], $paged->items);
            $rows = $found === [] ? [] : array_values($this->connections->connection()->table(WriteGuard::AUDIT_ENTRIES)->whereIn('id', $found)->orderByDesc('sequence')->get()->all());
        }
        /** @var list<object> $rows */
        $values = $this->keptApartValues($rows, $allowance);
        $entries = array_map(fn (object $row): AuditEntryView => $this->view($row, $values), $rows);

        return new AuditPage($entries, $paged->nextCursor, $paged->previousCursor, $notFollowed, $paged->totalSize, $paged->totalSizeIsMore);
    }

    /**
     * One page of the transactions a filter finds, newest first: a transaction is found where any of its
     * entries matches, and is answered with the entries it committed, those the filter matched first and
     * then the rest, each part oldest first, as many as the page's limit, with how many it holds in all, so a longer one is read on under its own filter. It is paged
     * by the shared pager on the position of the first entry of each transaction the filter finds, and a
     * person's history keeps its ceiling of the records it follows.
     *
     * @param  AuditFilter  $filter  Which transactions: those holding an entry it asks for.
     * @param  AuditReadAllowance  $allowance  What the caller may see.
     * @param  PageRequest  $page  The page asked for, as {@see read()} takes it; the total counts transactions.
     * @return AuditTransactionPage|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     *
     * @throws \JsonException When an entry's changes are not JSON, or a filter cannot be written as JSON.
     */
    public function readTransactions(AuditFilter $filter, AuditReadAllowance $allowance, PageRequest $page = new PageRequest(null, self::DEFAULT_LIMIT)): AuditTransactionPage|Refusal
    {
        $notFollowed = 0;
        $person = null;
        if ($filter->aboutPersonId === null) {
            $query = $this->connections->connection()->table(WriteGuard::AUDIT_ENTRIES)->select(self::FIRST_COLUMNS);
            $this->applyFilter($query, $filter);
            $this->firstOfTransaction($query, $filter, null);
            $paged = $this->pager->page($query->orderByDesc('sequence'), $page);
        } else {
            $ids = array_values(array_unique([$filter->aboutPersonId, ...$filter->mergedPersonIds]));
            [$records, $notFollowed] = $this->recordsOf($ids, $filter->personRecordType);
            $person = [$ids, $records];
            $paged = $this->pager->page(
                $this->personUnion($filter, $ids, $records, $page->limit, true)->orderByDesc('sequence'),
                $page,
                $this->personUnion($filter, $ids, $records, CursorPager::COUNT_LIMIT, true),
            );
        }
        if ($paged instanceof Refusal) {
            return $paged;
        }
        $stamps = [];
        $alone = [];
        foreach ($paged->items as $first) {
            /** @var object{id: int|string, transaction_id: ?string} $first */
            if ($first->transaction_id === null) {
                $alone[] = (int) $first->id;
            } else {
                $stamps[] = (string) $first->transaction_id;
            }
        }
        $rows = [];
        $counts = [];
        if ($paged->items !== []) {
            // Each transaction's first page of entries, those the filter matched first, with how many it holds in all.
            $entries = WriteGuard::AUDIT_ENTRIES;
            $matched = $this->connections->connection()->table($entries.' AS matched')->selectRaw('0')
                ->whereColumn('matched.id', $entries.'.id');
            // The columns the filter names, unqualified, are the matched entry's.
            $this->applyFilter($matched, $filter);
            if ($person !== null) {
                $this->wherePerson($matched, $person[0], $person[1], 'matched');
            }
            $ranked = $this->connections->connection()->table($entries)
                ->where(static fn (Builder $query): Builder => $query->whereIn('transaction_id', $stamps)->orWhereIn('id', $alone))
                ->select($entries.'.*')->selectSub($matched->limit(1), 'match_rank');
            $numbered = $this->connections->connection()->table($ranked, 'ranked')
                ->selectRaw('*, row_number() OVER (PARTITION BY COALESCE(transaction_id, public_id) ORDER BY COALESCE(match_rank, 1), sequence) AS place_in_transaction, '
                    .'count(*) OVER (PARTITION BY COALESCE(transaction_id, public_id)) AS entries_in_transaction');
            $rows = array_values($this->connections->connection()->table($numbered, 'numbered')
                ->where('place_in_transaction', '<=', $page->limit)->orderBy('place_in_transaction')->get()->all());
            foreach ($rows as $row) {
                /** @var object{public_id: string, transaction_id: ?string, entries_in_transaction: int|string} $row */
                $counts[$row->transaction_id ?? $row->public_id] = (int) $row->entries_in_transaction;
            }
        }
        /** @var list<object> $rows */
        $values = $this->keptApartValues($rows, $allowance);
        $byTransaction = [];
        foreach ($rows as $row) {
            $entry = $this->view($row, $values);
            $byTransaction[$entry->transactionKey()][] = $entry;
        }
        $transactions = [];
        foreach ($paged->items as $first) {
            /** @var object{public_id: string, transaction_id: ?string} $first */
            $key = $first->transaction_id ?? $first->public_id;
            $entries = $byTransaction[$key] ?? [];
            if ($entries !== []) {
                $transactions[] = new AuditTransactionView($key, $entries, $counts[$key] ?? count($entries));
            }
        }

        return new AuditTransactionPage($transactions, $paged->nextCursor, $paged->previousCursor, $notFollowed, $paged->totalSize, $paged->totalSizeIsMore);
    }

    /**
     * Narrow a query of matching entries to the first of each transaction: an entry written before the
     * trail kept the transaction's id, or one that no entry of its transaction before it matches. Each
     * transaction is then found once, and the test is one look in the index of a transaction's entries.
     *
     * @param  Builder  $query  The query over the entries, already narrowed to the filter.
     * @param  AuditFilter  $filter  The filter the entries before it are matched against.
     * @param  ?array{0: list<string>, 1: array<string, list<string>>}  $person  For a person's history, their ids and their records' ids by type, which an entry before it is matched against too.
     *
     * @throws \JsonException When a value cannot be written as JSON.
     */
    private function firstOfTransaction(Builder $query, AuditFilter $filter, ?array $person): void
    {
        $entries = WriteGuard::AUDIT_ENTRIES;
        $query->where(function (Builder $first) use ($entries, $filter, $person): void {
            $first->whereNull($entries.'.transaction_id')->orWhereNotExists(function (Builder $earlier) use ($entries, $filter, $person): void {
                // The columns the filter names, unqualified, are the earlier entry's.
                $earlier->selectRaw('1')->from($entries.' AS earlier')
                    ->whereColumn('earlier.transaction_id', $entries.'.transaction_id')
                    ->whereColumn('earlier.sequence', '<', $entries.'.sequence');
                $this->applyFilter($earlier, $filter);
                if ($person !== null) {
                    $this->wherePerson($earlier, $person[0], $person[1], 'earlier');
                }
            });
        });
    }

    /**
     * Narrow a query of entries under an alias to those about a person: done by them, done for them, or about
     * one of their records.
     *
     * @param  Builder  $query  The query.
     * @param  list<string>  $ids  The person's ids: theirs and those merged into theirs.
     * @param  array<string, list<string>>  $records  Their records' ids, by type.
     * @param  'earlier'|'matched'  $alias  The alias the entries are read under in the query.
     */
    private function wherePerson(Builder $query, array $ids, array $records, string $alias): void
    {
        // The statements are written out for each alias, so no text of a statement is built from a value.
        [$actor, $for, $record] = $alias === 'earlier'
            ? ['earlier.actor_person_id = ANY(?::text[])', 'earlier.for_person_id = ANY(?::text[])', 'earlier.record_type = ? AND earlier.record_public_id = ANY(?::text[])']
            : ['matched.actor_person_id = ANY(?::text[])', 'matched.for_person_id = ANY(?::text[])', 'matched.record_type = ? AND matched.record_public_id = ANY(?::text[])'];
        $query->where(static function (Builder $about) use ($ids, $records, $actor, $for, $record): void {
            $about->whereRaw($actor, [self::textArray($ids)])->orWhereRaw($for, [self::textArray($ids)]);
            foreach ($records as $type => $recordIds) {
                $about->orWhereRaw($record, [$type, self::textArray($recordIds)]);
            }
        });
    }

    /**
     * The union of a person's branches: what they did, what was done for them, and each type of their
     * records, each through its own index, newest first and cut at one more than the limit; the pager
     * adds the cursor's condition to every branch.
     *
     * @param  AuditFilter  $filter  Which entries.
     * @param  list<string>  $ids  The person's ids: theirs and those merged into theirs.
     * @param  array<string, list<string>>  $records  Their records' ids, by type.
     * @param  int  $limit  How many each branch is cut at, less one.
     * @param  bool  $firstOfTransaction  Whether each branch keeps only the first entry of each transaction
     *                                    that is about the person, so a transaction is one row of the union.
     *
     * @throws \JsonException When a value cannot be written as JSON.
     */
    private function personUnion(AuditFilter $filter, array $ids, array $records, int $limit, bool $firstOfTransaction = false): Builder
    {
        $person = $firstOfTransaction ? [$ids, $records] : null;
        $union = $this->branch($filter, $limit, $person)->whereRaw('actor_person_id = ANY(?::text[])', [self::textArray($ids)]);
        $union->union($this->branch($filter, $limit, $person)->whereRaw('for_person_id = ANY(?::text[])', [self::textArray($ids)]));
        foreach ($records as $type => $recordIds) {
            $union->union($this->branch($filter, $limit, $person)->where('record_type', $type)->whereRaw('record_public_id = ANY(?::text[])', [self::textArray($recordIds)]));
        }

        return $union;
    }

    /**
     * One branch of a person's entries: the filter's other conditions, newest first, one more than the
     * page, the entry's row key, position and transaction only. The caller narrows it to the branch's own
     * index.
     *
     * @param  AuditFilter  $filter  The conditions.
     * @param  int  $limit  The page size.
     * @param  ?array{0: list<string>, 1: array<string, list<string>>}  $person  Where only the first entry of each transaction is kept, the person's ids and their records' ids by type.
     *
     * @throws \JsonException When a value cannot be written as JSON.
     */
    private function branch(AuditFilter $filter, int $limit, ?array $person = null): Builder
    {
        $branch = $this->connections->connection()->table(WriteGuard::AUDIT_ENTRIES)->select(self::FIRST_COLUMNS);
        $this->applyFilter($branch, $filter);
        if ($person !== null) {
            $this->firstOfTransaction($branch, $filter, $person);
        }

        return $branch->orderByDesc('sequence')->limit($limit + 1);
    }

    /**
     * The person's records, by type: their own record, every record whose `personId`, or a field its
     * model declares names a person it belongs to ({@see PersonRecordReferences::ownerFields()}), named
     * them at any entry, every record one of those names as shared (a household member's place names its
     * household), and every record that refers to one of those, followed {@see REFERENCE_STEPS} steps
     * down. Once more records are found than the ceiling, no further step is searched, and a warning is
     * logged: each step searches the index twice for every record found, so the ceiling bounds one call.
     * The records found last, whose referring records were not searched, are counted, so the answer says
     * the history was cut short and by how many records it was.
     *
     * @param  list<string>  $ids  The person's ids: theirs and those of the records merged into theirs.
     * @param  string  $personRecordType  The type of a person's own record.
     * @return array{0: array<string, list<string>>, 1: int} Record ids by type, and how many records were
     *                                                       not followed: none when the history is whole.
     *
     * @throws \JsonException When a value cannot be written as JSON.
     */
    private function recordsOf(array $ids, string $personRecordType): array
    {
        $found = [$personRecordType => array_fill_keys($ids, true)];
        $named = [];
        foreach ($ids as $id) {
            foreach ([self::PERSON_FIELD, ...$this->references->ownerFields()] as $field) {
                foreach (['after', 'before'] as $side) {
                    $named[] = [['field' => $field, $side => $id]];
                }
            }
        }
        $step = $this->recordsMatching($named);
        $notFollowed = 0;
        for ($steps = 0; $step !== []; $steps++) {
            $new = [];
            $newByType = [];
            foreach ($step as $type => $recordIds) {
                foreach (array_keys($recordIds) as $recordId) {
                    if (! isset($found[$type][$recordId])) {
                        $found[$type][$recordId] = true;
                        $new[] = (string) $recordId;
                        $newByType[$type][] = (string) $recordId;
                    }
                }
            }
            foreach ($this->sharedRecords($newByType) as $type => $recordIds) {
                foreach ($recordIds as $recordId) {
                    if (! isset($found[$type][$recordId])) {
                        $found[$type][$recordId] = true;
                        $new[] = $recordId;
                    }
                }
            }
            if ($new === [] || $steps === self::REFERENCE_STEPS) {
                break;
            }
            $followed = array_sum(array_map('count', $found));
            if ($followed > $this->recordCeiling) {
                // What one call costs grows with every record a person ever had; past the ceiling the deeper records are left out.
                $this->log->warning('A person\'s history reached the ceiling of records followed', ['personId' => $ids[0], 'records' => $followed, 'ceiling' => $this->recordCeiling]);
                $notFollowed = count($new);

                break;
            }
            $referring = [];
            foreach ($new as $recordId) {
                foreach (['after', 'before'] as $side) {
                    $referring[] = [[$side => $recordId]];
                }
            }
            $step = $this->recordsMatching($referring);
        }

        return [array_map(static fn (array $recordIds): array => array_map('strval', array_keys($recordIds)), $found), $notFollowed];
    }

    /**
     * The records that records of a sharing type named, at any entry, in a field declared shared: a
     * household member's place names its household.
     *
     * @param  array<string, list<string>>  $byType  Record ids by type.
     * @return array<string, list<string>> The records named, by their type.
     */
    private function sharedRecords(array $byType): array
    {
        $named = [];
        foreach ($byType as $type => $recordIds) {
            $fields = $this->references->sharedFields($type);
            if ($fields === []) {
                continue;
            }
            $rows = $this->connections->connection()->table(WriteGuard::AUDIT_ENTRIES)
                ->crossJoin(new Expression('LATERAL jsonb_array_elements('.WriteGuard::AUDIT_ENTRIES.'.changes) AS change'))
                ->where('record_type', $type)->whereRaw('record_public_id = ANY(?::text[])', [self::textArray($recordIds)])
                ->whereIn(new Expression("change->>'field'"), array_keys($fields))
                ->distinct()->selectRaw("change->>'field' AS field, change->>'before' AS before, change->>'after' AS after")
                ->get();
            foreach ($rows as $row) {
                /** @var object{field: string, before: ?string, after: ?string} $row */
                $sides = [$row->before, $row->after];
                foreach ($sides as $value) {
                    if (is_string($value) && $value !== '') {
                        $named[$fields[$row->field]][$value] = true;
                    }
                }
            }
        }

        return array_map(static fn (array $recordIds): array => array_map('strval', array_keys($recordIds)), $named);
    }

    /**
     * The records with an entry whose changes hold any of the patterns, in one statement however many
     * patterns there are (R583). Each pattern is looked up on its own in the index on what entries changed,
     * joined to the list of patterns, so the database never weighs a long list of alternatives against
     * every entry: what the search costs follows the patterns and the entries they find, never the size
     * of the trail, and does not hang on what the database last learned of the table.
     *
     * @param  list<list<array<string, string>>>  $patterns  Each a list of changes an entry's changes contain.
     * @return array<string, array<string, true>> Record ids by type.
     *
     * @throws \JsonException When a pattern cannot be written as JSON.
     */
    private function recordsMatching(array $patterns): array
    {
        if ($patterns === []) {
            return [];
        }
        $wanted = array_map(static fn (array $pattern): string => json_encode($pattern, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), $patterns);
        $rows = $this->connections->connection()->select(
            'SELECT DISTINCT matched.record_type, matched.record_public_id FROM unnest(?::jsonb[]) AS wanted(pattern) '
            .'CROSS JOIN LATERAL (SELECT record_type, record_public_id FROM '.WriteGuard::AUDIT_ENTRIES.' WHERE changes @> wanted.pattern) AS matched',
            [self::textArray($wanted)],
        );
        $found = [];
        foreach ($rows as $row) {
            /** @var object{record_type: string, record_public_id: string} $row */
            $found[$row->record_type][$row->record_public_id] = true;
        }

        return $found;
    }

    /**
     * Narrow a query to a filter's conditions, but for the person it is about.
     *
     * @param  Builder  $query  The query over the entries.
     * @param  AuditFilter  $filter  The conditions.
     *
     * @throws \JsonException When a named record's value cannot be written as JSON.
     */
    private function applyFilter(Builder $query, AuditFilter $filter): void
    {
        $among = [
            'actor_person_id' => $filter->actorPersonId === null ? null : [$filter->actorPersonId, ...$filter->mergedActorIds],
            'record_public_id' => $filter->recordId === null ? null : [$filter->recordId, ...$filter->mergedRecordIds],
        ];
        foreach ($among as $column => $values) {
            if ($values !== null) {
                $query->whereIn($column, array_values(array_unique($values)));
            }
        }
        $equal = [
            'actor_integration_key_id' => $filter->integrationKeyId,
            'record_type' => $filter->recordType,
            'type' => $filter->type?->value,
            'operation_id' => $filter->operationId,
            'request_id' => $filter->requestId,
        ];
        foreach ($equal as $column => $value) {
            if ($value !== null) {
                $query->where($column, $value);
            }
        }
        if ($filter->transactionId !== null) {
            $transaction = $filter->transactionId;
            $query->where(static fn (Builder $committed): Builder => $committed->where('transaction_id', $transaction)
                ->orWhere(static fn (Builder $alone): Builder => $alone->whereNull('transaction_id')->where('public_id', $transaction)));
        }
        if ($filter->actorOrigins !== []) {
            $query->whereIn('actor_origin', array_map(static fn (ActorOrigin $origin): string => $origin->value, $filter->actorOrigins));
        }
        if ($filter->personalTokenId !== null) {
            // A personal token is a sign-in session of its own, which its calls' entries name (API-18).
            $query->where('sign_in_session_id', $filter->personalTokenId)->where('credential_type', CredentialType::PersonalToken->value);
        }
        if ($filter->from !== null) {
            $query->where('created_at', '>=', $this->moment($filter->from));
        }
        if ($filter->to !== null) {
            $query->where('created_at', '<', $this->moment($filter->to));
        }
        if ($filter->recordNamed !== null) {
            ['type' => $type, 'field' => $field, 'value' => $value] = $filter->recordNamed;
            $query->where('record_type', $type)->whereRaw(
                'record_public_id IN (SELECT named.record_public_id FROM '.WriteGuard::AUDIT_ENTRIES.' named WHERE named.record_type = ? AND (named.changes @> ?::jsonb OR named.changes @> ?::jsonb))',
                [$type, json_encode([['field' => $field, 'after' => $value]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), json_encode([['field' => $field, 'before' => $value]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)],
            );
        }
    }

    /**
     * A list of texts as one PostgreSQL array value, so a list of any length is one bound value.
     *
     * @param  list<string>  $texts  The texts.
     */
    private static function textArray(array $texts): string
    {
        return '{'.implode(',', array_map(static fn (string $text): string => '"'.addcslashes($text, '"\\').'"', $texts)).'}';
    }

    /**
     * The kept-apart values of a page's entries that the caller may see, decrypted, by value id: those of
     * a field that is a person's, where the caller may see every visibility class the field is answered
     * under, as the record stood at that entry, on each person it belonged to then. No other value is
     * decrypted. One that does not decrypt is logged as an error by its id and left out, so its change is
     * shown without values, as a removed one is.
     *
     * @param  list<object>  $rows  The page's entries.
     * @param  AuditReadAllowance  $allowance  What the caller may see.
     * @return array<string, array<string, string|int|bool|null>> Value id to its `before` and `after`.
     *
     * @throws \JsonException When a decrypted value or an entry's changes are not JSON.
     */
    private function keptApartValues(array $rows, AuditReadAllowance $allowance): array
    {
        $sequences = [];
        foreach ($rows as $row) {
            /** @var object{id: int|string, sequence: int|string} $row */
            $sequences[(int) $row->id] = (int) $row->sequence;
        }
        if ($sequences === []) {
            return [];
        }
        /** @var list<object{public_id: string, audit_entry_id: int|string, record_type: string, record_public_id: string, field: string, encrypted_values: string}> $kept */
        $kept = $this->connections->connection()->table(WriteGuard::AUDIT_SENSITIVE_VALUES)
            ->whereIn('audit_entry_id', array_keys($sequences))
            ->get(['public_id', 'audit_entry_id', 'record_type', 'record_public_id', 'field', 'encrypted_values'])->all();
        $atEntries = $this->atEntries($kept, $sequences);

        $values = [];
        foreach ($kept as $value) {
            [$owners, $state] = $atEntries[$value->public_id] ?? [[], []];
            $classes = $this->personFields->forType($value->record_type)?->classesOf($value->field, $state) ?? [];
            if ($owners === [] || $classes === []) {
                continue;
            }
            foreach ($owners as $owner) {
                foreach ($classes as $class) {
                    if (! $allowance->canSee($owner, $class)) {
                        continue 3;
                    }
                }
            }
            try {
                $plain = $this->keyring->decrypt(AuditChainWriter::sensitiveValuePurpose(), $value->encrypted_values);
            } catch (UnreadableSecret $unreadable) {
                // Shown without values, as a removed one is; the trail stays readable and the error raises the alert.
                $this->log->error('A kept-apart value of the audit trail does not decrypt', ['valueId' => $value->public_id, 'reason' => $unreadable->getMessage()]);

                continue;
            }
            /** @var array<string, string|int|bool|null> $decoded */
            $decoded = json_decode($plain, true, 4, JSON_THROW_ON_ERROR);
            $values[$value->public_id] = $decoded;
        }

        return $values;
    }

    /**
     * Each kept-apart value's people and its record's state at its entry, by value id: the people are the
     * record itself for a person's own record, or the person the record's reference field named at that
     * entry, as the trail holds it (the last value the field was given at or before the entry, or the
     * value it had when the record was removed), both the person before and the person after where the
     * entry itself moved the record; the state is the record's yes-or-no fields its person fields are
     * read by, as they stood at the entry. A value of a record whose fields are no person's, or whose
     * person the trail does not name, has no people.
     *
     * @param  list<object{public_id: string, audit_entry_id: int|string, record_type: string, record_public_id: string, field: string, encrypted_values: string}>  $kept  The values.
     * @param  array<int, int>  $sequences  Each entry's row key to its place in the chain.
     * @return array<string, array{0: list<string>, 1: array<string, mixed>}> Value id to the people's public ids and the state.
     *
     * @throws \JsonException When an entry's changes are not JSON.
     */
    private function atEntries(array $kept, array $sequences): array
    {
        $found = [];
        $wanted = [];
        $latest = [];
        foreach ($kept as $value) {
            $declared = $this->personFields->forType($value->record_type);
            if ($declared === null) {
                continue;
            }
            $tracked = $declared->stateFields();
            $personField = $declared->personField();
            if ($personField === null && $tracked === []) {
                $found[$value->public_id] = [[$value->record_public_id], []];

                continue;
            }
            $sequence = $sequences[(int) $value->audit_entry_id] ?? 0;
            $wanted[$value->record_type][$value->record_public_id][] = [$value->public_id, $sequence];
            $latest[$value->record_type] = max($latest[$value->record_type] ?? 0, $sequence);
        }
        foreach ($wanted as $type => $byRecord) {
            $declared = $this->personFields->forType($type);
            if ($declared === null) {
                continue;
            }
            $personField = $declared->personField();
            $tracked = array_flip(array_values(array_filter([$personField, ...$declared->stateFields()], static fn (?string $field): bool => $field !== null)));
            $history = $this->connections->connection()->table(WriteGuard::AUDIT_ENTRIES)
                ->where('record_type', $type)->whereIn('record_public_id', array_map('strval', array_keys($byRecord)))
                ->where('sequence', '<=', $latest[$type])->orderBy('sequence')->get(['record_public_id', 'sequence', 'changes']);
            $byEntry = [];
            foreach ($history as $entry) {
                /** @var object{record_public_id: string, sequence: int|string, changes: string} $entry */
                /** @var list<array{field: string, before?: mixed, after?: mixed}> $changes */
                $changes = json_decode($entry->changes, true, 8, JSON_THROW_ON_ERROR);
                $made = [];
                foreach ($changes as $change) {
                    if (isset($tracked[$change['field']])) {
                        $made[$change['field']] = $change;
                    }
                }
                $byEntry[$entry->record_public_id][] = [(int) $entry->sequence, $made];
            }
            foreach ($byRecord as $recordId => $values) {
                foreach ($values as [$valueId, $sequence]) {
                    $state = [];
                    $moved = [];
                    foreach ($byEntry[(string) $recordId] ?? [] as [$at, $made]) {
                        if ($at > $sequence) {
                            break;
                        }
                        foreach ($made as $field => $change) {
                            $state[$field] = array_key_exists('after', $change) ? $change['after'] : ($change['before'] ?? null);
                        }
                        $moved = $at === $sequence && $personField !== null && isset($made[$personField]) ? $made[$personField] : [];
                    }
                    $people = $personField === null ? [(string) $recordId] : array_values(array_unique(array_filter(
                        [$moved['before'] ?? null, $state[$personField] ?? null],
                        static fn (mixed $person): bool => is_string($person),
                    )));
                    $found[$valueId] = [$people, $state];
                }
            }
        }

        return $found;
    }

    /**
     * One row as a reader is shown it.
     *
     * @param  object  $row  The entry's row.
     * @param  array<string, array<string, string|int|bool|null>>  $values  The kept-apart values the caller may see.
     *
     * @throws \JsonException When its changes are not JSON.
     * @throws \Exception When its time cannot be read.
     */
    private function view(object $row, array $values): AuditEntryView
    {
        /** @var object{public_id: string, sequence: int|string, created_at: string, type: string, action: string, actor_origin: string, actor_type: string, actor_person_id: ?string, actor_integration_key_id: ?string, for_person_id: ?string, cause: ?string, credential_type: string, credential_scope: ?string, operation_id: ?string, request_id: ?string, host: ?string, system_account: ?string, record_type: string, record_public_id: string, changes: string, stated_address: ?string, connection_address: ?string, address_vouched_by: string, vouching_integration_key_id: ?string, sign_in_session_id: ?string, transaction_id: ?string} $row */
        $actor = new Actor(
            origin: ActorOrigin::from($row->actor_origin),
            type: ActorType::from($row->actor_type),
            credentialType: CredentialType::from($row->credential_type),
            requestId: $row->request_id,
            personId: $row->actor_person_id,
            integrationKeyId: $row->actor_integration_key_id,
            forPersonId: $row->for_person_id,
            cause: $row->cause,
            scope: $row->credential_scope,
            operationId: $row->operation_id,
            statedAddress: $row->stated_address,
            connectionAddress: $row->connection_address,
            addressVouchedBy: AddressVoucher::from($row->address_vouched_by),
            vouchingIntegrationKeyId: $row->vouching_integration_key_id,
            host: $row->host,
            systemAccount: $row->system_account,
            signInSessionId: $row->sign_in_session_id,
        );
        /** @var list<array{field: string, auditClass: string, before?: string|int|bool|null, after?: string|int|bool|null, valueId?: string}> $stored */
        $stored = json_decode($row->changes, true, 8, JSON_THROW_ON_ERROR);
        $changes = [];
        foreach ($stored as $change) {
            $class = AuditClass::from($change['auditClass']);
            $shownValues = match ($class) {
                // An ordinary change with neither value is a withheld reference: it changed, no value kept.
                AuditClass::Ordinary => array_key_exists('before', $change) || array_key_exists('after', $change) ? $change : null,
                AuditClass::Sensitive => $values[$change['valueId'] ?? ''] ?? null,
                // An excluded field never enters an entry; one would show that it changed, as a secret does.
                AuditClass::Secret, AuditClass::Excluded => null,
            };
            $changes[] = $shownValues === null
                ? new AuditFieldChange($change['field'], $class, false)
                : new AuditFieldChange(
                    $change['field'],
                    $class,
                    true,
                    array_key_exists('before', $shownValues),
                    $shownValues['before'] ?? null,
                    array_key_exists('after', $shownValues),
                    $shownValues['after'] ?? null,
                );
        }

        return new AuditEntryView(
            $row->public_id,
            (int) $row->sequence,
            (new \DateTimeImmutable($row->created_at))->setTimezone(new \DateTimeZone('UTC')),
            AuditEntryType::from($row->type),
            AuditAction::from($row->action),
            $actor,
            $row->record_type,
            $row->record_public_id,
            $changes,
            $row->transaction_id,
        );
    }

    /**
     * A moment as the database compares it.
     *
     * @param  \DateTimeImmutable  $moment  The moment.
     */
    private function moment(\DateTimeImmutable $moment): string
    {
        return $moment->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.uP');
    }
}
