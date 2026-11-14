<?php

declare(strict_types=1);

namespace App\Services\Audit;

use App\Contracts\AuditReadAllowance;
use App\Enums\ActorKind;
use App\Enums\ActorOrigin;
use App\Enums\AddressVoucher;
use App\Enums\AuditAction;
use App\Enums\AuditClass;
use App\Enums\AuditEntryKind;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\CredentialKind;
use App\Support\Audit\Actor;
use App\Support\Audit\AuditEntryView;
use App\Support\Audit\AuditFieldChange;
use App\Support\Audit\AuditFilter;
use App\Support\Audit\AuditPage;
use App\Support\Audit\PersonFieldRecords;
use App\Support\Refusal;
use App\Support\Secrets\Keyring;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;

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
 * a suspension, a second factor).
 */
final readonly class AuditReader
{
    /** The page size when none is asked for. */
    public const int DEFAULT_LIMIT = 50;

    /** The largest page (SEC-48). */
    public const int MAXIMUM_LIMIT = 200;

    /** The field, as the trail names it, by which a record names the person it belongs to. */
    private const string PERSON_FIELD = 'personId';

    /**
     * @param  ConnectionResolverInterface  $connections  The database.
     * @param  Keyring  $keyring  Decrypts the values kept apart.
     * @param  PersonFieldRecords  $personFields  Which kept-apart values are a person's, and whose.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private Keyring $keyring,
        private PersonFieldRecords $personFields,
    ) {}

    /**
     * When records of one kind that referred to records by one of their fields were last removed: the
     * history a derived fact reads when the row that held it is gone, such as when a person last lost a
     * guardian. A reference is matched as the entry keeps it, by the public id of the record referred
     * to, and only in an ordinary field. One query answers for every record asked, so what it costs does
     * not grow with how many are asked.
     *
     * @param  string  $recordKind  The kind of the record removed, as entries name it.
     * @param  string  $field  The field that referred, as entries name it (`personId`).
     * @param  list<string>  $publicIds  The public ids referred to.
     * @return array<string, CarbonImmutable> When each was last referred to by a record removed, by the
     *                                        public id; one never referred to so is not there.
     */
    public function lastRemovalsReferring(string $recordKind, string $field, array $publicIds): array
    {
        if ($publicIds === []) {
            return [];
        }
        $rows = $this->connections->connection()->table(WriteGuard::AUDIT_ENTRIES)
            ->crossJoin(new Expression('LATERAL jsonb_array_elements('.WriteGuard::AUDIT_ENTRIES.'.changes) AS change'))
            ->where('record_kind', $recordKind)->where('action', AuditAction::Deleted->value)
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
     * One page of the entries a filter asks for.
     *
     * @param  AuditFilter  $filter  Which entries.
     * @param  AuditReadAllowance  $allowance  What the caller may see.
     * @param  ?int  $before  Only entries before this position: the page before's `nextBefore`; null for the first page.
     * @param  int  $limit  The most entries, 1 to 200.
     * @return AuditPage|Refusal A refusal with code `malformed` when the limit or the position is out of range.
     *
     * @throws \RuntimeException When a kept-apart value does not decrypt.
     * @throws \JsonException When an entry's changes are not JSON, or a filter cannot be written as JSON.
     */
    public function read(AuditFilter $filter, AuditReadAllowance $allowance, ?int $before = null, int $limit = self::DEFAULT_LIMIT): AuditPage|Refusal
    {
        if ($limit < 1 || $limit > self::MAXIMUM_LIMIT || ($before !== null && $before < 1)) {
            return new Refusal(
                RefusalCode::Malformed,
                'That page of the audit trail cannot be read.',
                'limit is 1 to '.self::MAXIMUM_LIMIT.', and a cursor is one a page of this list gave.',
            );
        }

        $query = $this->connections->connection()->table(WriteGuard::AUDIT_ENTRIES);
        $this->applyFilter($query, $filter);
        if ($before !== null) {
            $query->where('sequence', '<', $before);
        }
        /** @var list<object> $rows */
        $rows = $query->orderByDesc('sequence')->limit($limit + 1)->get()->all();
        $more = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);

        [$values, $shownFor] = $this->keptApartValues($rows, $allowance);
        $entries = array_map(fn (object $row): AuditEntryView => $this->view($row, $values), $rows);
        $last = end($entries);

        return new AuditPage($entries, $more && $last !== false ? $last->position : null, $shownFor);
    }

    /**
     * Narrow a query to a filter's conditions.
     *
     * @param  Builder  $query  The query over the entries.
     * @param  AuditFilter  $filter  The conditions.
     *
     * @throws \JsonException When a person's id cannot be written as JSON.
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
            'record_kind' => $filter->recordKind,
            'kind' => $filter->kind?->value,
            'operation_id' => $filter->operationId,
            'request_id' => $filter->requestId,
        ];
        foreach ($equal as $column => $value) {
            if ($value !== null) {
                $query->where($column, $value);
            }
        }
        if ($filter->from !== null) {
            $query->where('created_at', '>=', $this->moment($filter->from));
        }
        if ($filter->to !== null) {
            $query->where('created_at', '<', $this->moment($filter->to));
        }
        if ($filter->aboutPersonId !== null) {
            $ids = array_values(array_unique([$filter->aboutPersonId, ...$filter->mergedPersonIds]));
            $named = [];
            $bindings = [];
            foreach ($ids as $id) {
                foreach (['after', 'before'] as $side) {
                    $named[] = 'named.changes @> ?::jsonb';
                    $bindings[] = json_encode([['field' => self::PERSON_FIELD, $side => $id]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
                }
            }
            $query->where(function (Builder $about) use ($ids, $filter, $named, $bindings): void {
                $about->where(fn (Builder $own): Builder => $own->where('record_kind', $filter->personRecordKind)->whereIn('record_public_id', $ids))
                    ->orWhereIn('actor_person_id', $ids)
                    ->orWhereIn('for_person_id', $ids)
                    ->orWhereRaw('(record_kind, record_public_id) IN (SELECT named.record_kind, named.record_public_id FROM '.WriteGuard::AUDIT_ENTRIES.' named WHERE '.implode(' OR ', $named).')', $bindings);
            });
        }
    }

    /**
     * The kept-apart values of a page's entries that the caller may see, decrypted, by value id: those of
     * a field that is a person's, where the caller may see every visibility class the field is answered
     * under, as the record stood at that entry, on each person it belonged to then. No other value is
     * decrypted.
     *
     * @param  list<object>  $rows  The page's entries.
     * @param  AuditReadAllowance  $allowance  What the caller may see.
     * @return array{0: array<string, array<string, string|int|bool|null>>, 1: list<string>} Value id to its `before` and `after`, and the people whose values those are.
     *
     * @throws \RuntimeException When a value does not decrypt.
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
        /** @var list<object{public_id: string, audit_entry_id: int|string, record_kind: string, record_public_id: string, field: string, encrypted_values: string}> $kept */
        $kept = $this->connections->connection()->table(WriteGuard::AUDIT_SENSITIVE_VALUES)
            ->whereIn('audit_entry_id', array_keys($sequences))
            ->get(['public_id', 'audit_entry_id', 'record_kind', 'record_public_id', 'field', 'encrypted_values'])->all();
        $atEntries = $this->atEntries($kept, $sequences);

        $values = [];
        $shownFor = [];
        foreach ($kept as $value) {
            [$owners, $state] = $atEntries[$value->public_id] ?? [[], []];
            $classes = $this->personFields->forKind($value->record_kind)?->classesOf($value->field, $state) ?? [];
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
            $plain = $this->keyring->decrypt(AuditChainWriter::sensitiveValuePurpose(), $value->encrypted_values);
            /** @var array<string, string|int|bool|null> $decoded */
            $decoded = json_decode($plain, true, 4, JSON_THROW_ON_ERROR);
            $values[$value->public_id] = $decoded;
            foreach ($owners as $owner) {
                $shownFor[$owner] = true;
            }
        }

        return [$values, array_map('strval', array_keys($shownFor))];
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
     * @param  list<object{public_id: string, audit_entry_id: int|string, record_kind: string, record_public_id: string, field: string, encrypted_values: string}>  $kept  The values.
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
            $declared = $this->personFields->forKind($value->record_kind);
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
            $wanted[$value->record_kind][$value->record_public_id][] = [$value->public_id, $sequence];
            $latest[$value->record_kind] = max($latest[$value->record_kind] ?? 0, $sequence);
        }
        foreach ($wanted as $kind => $byRecord) {
            $declared = $this->personFields->forKind($kind);
            if ($declared === null) {
                continue;
            }
            $personField = $declared->personField();
            $tracked = array_flip(array_values(array_filter([$personField, ...$declared->stateFields()], static fn (?string $field): bool => $field !== null)));
            $history = $this->connections->connection()->table(WriteGuard::AUDIT_ENTRIES)
                ->where('record_kind', $kind)->whereIn('record_public_id', array_map('strval', array_keys($byRecord)))
                ->where('sequence', '<=', $latest[$kind])->orderBy('sequence')->get(['record_public_id', 'sequence', 'changes']);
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
        /** @var object{public_id: string, sequence: int|string, created_at: string, kind: string, action: string, actor_origin: string, actor_kind: string, actor_person_id: ?string, actor_integration_key_id: ?string, for_person_id: ?string, cause: ?string, credential_kind: string, credential_scope: ?string, operation_id: ?string, request_id: ?string, host: ?string, system_account: ?string, record_kind: string, record_public_id: string, changes: string, stated_address: ?string, connection_address: ?string, address_vouched_by: string, vouching_integration_key_id: ?string} $row */
        $actor = new Actor(
            origin: ActorOrigin::from($row->actor_origin),
            kind: ActorKind::from($row->actor_kind),
            credentialKind: CredentialKind::from($row->credential_kind),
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
            AuditEntryKind::from($row->kind),
            AuditAction::from($row->action),
            $actor,
            $row->record_kind,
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
