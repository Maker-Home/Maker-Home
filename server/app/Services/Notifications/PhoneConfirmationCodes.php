<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use App\Support\Notifications\PhoneConfirmationSettings;
use App\Support\Notifications\StandingPhoneCode;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder;

/**
 * The codes that confirm phone numbers (docs/design.md SEC-14, MSG-9, D154): the working table
 * `phone_confirmation_codes`, at most one row for a person, and the one writer and reader of it.
 *
 * A code asked for takes the place of the one the person had, so one code stands for a person at a time.
 * Its fingerprint is written once, by the job that makes and texts it, so a job tried again makes no
 * second code. An answer is counted against the code before it is checked, outside any transaction, so
 * the count stands whatever becomes of the call; a code past its wrong answers, past its end or used is
 * counted no more. Using a code takes its count back and marks it used in one statement, which locks the
 * row: of two right answers at once, the second finds it used.
 */
final readonly class PhoneConfirmationCodes
{
    /** How a moment is given to the database. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /** The columns a standing code is read with. */
    private const string COLUMNS = 'id, public_id, person_id, number_fingerprint, code_fingerprint, expires_at, wrong_answers, used_at';

    /**
     * @param  WorkingStore  $store  Writes and reads the table.
     * @param  ConnectionResolverInterface  $connections  Whether a transaction is open. Its default connection is asked at each call.
     */
    public function __construct(
        private WorkingStore $store,
        private ConnectionResolverInterface $connections,
    ) {}

    /**
     * Write a new code asked for a person, in place of the one they had, with no code made yet.
     *
     * @param  int  $personKey  The person's row key.
     * @param  string  $publicId  The new code's public id, which its text is sent for.
     * @param  string  $numberFingerprint  The keyed fingerprint of the number it is for.
     * @param  \DateTimeInterface  $askedAt  When it was asked for.
     * @param  \DateTimeInterface  $expiresAt  When it stops working.
     */
    public function ask(int $personKey, string $publicId, string $numberFingerprint, \DateTimeInterface $askedAt, \DateTimeInterface $expiresAt): void
    {
        $this->store->statement(
            WorkingTable::PhoneConfirmationCodes,
            'INSERT INTO phone_confirmation_codes (public_id, person_id, number_fingerprint, code_fingerprint, asked_at, expires_at, wrong_answers, used_at) '
            .'VALUES (?, ?, ?, NULL, ?::timestamptz, ?::timestamptz, 0, NULL) '
            .'ON CONFLICT (person_id) DO UPDATE SET public_id = EXCLUDED.public_id, number_fingerprint = EXCLUDED.number_fingerprint, '
            .'code_fingerprint = NULL, asked_at = EXCLUDED.asked_at, expires_at = EXCLUDED.expires_at, wrong_answers = 0, used_at = NULL',
            [$publicId, $personKey, $numberFingerprint, self::moment($askedAt), self::moment($expiresAt)],
        );
    }

    /**
     * A code by its public id, whatever its state; null when there is none, because a newer one took its place.
     *
     * @param  string  $publicId  The code's public id.
     */
    public function find(string $publicId): ?StandingPhoneCode
    {
        $row = $this->store->table(WorkingTable::PhoneConfirmationCodes)->where('public_id', $publicId)->first();

        return $row === null ? null : self::code((array) $row);
    }

    /**
     * The code a person has, whatever its state; null when they have none.
     *
     * @param  int  $personKey  The person's row key.
     */
    public function of(int $personKey): ?StandingPhoneCode
    {
        $row = $this->store->table(WorkingTable::PhoneConfirmationCodes)->where('person_id', $personKey)->first();

        return $row === null ? null : self::code((array) $row);
    }

    /**
     * Write the fingerprint of a code once it is made, unless one was written already or the code was
     * replaced or used meanwhile.
     *
     * @param  string  $publicId  The code's public id.
     * @param  string  $codeFingerprint  The keyed fingerprint of the code.
     * @return bool Whether this write made the code.
     */
    public function made(string $publicId, string $codeFingerprint): bool
    {
        return $this->store->statement(
            WorkingTable::PhoneConfirmationCodes,
            'UPDATE phone_confirmation_codes SET code_fingerprint = ? WHERE public_id = ? AND code_fingerprint IS NULL AND used_at IS NULL',
            [$codeFingerprint, $publicId],
        ) === 1;
    }

    /**
     * Count one answer against the person's code before it is checked, where the code still takes one:
     * not used, not ended and short of its wrong answers.
     *
     * @param  int  $personKey  The person's row key.
     * @param  \DateTimeInterface  $now  The moment now.
     * @return ?StandingPhoneCode The code with the answer counted; null when no code takes an answer.
     *
     * @throws \LogicException When a transaction is open, which would take the count back with it.
     */
    public function countAnswer(int $personKey, \DateTimeInterface $now): ?StandingPhoneCode
    {
        if ($this->connections->connection()->transactionLevel() > 0) {
            throw new \LogicException('An answer to a phone code is counted outside any transaction, so the count stands when the call is refused.');
        }
        $rows = $this->store->write(WorkingTable::PhoneConfirmationCodes, static fn (Builder $table): array => $table->getConnection()->select(
            'UPDATE phone_confirmation_codes SET wrong_answers = wrong_answers + 1 '
            .'WHERE person_id = ? AND used_at IS NULL AND expires_at > ?::timestamptz AND wrong_answers < ? RETURNING '.self::COLUMNS,
            [$personKey, self::moment($now), PhoneConfirmationSettings::MOST_WRONG_ANSWERS],
            false,
        ));

        return $rows === [] ? null : self::code((array) $rows[0]);
    }

    /**
     * Use a code answered right: mark it used and take back the answer counted against it, unless it was
     * used already. Inside the caller's transaction, which holds the row until it ends.
     *
     * @param  int  $rowKey  The code's row key.
     * @param  \DateTimeInterface  $now  The moment now.
     * @return bool Whether this call used it.
     */
    public function useUp(int $rowKey, \DateTimeInterface $now): bool
    {
        return $this->store->statement(
            WorkingTable::PhoneConfirmationCodes,
            'UPDATE phone_confirmation_codes SET used_at = ?::timestamptz, wrong_answers = GREATEST(wrong_answers - 1, 0) WHERE id = ? AND used_at IS NULL',
            [self::moment($now), $rowKey],
        ) === 1;
    }

    /**
     * Take back the answer counted against a code that was answered right after another right answer had
     * used it.
     *
     * @param  int  $rowKey  The code's row key.
     */
    public function takeBack(int $rowKey): void
    {
        $this->store->statement(
            WorkingTable::PhoneConfirmationCodes,
            'UPDATE phone_confirmation_codes SET wrong_answers = GREATEST(wrong_answers - 1, 0) WHERE id = ?',
            [$rowKey],
        );
    }

    /**
     * Remove a person's code, as a merge of them into another does: it was sent to the merged record's
     * number, and nobody can answer it now.
     *
     * @param  int  $personKey  The person's row key.
     */
    public function removeFor(int $personKey): void
    {
        $this->store->write(WorkingTable::PhoneConfirmationCodes, static fn (Builder $table): int => $table->where('person_id', $personKey)->delete());
    }

    /**
     * A code read from its row.
     *
     * @param  array<string, mixed>  $row  The row.
     */
    private static function code(array $row): StandingPhoneCode
    {
        return new StandingPhoneCode(
            (int) $row['id'],
            (string) $row['public_id'],
            (int) $row['person_id'],
            (string) $row['number_fingerprint'],
            $row['code_fingerprint'] === null ? null : (string) $row['code_fingerprint'],
            CarbonImmutable::parse((string) $row['expires_at'])->utc(),
            (int) $row['wrong_answers'],
            $row['used_at'] !== null,
        );
    }

    /**
     * A moment as the database is given it.
     *
     * @param  \DateTimeInterface  $moment  The moment.
     */
    private static function moment(\DateTimeInterface $moment): string
    {
        return CarbonImmutable::instance($moment)->utc()->format(self::MOMENT_FORMAT);
    }
}
