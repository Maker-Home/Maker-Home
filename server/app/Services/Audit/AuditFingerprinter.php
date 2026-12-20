<?php

declare(strict_types=1);

namespace App\Services\Audit;

/**
 * The fingerprint that chains each audit entry to the one before it (docs/design.md AUD-6).
 *
 * The fingerprint is the SHA-256 of the entry's chained columns, written as JSON in one fixed form: keys
 * in order at every depth, the time as ISO 8601 in UTC to the microsecond, the changes decoded, no
 * escaped slashes or Unicode. The previous entry's fingerprint is one of the columns, so changing,
 * removing or reordering any entry breaks every link after it. A value kept apart (AUD-9) is not a column
 * of the entry, only its id is, so removing a person's details breaks nothing (AUD-8). The same function
 * reads a row as it is about to be inserted and as it is read back, so the writer and the verifier
 * cannot disagree. A column added to the trail later is chained only where it holds a value, so an entry
 * written before it keeps its fingerprint, and setting or clearing the value still breaks the link.
 *
 * Four columns were renamed after entries were written under them: the word kind became type. The hash
 * covers each column's name, so those four are hashed under the names they had, whatever the columns are
 * called now, and a row is read under either name: an entry written on a fresh install before the rename
 * carries the old names (AuditTrailColumns).
 */
final readonly class AuditFingerprinter
{
    /** The previous fingerprint of the first entry. */
    public const string GENESIS = '0000000000000000000000000000000000000000000000000000000000000000';

    /** The columns a fingerprint covers: every column of an entry but its row key and its own fingerprint. */
    public const array CHAINED = [
        'public_id', 'sequence', 'created_at', 'type', 'action', 'actor_origin', 'actor_type', 'actor_person_id',
        'actor_integration_key_id', 'for_person_id', 'cause', 'credential_type', 'credential_scope', 'operation_id',
        'request_id', 'host', 'system_account', 'record_type', 'record_public_id', 'record_table',
        'changes', 'stated_address', 'connection_address', 'address_vouched_by', 'vouching_integration_key_id',
        'previous_fingerprint',
    ];

    /**
     * The columns a fingerprint covers where they hold a value, and leaves out where they are empty:
     * those added to the trail after entries were already written, whose fingerprints did not cover them.
     */
    public const array CHAINED_WHEN_SET = ['sign_in_session_id', 'transaction_id'];

    /** @var array<string, string> The columns hashed under the names they had when the first entries were written: column to that name. */
    public const array HASHED_AS = [
        'type' => 'kind',
        'actor_type' => 'actor_kind',
        'credential_type' => 'credential_kind',
        'record_type' => 'record_kind',
    ];

    /**
     * The fingerprint of an entry.
     *
     * @param  array<string, mixed>|object  $row  The entry's columns, as inserted or as read back.
     * @return string 64 lower-case hex digits.
     *
     * @throws \InvalidArgumentException When a chained column is missing or its time or changes cannot be read.
     * @throws \JsonException When a value cannot be written as JSON.
     */
    public function fingerprint(array|object $row): string
    {
        $columns = (array) $row;
        $details = [];
        foreach (self::CHAINED as $column) {
            $hashedAs = self::HASHED_AS[$column] ?? $column;
            if (array_key_exists($column, $columns)) {
                $value = $columns[$column];
            } elseif (array_key_exists($hashedAs, $columns)) {
                $value = $columns[$hashedAs];
            } else {
                throw new \InvalidArgumentException("An audit entry has no {$column}.");
            }
            $details[$hashedAs] = match ($column) {
                'sequence' => (int) (is_numeric($value) ? $value : 0),
                'created_at' => $this->moment($value),
                'changes' => $this->sorted(is_string($value) ? json_decode($value, true, 32, JSON_THROW_ON_ERROR) : $value),
                default => $value === null ? null : (is_scalar($value) ? (string) $value : throw new \InvalidArgumentException("An audit entry's {$column} is not text.")),
            };
        }
        foreach (self::CHAINED_WHEN_SET as $column) {
            $value = $columns[$column] ?? null;
            if ($value !== null) {
                $details[$column] = is_scalar($value) ? (string) $value : throw new \InvalidArgumentException("An audit entry's {$column} is not text.");
            }
        }
        ksort($details);

        return hash('sha256', json_encode($details, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /**
     * A moment in the one form, whatever form the database gave it in.
     *
     * @param  \DateTimeInterface|string|null  $value  A moment or its text, as the row holds it.
     *
     * @throws \InvalidArgumentException When it is not a moment.
     */
    private function moment(mixed $value): string
    {
        try {
            $moment = $value instanceof \DateTimeInterface
                ? \DateTimeImmutable::createFromInterface($value)
                : new \DateTimeImmutable(is_string($value) ? $value : throw new \InvalidArgumentException('An audit entry has no time.'));
        } catch (\Exception $failure) {
            throw new \InvalidArgumentException('An audit entry\'s time cannot be read.', 0, $failure);
        }

        return $moment->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
    }

    /**
     * A decoded value with the keys of every object in order; lists keep theirs.
     *
     * @param  array<mixed>|scalar|null  $value  A decoded JSON value.
     */
    private function sorted(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        $sorted = array_map(fn (mixed $item): mixed => $this->sorted($item), $value);
        if (! array_is_list($sorted)) {
            ksort($sorted);
        }

        return $sorted;
    }
}
