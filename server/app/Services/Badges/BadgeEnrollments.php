<?php

declare(strict_types=1);

namespace App\Services\Badges;

use App\Contracts\HookAnnouncer;
use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\WorkingTable;
use App\Models\Badges\BadgeEnrollment;
use App\Models\People\Person;
use App\Services\Audit\WorkingStore;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Badges\BadgeSettings;
use App\Support\Database\BulkEnd;
use App\Support\Database\BulkEndResult;
use App\Support\PublicId;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * The phones enrolled for people's badges (docs/design.md ACC-5, ACC-26, ACC-28, POR-5, MEM-14): the one
 * place an enrollment is made, listed, revoked and read for a check, and where its use is claimed.
 *
 * Enrolling takes the person's lock and the key's for the rest of the transaction, so the count against
 * the setting's limit and the check that the key is new cannot be raced: two enrollments sent at once for
 * one person past the limit are one made and one refused. A key enrolled once, revoked or not, is never
 * enrolled again. A client may name the device it enrolls for: the person's own live enrollment under the
 * same device id is then revoked in the same transaction, before the count, so a phone set up again
 * replaces its own earlier enrollment, and never touches another person's. The person is told of each
 * enrollment through its hook, on every channel they have, but for a replacement.
 *
 * A use ({@see claimUse()}) is claimed in the working table of uses, in the caller's transaction: the
 * first accepted code of an enrollment makes its row, and a later one moves it on only where the code's
 * moment is later than the last one accepted. The database holds a second claim on the same row until the
 * first transaction ends, so of two checks of one code at once only one is claimed. Each enrollment has
 * its own row, so two phones of one person never refuse each other's codes.
 *
 * The log names an enrollment by its id, and never by its key or by anything of a code.
 */
