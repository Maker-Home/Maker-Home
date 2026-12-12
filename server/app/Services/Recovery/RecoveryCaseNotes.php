<?php

declare(strict_types=1);

namespace App\Services\Recovery;

use App\Http\Resources\Reference;
use App\Models\People\Person;
use App\Models\Recovery\RecoveryCase;
use App\Models\Recovery\RecoveryCaseNote;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Memberships\MembershipDays;
use App\Support\ActedBy;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * The notes admins write on a case of a failed payment (docs/design.md PAY-26): the one writer and reader
 * of a note. A note is one record for what an admin wants kept and for a personal contact with the payer,
 * so the last contact is the newest note that records one, and nothing else stores it (P6).
 *
 * A personal contact is owed from the case's day for one until a note records a contact made that day or
 * later: a contact logged before the case came to the admins does not answer it ({@see contactOwed()}).
 */
final readonly class RecoveryCaseNotes
{
    /**
     * @param  CursorPager  $pager  Pages a case's notes.
     * @param  RecoveryReader  $reader  The day a case comes to the admins.
     * @param  MembershipDays  $days  The day of a moment, in the organization's time zone.
     * @param  ClockInterface  $clock  When a note is written.
     * @param  LoggerInterface  $log  The log.
     * @param  KeyColumns  $keyColumns  Writes who wrote a note.
     * @param  IntegrationKeyService  $integrationKeys  The integration key that wrote one, as the answer gives it.
     */
    public function __construct(
        private CursorPager $pager,
        private RecoveryReader $reader,
        private MembershipDays $days,
        private ClockInterface $clock,
        private LoggerInterface $log,
        private KeyColumns $keyColumns,
        private IntegrationKeyService $integrationKeys,
    ) {}

    /**
     * Write a note on a case, inside the caller's transaction.
     *
     * @param  RecoveryCase  $case  The case.
     * @param  ActedBy  $by  Who writes it: an admin, or an integration key.
     * @param  string  $words  What they write.
     * @param  bool  $contact  Whether it records a personal contact with the payer.
     */
    public function add(RecoveryCase $case, ActedBy $by, string $words, bool $contact): RecoveryCaseNote
    {
        $note = new RecoveryCaseNote(['recovery_case_id' => $case->id, ...$this->keyColumns->columns($by, 'recovery_case_notes', 'written'), 'words' => $words, 'contact' => $contact, 'written_at' => $this->clock->now()]);
        $note->save();
        $this->log->info($contact ? 'A contact was logged on a recovery case' : 'A note was written on a recovery case', ['recoveryCaseId' => $case->public_id, 'recoveryCaseNoteId' => $note->public_id]);

        return $note;
    }

    /**
     * One page of a case's notes, the newest first.
     *
     * @param  RecoveryCase  $case  The case.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<RecoveryCaseNote>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(RecoveryCase $case, PageRequest $page): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = RecoveryCaseNote::query()->where('recovery_case_id', $case->id)->orderByDesc('id');

        /** @var Page<RecoveryCaseNote>|Refusal */
        return $this->pager->page($query, $page);
    }

    /**
     * The people who wrote some notes, read in one statement; a note an integration key wrote has none.
     *
     * @param  list<RecoveryCaseNote>  $notes  The notes.
     * @return array<int, Person> By the writers' row keys.
     */
    public function writersOf(array $notes): array
    {
        $keys = array_values(array_unique(array_filter(array_map(static fn (RecoveryCaseNote $note): ?int => $note->written_by_person_id, $notes), static fn (?int $key): bool => $key !== null)));

        return $keys === [] ? [] : Person::query()->whereIn('id', $keys)->get()->keyBy('id')->all();
    }

    /**
     * The integration keys that wrote some notes, as the answer gives them, read in one statement and only
     * where a key wrote one.
     *
     * @param  list<RecoveryCaseNote>  $notes  The notes.
     * @return array<int, Reference> By the keys' row keys.
     */
    public function keysOf(array $notes): array
    {
        return $this->integrationKeys->referencesOf(array_map(static fn (RecoveryCaseNote $note): ?int => $note->written_by_integration_key_id, $notes));
    }

    /**
     * When a personal contact was last logged on each of some cases, read for them all in one statement.
     *
     * @param  list<int>  $caseKeys  The cases' row keys.
     * @return array<int, CarbonImmutable> By the case's row key; a case with none is left out.
     */
    public function lastContactsOf(array $caseKeys): array
    {
        if ($caseKeys === []) {
            return [];
        }
        $last = [];
        foreach (RecoveryCaseNote::query()->whereIn('recovery_case_id', $caseKeys)->where('contact', true)->groupBy('recovery_case_id')
            ->selectRaw('recovery_case_id, max(written_at) as at')->toBase()->get() as $row) {
            $last[(int) $row->recovery_case_id] = CarbonImmutable::parse((string) $row->at)->utc();
        }

        return $last;
    }

    /**
     * When each personal contact was logged on each of some cases, the oldest first, read for them all in
     * one statement.
     *
     * @param  list<int>  $caseKeys  The cases' row keys.
     * @return array<int, list<CarbonImmutable>> By the case's row key; a case with none is left out.
     */
    public function contactsOf(array $caseKeys): array
    {
        if ($caseKeys === []) {
            return [];
        }
        $contacts = [];
        foreach (RecoveryCaseNote::query()->whereIn('recovery_case_id', $caseKeys)->where('contact', true)->orderBy('written_at')->orderBy('id')
            ->toBase()->get(['recovery_case_id', 'written_at']) as $row) {
            $contacts[(int) $row->recovery_case_id][] = CarbonImmutable::parse((string) $row->written_at)->utc();
        }

        return $contacts;
    }

    /**
     * Whether a personal contact is owed on an open case: no contact was logged on or after its day for
     * one. Before that day it is owed on that day, so it stays the case's next step until a contact is
     * logged (PAY-26).
     *
     * @param  RecoveryCase  $case  The case.
     * @param  ?\DateTimeInterface  $lastContactAt  When a contact was last logged on it; null for never.
     */
    public function contactOwed(RecoveryCase $case, ?\DateTimeInterface $lastContactAt): bool
    {
        return $lastContactAt === null || $this->days->dayOf($lastContactAt) < $this->reader->needsContactOn($case);
    }
}
