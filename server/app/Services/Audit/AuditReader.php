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
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\CredentialType;
use App\Support\Api\CursorPager;
use App\Support\Audit\Actor;
use App\Support\Audit\AuditEntryView;
use App\Support\Audit\AuditFieldChange;
use App\Support\Audit\AuditFilter;
use App\Support\Audit\AuditPage;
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
 * A page ends where the next begins: the caller passes back the position the page gave (the API layer
 * seals it into its cursor). The reader decides nothing about permission. The operation's permission
 * has already let the caller read the trail. A sensitive field's kept-apart values are shown only where
 * the field is a person's ({@see PersonFieldRecords}) and the allowance it is handed says the caller may
 * see that field on that person, as the record stood at that entry: those are decrypted and shown, and
 * every other sensitive change is shown without values, as one whose values were removed is. A value of
 * an entry that moved its record from one person to another belonged to both, and is shown only to a
 * caller who may see it on each. A secret field never has values to show. The page names every person
 * whose values it shows, for the caller to record the reading.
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
     * Whether one ordinary field of some records ever held a value: whether any entry of theirs, under any of
     * the types the trail has named them by, changed it to or from a value that is not empty. The history a
     * part reads of what a record no longer keeps, such as whether a document was ever for a set of people.
     * One query answers for every record asked.
     *
     * @param  list<string>  $recordTypes  The types the records were named by, as entries name them.
     * @param  list<string>  $publicIds  The records' public ids.
     * @param  string  $field  The field, as entries name it (`audienceSet`).
     */
    public function everHeld(array $recordTypes, array $publicIds, string $field): bool
    {
        if ($recordTypes === [] || $publicIds === []) {
            return false;
        }

        return $this->connections->connection()->table(WriteGuard::AUDIT_ENTRIES)
            ->crossJoin(new Expression('LATERAL jsonb_array_elements('.WriteGuard::AUDIT_ENTRIES.'.changes) AS change'))
            ->whereIn('record_type', $recordTypes)->whereIn('record_public_id', $publicIds)
            ->whereRaw("change->>'field' = ?", [$field])
            ->whereRaw("(change->>'before' IS NOT NULL OR change->>'after' IS NOT NULL)")
            ->exists();
    }

    /**
     * What one field of some records of one type referred to when each was made: the history a part reads
     * of a record that is gone by the time it hears of the change, such as the registration a check-in
     * removed was of. A reference is matched as the entry keeps it, by the public id of the record referred
     * to, and only in an ordinary field. One query answers for every record asked.
     *
     * @param  string  $recordType  The type of the records, as entries name it.
     * @param  string  $field  The field that referred, as entries name it (`eventRegistrationId`).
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
     * One page of the entries a filter asks for.
     *
     * @param  AuditFilter  $filter  Which entries.
     * @param  AuditReadAllowance  $allowance  What the caller may see.
     * @param  ?int  $before  Only entries before this position: the page before's `nextBefore`; null for the first page.
     * @param  int  $limit  The most entries, 1 to 200.
     * @param  bool  $counted  Whether the page carries how many entries the filter asks for on every page:
     *                         one statement, counted to one past the count's limit ({@see CursorPager::countUpTo()}).
     * @return AuditPage|Refusal A refusal with code `malformed` when the limit or the position is out of range.
     *
     * @throws \JsonException When an entry's changes are not JSON, or a filter cannot be written as JSON.
     */
    public function read(AuditFilter $filter, AuditReadAllowance $allowance, ?int $before = null, int $limit = self::DEFAULT_LIMIT, bool $counted = false): AuditPage|Refusal
    {
        if ($limit < 1 || $limit > self::MAXIMUM_LIMIT || ($before !== null && $before < 1)) {
            return new Refusal(
                RefusalCode::Malformed,
                'That page of the audit trail cannot be read.',
                'limit is 1 to '.self::MAXIMUM_LIMIT.', and a cursor is one a page of this list gave.',
            );
        }

        [$rows, $notFollowed, $total] = $filter->aboutPersonId === null ? $this->entries($filter, $before, $limit, $counted) : $this->aboutPerson($filter, $filter->aboutPersonId, $before, $limit, $counted);
        $more = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);

        [$values, $shownFor] = $this->keptApartValues($rows, $allowance);
        $entries = array_map(fn (object $row): AuditEntryView => $this->view($row, $values), $rows);
        $last = end($entries);

        return new AuditPage($entries, $more && $last !== false ? $last->position : null, $shownFor, $notFollowed, $total);
    }

    /**
     * The entries a filter that names no person asks for, newest first, one more than the page, and how
     * many it asks for on every page where they are counted.
     *
     * @param  AuditFilter  $filter  Which entries.
     * @param  ?int  $before  Only entries before this position.
     * @param  int  $limit  The page size.
     * @param  bool  $counted  Whether they are counted.
     * @return array{0: list<object>, 1: int, 2: ?int} The entries, none not followed, and the count: null
     *                                                 where not asked or stopped for its time.
     */
    private function entries(AuditFilter $filter, ?int $before, int $limit, bool $counted): array
    {
        $query = $this->connections->connection()->table(WriteGuard::AUDIT_ENTRIES);
        $this->applyFilter($query, $filter, $before);
        $total = null;
        if ($counted) {
            $whole = $this->connections->connection()->table(WriteGuard::AUDIT_ENTRIES);
            $this->applyFilter($whole, $filter, null);
            $total = $this->pager->countUpTo($whole);
        }

        return [array_values($query->orderByDesc('sequence')->limit($limit + 1)->get()->all()), 0, $total];
    }

    /**
     * The entries about a person, newest first, one more than the page: each type of the person's
     * records, what they did and what was done for them are each read newest first through their own
     * index, a page each, and the page is the newest of them together.
     *
     * @param  AuditFilter  $filter  Which entries, with the person.
     * @param  string  $personId  The person.
     * @param  ?int  $before  Only entries before this position.
     * @param  int  $limit  The page size.
     * @param  bool  $counted  Whether they are counted: one statement, the union of the same branches, each
     *                         without the page's place and cut at one past the count's limit, counted to it.
     * @return array{0: list<object>, 1: int, 2: ?int} The entries, how many of the person's records were not
     *                                                 followed to the records that refer to them
     *                                                 ({@see recordsOf()}), and the count: null where not
     *                                                 asked or stopped for its time.
     *
     * @throws \JsonException When a value cannot be written as JSON.
     */
    private function aboutPerson(AuditFilter $filter, string $personId, ?int $before, int $limit, bool $counted): array
    {
        $ids = array_values(array_unique([$personId, ...$filter->mergedPersonIds]));
        $connection = $this->connections->connection();
        [$records, $notFollowed] = $this->recordsOf($ids, $filter->personRecordType);
        $found = $this->personUnion($filter, $ids, $records, $before, $limit)->orderByDesc('sequence')->limit($limit + 1)->pluck('id')->all();
        $total = $counted ? $this->pager->countUpTo($this->personUnion($filter, $ids, $records, null, CursorPager::COUNT_LIMIT)) : null;
        if ($found === []) {
            return [[], $notFollowed, $total];
        }

        return [array_values($connection->table(WriteGuard::AUDIT_ENTRIES)->whereIn('id', $found)->orderByDesc('sequence')->get()->all()), $notFollowed, $total];
    }

    /**
     * The union of a person's branches: what they did, what was done for them, and each type of their
     * records, each through its own index and cut at one more than the limit.
     *
     * @param  AuditFilter  $filter  Which entries.
     * @param  list<string>  $ids  The person's ids: theirs and those merged into theirs.
     * @param  array<string, list<string>>  $records  Their records' ids, by type.
     * @param  ?int  $before  Only entries before this position.
     * @param  int  $limit  How many each branch is cut at, less one.
     *
     * @throws \JsonException When a value cannot be written as JSON.
     */
    private function personUnion(AuditFilter $filter, array $ids, array $records, ?int $before, int $limit): Builder
    {
        $union = $this->branch($filter, $before, $limit)->whereRaw('actor_person_id = ANY(?::text[])', [self::textArray($ids)]);
        $union->union($this->branch($filter, $before, $limit)->whereRaw('for_person_id = ANY(?::text[])', [self::textArray($ids)]));
        foreach ($records as $type => $recordIds) {
            $union->union($this->branch($filter, $before, $limit)->where('record_type', $type)->whereRaw('record_public_id = ANY(?::text[])', [self::textArray($recordIds)]));
        }

        return $union;
    }

    /**
     * One branch of a person's entries: the filter's other conditions, newest first, one more than the
     * page, the entry's row key and position only. The caller narrows it to the branch's own index.
     *
     * @param  AuditFilter  $filter  The conditions.
     * @param  ?int  $before  Only entries before this position.
     * @param  int  $limit  The page size.
     */
    private function branch(AuditFilter $filter, ?int $before, int $limit): Builder
    {
        $branch = $this->connections->connection()->table(WriteGuard::AUDIT_ENTRIES)->select(['id', 'sequence']);
        $this->applyFilter($branch, $filter, $before);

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
     * @param  ?int  $before  Only entries before this position.
     *
     * @throws \JsonException When a named record's value cannot be written as JSON.
     */
    private function applyFilter(Builder $query, AuditFilter $filter, ?int $before): void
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
        if ($before !== null) {
            $query->where('sequence', '<', $before);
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
     * shown without values, as a removed one is, and the person is not named as shown.
     *
     * @param  list<object>  $rows  The page's entries.
     * @param  AuditReadAllowance  $allowance  What the caller may see.
     * @return array{0: array<string, array<string, string|int|bool|null>>, 1: array<string, list<VisibilityClass>>} Value id to its `before` and `after`, and the people whose values those are with the classes shown of each.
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
            return [[], []];
        }
        /** @var list<object{public_id: string, audit_entry_id: int|string, record_type: string, record_public_id: string, field: string, encrypted_values: string}> $kept */
        $kept = $this->connections->connection()->table(WriteGuard::AUDIT_SENSITIVE_VALUES)
            ->whereIn('audit_entry_id', array_keys($sequences))
            ->get(['public_id', 'audit_entry_id', 'record_type', 'record_public_id', 'field', 'encrypted_values'])->all();
        $atEntries = $this->atEntries($kept, $sequences);

        $values = [];
        $shownFor = [];
        foreach ($kept as $value) {
            [$owners, $state] = $atEntries[$value->public_id] ?? [[], []];
            $classes = $this->personFields->forType($value->record_type)?->classesOf($value->field, $state) ?? [];
            if ($owners === [] || $classes === []) {
                continue;
            }
            foreach ($owners as $owner) {
                foreach ($classes as $class) {
                    if (! $allowance->maySee($owner, $class)) {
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
            foreach ($owners as $owner) {
                foreach ($classes as $class) {
                    $shownFor[$owner][$class->value] = $class;
                }
            }
        }

        return [$values, array_map(static fn (array $classes): array => array_values($classes), $shownFor)];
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
        /** @var object{public_id: string, sequence: int|string, created_at: string, type: string, action: string, actor_origin: string, actor_type: string, actor_person_id: ?string, actor_integration_key_id: ?string, for_person_id: ?string, cause: ?string, credential_type: string, credential_scope: ?string, operation_id: ?string, request_id: ?string, host: ?string, system_account: ?string, record_type: string, record_public_id: string, changes: string, stated_address: ?string, connection_address: ?string, address_vouched_by: string, vouching_integration_key_id: ?string, sign_in_session_id: ?string} $row */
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
                AuditClass::Secret => null,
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