final readonly class BadgeEnrollments
{
    /** The name an enrollment is listed by where none is given. */
    public const string DEFAULT_NAME = 'Phone';

    /** How long enrolling waits for another enrollment of the same person or key, in seconds. */
    private const float LOCK_WAIT_SECONDS = 10.0;

    /** How a moment is written into the working table. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction of each change. Its default connection is asked at each call.
     * @param  NamedLock  $locks  The person's and the key's locks while enrolling.
     * @param  SettingsReader  $settings  The limit of enrollments.
     * @param  HookAnnouncer  $hooks  Announces each enrollment.
     * @param  WorkingStore  $working  Writes the uses.
     * @param  CursorPager  $pager  Pages a person's enrollments.
     * @param  ClockInterface  $clock  The time now.
     * @param  LoggerInterface  $log  Says that an enrollment was made or revoked, by its id.
     * @param  NewPhoneNoticeColumn  $noticeColumn  Whether a use keeps the notice of a new phone owed yet.
     * @param  BulkEnd  $bulkEnd  Revokes everyone's, an enrollment at a time.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private NamedLock $locks,
        private SettingsReader $settings,
        private HookAnnouncer $hooks,
        private WorkingStore $working,
        private CursorPager $pager,
        private ClockInterface $clock,
        private LoggerInterface $log,
        private NewPhoneNoticeColumn $noticeColumn,
        private BulkEnd $bulkEnd,
    ) {}

    /**
     * Enroll a phone's key for a person. The caller has its actor set.
     *
     * @param  Person  $person  Whose it is.
     * @param  string  $publicKey  The key, 32 bytes in base64url with no padding.
     * @param  ?string  $name  What it is listed by, 1 to 100 characters; the default where null.
     * @param  ?string  $deviceId  The client's stable id of the device it enrolls for, 1 to 100 letters,
     *                             digits, `_` and `-`; null where it names none. The person's own live
     *                             enrollment under the same id is revoked as this one is made.
     * @return BadgeEnrollment|Refusal A refusal with code `badgeEnrollmentLimitReached` where the person
     *                                 has as many enrolled as the setting allows, the one replaced not
     *                                 counted, or `publicKeyTaken` where the key was ever enrolled. A
     *                                 refusal revokes nothing.
     *
     * @throws \RuntimeException When another enrollment of the person or the key holds its lock past the wait.
     */
    public function enroll(Person $person, string $publicKey, ?string $name, ?string $deviceId = null): BadgeEnrollment|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($person, $publicKey, $name, $deviceId): BadgeEnrollment|Refusal {
            $this->lock('badgeEnrollments.person.'.$person->id);
            $this->lock('badgeEnrollments.publicKey.'.$publicKey);
            if (BadgeEnrollment::query()->where('public_key', $publicKey)->exists()) {
                return new Refusal(RefusalCode::PublicKeyTaken, 'This phone\'s key is enrolled already. Set up the badge again to make a new one.', 'The public key is enrolled already; a key is enrolled once.');
            }
            $replaced = $deviceId === null ? null : BadgeEnrollment::query()
                ->where('person_id', $person->id)->where('device_id', $deviceId)->whereNull('revoked_at')
                ->orderBy('id')->lockForUpdate()->first();
            $limit = $this->settings->integer(BadgeSettings::ENROLLMENT_LIMIT);
            $live = BadgeEnrollment::query()->where('person_id', $person->id)->whereNull('revoked_at');
            if ($replaced !== null) {
                $live->whereKeyNot($replaced->id);
            }
            if ($live->count() >= $limit) {
                return new Refusal(RefusalCode::BadgeEnrollmentLimitReached, "You have {$limit} phones set up for your badge, which is the most allowed. Revoke one first.", 'The person has as many enrollments as the setting badgeEnrollmentLimit allows.');
            }
            if ($replaced !== null) {
                $this->markRevoked($replaced);
            }
            $enrollment = new BadgeEnrollment([
                'person_id' => $person->id,
                'name' => $name ?? self::DEFAULT_NAME,
                'public_key' => $publicKey,
                'device_id' => $deviceId,
                'revoked_at' => null,
            ]);
            $enrollment->save();
            $this->hooks->announce(HookName::BadgeEnrollmentCreated, ['personId' => $person->public_id, 'badgeEnrollmentId' => $enrollment->public_id, 'replacedBadgeEnrollmentId' => $replaced?->public_id]);
            $this->log->info('Badge enrollment created', ['badgeEnrollmentId' => $enrollment->public_id, 'personId' => $person->public_id, 'replacedBadgeEnrollmentId' => $replaced?->public_id]);

            return $enrollment;
        });
    }

    /**
     * One page of a person's enrollments, revoked ones included, the newest first.
     *
     * @param  Person  $person  Whose.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<BadgeEnrollment>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(Person $person, PageRequest $page): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = BadgeEnrollment::query()->where('person_id', $person->id)->orderByDesc('id');
        $found = $this->pager->page($query, $page);
        if ($found instanceof Refusal) {
            return $found;
        }

        return $found->withItems(array_values(array_filter($found->items, static fn (mixed $enrollment): bool => $enrollment instanceof BadgeEnrollment)));
    }

    /**
     * When each of some enrollments was last used, in one read.
     *
     * @param  list<BadgeEnrollment>  $enrollments  The enrollments.
     * @return array<int, CarbonImmutable> The moment by the enrollment's row key; one never used is left out.
     */
    public function lastUsed(array $enrollments): array
    {
        if ($enrollments === []) {
            return [];
        }
        $used = [];
        $rows = $this->working->table(WorkingTable::BadgeEnrollmentUses)
            ->whereIn('badge_enrollment_id', array_map(static fn (BadgeEnrollment $enrollment): int => $enrollment->id, $enrollments))
            ->get(['badge_enrollment_id', 'last_used_at']);
        foreach ($rows as $row) {
            $used[(int) $row->badge_enrollment_id] = CarbonImmutable::parse((string) $row->last_used_at)->utc();
        }

        return $used;
    }

    /**
     * Revoke an enrollment: its codes stop working now, and it is never brought back. One revoked already
     * is left as it is. The caller has its actor set.
     *
     * @param  BadgeEnrollment  $enrollment  The enrollment the path named, read before the transaction.
     * @return BadgeEnrollment The enrollment as it now stands.
     */
    public function revoke(BadgeEnrollment $enrollment): BadgeEnrollment
    {
        return $this->connections->connection()->transaction(function () use ($enrollment): BadgeEnrollment {
            $locked = BadgeEnrollment::query()->whereKey($enrollment->id)->lockForUpdate()->firstOrFail();
            if ($locked->revoked_at === null) {
                $this->markRevoked($locked);
            }

            return $locked;
        });
    }

    /**
     * Revoke every enrollment of a person not revoked yet, each as {@see revoke()} does, in one
     * transaction: what ending every sign-in session of the person does as well (R30, ACC-28). The
     * caller has its actor set.
     *
     * @param  Person  $person  Whose.
     * @return int How many were revoked.
     */
    public function revokeEveryOf(Person $person): int
    {
        return $this->connections->connection()->transaction(function () use ($person): int {
            $revoked = 0;
            foreach (BadgeEnrollment::query()->where('person_id', $person->id)->whereNull('revoked_at')->orderBy('id')->lockForUpdate()->get() as $enrollment) {
                $this->markRevoked($enrollment);
                $revoked++;
            }

            return $revoked;
        });
    }

    /**
     * One pass over every enrollment of everyone not revoked yet, revoking each as {@see revoke()} does:
     * what signing everyone out does as well (R30, SEC-29). One the database refuses is counted as refused
     * and the rest go on ({@see BulkEnd}). The caller has its actor set.
     *
     * @param  list<array{table: string, id: int}>  $skip  The rows refused earlier in the run, not tried again.
     */
    public function revokeEveryone(array $skip = []): BulkEndResult
    {
        return $this->bulkEnd->pass(static fn (): Builder => BadgeEnrollment::query()->whereNull('revoked_at'), $this->markRevoked(...), $skip);
    }

    /**
     * Of some people, those with an enrollment not revoked whose badge has been accepted at least once, in one
     * statement (docs/design.md CERT-15): a use is the row {@see claimUse()} writes at an enrollment's first
     * accepted code.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @return list<int> The row keys of those with one, each once.
     */
    public function usedAmong(array $personKeys): array
    {
        if ($personKeys === []) {
            return [];
        }

        return array_values(array_map('intval', BadgeEnrollment::query()
            ->whereIn('person_id', array_values(array_unique($personKeys)))
            ->whereNull('revoked_at')
            ->whereIn('id', $this->working->table(WorkingTable::BadgeEnrollmentUses)->select('badge_enrollment_id'))
            ->distinct()->pluck('person_id')->all()));
    }

    /**
     * A person's enrollment by its public id, revoked or not.
     *
     * @param  Person  $person  Whose it must be.
     * @param  string  $publicId  The id as a path gave it.
     * @return ?BadgeEnrollment Null where no enrollment of that person has the id.
     */
    public function ofPerson(Person $person, string $publicId): ?BadgeEnrollment
    {
        if (PublicId::fromText($publicId) instanceof Refusal) {
            return null;
        }

        return BadgeEnrollment::query()->where('public_id', $publicId)->where('person_id', $person->id)->first();
    }

    /**
     * What a check needs of the enrollment a code names: one read, by the public id's unique index, joined
     * to the person the enrollment is for now. A check whose code names no enrollment makes the same read
     * with a random id.
     *
     * @param  string  $publicId  The enrollment's public id, as the code names it.
     * @return ?BadgeEnrollmentForCheck Null where no enrollment has the id.
     */
    public function forCheck(string $publicId): ?BadgeEnrollmentForCheck
    {
        $found = BadgeEnrollment::query()
            ->join('people', 'people.id', '=', 'badge_enrollments.person_id')
            ->where('badge_enrollments.public_id', $publicId)
            ->first(['badge_enrollments.id', 'badge_enrollments.public_key', 'badge_enrollments.revoked_at', 'people.public_id as holder_public_id']);
        if ($found === null) {
            return null;
        }
        $key = BadgeEnrollmentForCheck::keyBytes($found->public_key);
        $holder = PublicId::fromText((string) $found->getAttribute('holder_public_id'));
        if ($key === null || ! $holder instanceof PublicId) {
            return null;
        }

        return new BadgeEnrollmentForCheck($found->id, $holder, $key, $found->revoked_at);
    }

    /**
     * Claim an accepted code of an enrollment, in the caller's transaction: its moment must be later than
     * the last one accepted for the enrollment. The notice of a new phone is told at the enrollment's first
     * accepted code, or where a caller that told none took that one, at the first code after it that tells.
     *
     * @param  int  $enrollmentKey  The enrollment's row key.
     * @param  \DateTimeImmutable  $issuedAt  When the code says it was made.
     * @param  \DateTimeImmutable  $at  The moment of the check.
     * @param  bool  $tellsNotice  Whether the notice of a new phone is told now; false keeps it owed.
     * @return ?bool Null where the code, or a later one, was accepted already; true where the notice of a
     *               new phone is told now; false otherwise.
     */
    public function claimUse(int $enrollmentKey, \DateTimeImmutable $issuedAt, \DateTimeImmutable $at, bool $tellsNotice = true): ?bool
    {
        $issued = $issuedAt->setTimezone(new \DateTimeZone('UTC'))->format(self::MOMENT_FORMAT);
        $used = $at->setTimezone(new \DateTimeZone('UTC'))->format(self::MOMENT_FORMAT);
        // While the column's migration is pending, the notice is told at the first accepted code, as before.
        $owedKept = $this->noticeColumn->isThere();
        $made = $this->working->write(WorkingTable::BadgeEnrollmentUses, static fn (QueryBuilder $uses): int => $uses->insertOrIgnore([
            'badge_enrollment_id' => $enrollmentKey,
            'last_issued_at' => $issued,
            'last_used_at' => $used,
            ...($owedKept ? ['new_phone_notice_owed' => ! $tellsNotice] : []),
        ]));
        if ($made === 1) {
            return $tellsNotice || ! $owedKept;
        }
        $told = $tellsNotice && $owedKept && $this->working->write(WorkingTable::BadgeEnrollmentUses, static fn (QueryBuilder $uses): int => $uses
            ->where('badge_enrollment_id', $enrollmentKey)
            ->where('last_issued_at', '<', $issued)
            ->where('new_phone_notice_owed', true)
            ->update(['last_issued_at' => $issued, 'last_used_at' => $used, 'new_phone_notice_owed' => false])) === 1;
        if ($told) {
            return true;
        }
        $moved = $this->working->write(WorkingTable::BadgeEnrollmentUses, static fn (QueryBuilder $uses): int => $uses
            ->where('badge_enrollment_id', $enrollmentKey)
            ->where('last_issued_at', '<', $issued)
            ->update(['last_issued_at' => $issued, 'last_used_at' => $used]));

        return $moved === 1 ? false : null;
    }

    /**
     * Revoke a merged person's enrollments and move them to the person kept, through the audit path
     * (MEM-14): their codes name the merged person's id, which names nobody once merged, so they stop
     * working, and the person kept sees them in their list.
     *
     * @param  Person  $from  The person merged.
     * @param  Person  $to  The person kept.
     */
    public function revokeAndMove(Person $from, Person $to): void
    {
        $now = $this->now();
        foreach (BadgeEnrollment::query()->where('person_id', $from->id)->orderBy('id')->lockForUpdate()->get() as $enrollment) {
            $enrollment->person_id = $to->id;
            $enrollment->revoked_at ??= $now;
            $enrollment->save();
        }
    }

    /**
     * Mark an enrollment revoked now, or at the moment it was made where the clock was set back past it,
     * locked by the caller's transaction, and say so in the log.
     *
     * @param  BadgeEnrollment  $enrollment  The enrollment, not revoked yet.
     */
    private function markRevoked(BadgeEnrollment $enrollment): void
    {
        $enrollment->revoked_at = BulkEnd::at($this->now(), $enrollment->created_at);
        $enrollment->save();
        $this->log->info('Badge enrollment revoked', ['badgeEnrollmentId' => $enrollment->public_id]);
    }

    /**
     * Take a lock until the transaction ends.
     *
     * @param  string  $name  The lock's name.
     *
     * @throws \RuntimeException When another enrollment holds it past the wait.
     */
    private function lock(string $name): void
    {
        if (! $this->locks->acquireForTransaction($name, self::LOCK_WAIT_SECONDS)) {
            throw new \RuntimeException('Another enrollment of this person or this key is still being made.');
        }
    }

    /**
     * The time now, in UTC.
     */
    private function now(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->clock->now())->utc();
    }
}
