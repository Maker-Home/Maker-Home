<?php

declare(strict_types=1);

namespace App\Services\Agreements;

use App\Contracts\HookAnnouncer;
use App\Enums\Catalogue\HookName;
use App\Enums\WorkingTable;
use App\Models\Agreements\Agreement;
use App\Models\Agreements\AgreementSignature;
use App\Models\Agreements\AgreementVersion;
use App\Models\People\Person;
use App\Services\Audit\WorkingStore;
use App\Services\Memberships\MembershipDays;
use App\Support\Memberships\MembershipFacts;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Collection;

/**
 * The moments a person asked to sign a new version of an agreement again by a day is told of
 * (docs/design.md AGR-3, NTF-4, P6), each announced once for a person, an agreement and a day, as the
 * hook `agreement.signAgainDue`:
 *
 * - asked: from the day the version that holds the day takes effect;
 * - due soon: from the 7th day before the day; where a person is first found inside those 7 days, the
 *   two are one moment, announced once.
 *
 * Who is asked is {@see AgreementSignatures::askedToSignAgain()}: current in the agreement now, and with
 * a day to sign again by still to come; a person under 18 among them. A run announces the moment a person is
 * at when it runs, so one passed over is not announced late, and nothing is announced from the day.
 * A person who signs the version ahead has no day to sign again by, and is told nothing more.
 *
 * Which moment was announced to whom is working state, kept in `agreement_announcements`, claimed in the
 * transaction that announces the hook, so a run tried again, two runs at once and a run by hand announce
 * each once. Until the claims' table and the versions' days are there, a run finds nobody.
 */
final readonly class SignAgainMoments
{
    /** The moment the version that asks it is published. */
    public const string ASKED = 'asked';

    /** The moment 7 days before the day. */
    public const string DUE_SOON = 'dueSoon';

    /** On which day before the day, counting back from it, the person is reminded. */
    public const int DUE_SOON_DAYS = 7;

    /** How many people a run reads at once. */
    private const int CHUNK = 200;

    /** How a moment is given to the database. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /**
     * @param  ConnectionInterface  $database  The transaction each moment is announced in.
     * @param  AgreementBook  $book  Whether the versions keep their days yet.
     * @param  AgreementSignatures  $signatures  Who is asked, and by which day.
     * @param  AgreementAnnouncementsTable  $table  Whether the claims' table is there yet.
     * @param  WorkingStore  $store  The claims.
     * @param  HookAnnouncer  $hooks  Announces each moment.
     * @param  MembershipDays  $days  The time now and the organization's today.
     */
    public function __construct(
        private ConnectionInterface $database,
        private AgreementBook $book,
        private AgreementSignatures $signatures,
        private AgreementAnnouncementsTable $table,
        private WorkingStore $store,
        private HookAnnouncer $hooks,
        private MembershipDays $days,
    ) {}

    /**
     * Announce the moment each person asked to sign an agreement again is at now, each once.
     *
     * @return int How many were announced in this run.
     */
    public function announce(): int
    {
        if (! $this->book->keepsSignAgainBy() || ! $this->table->isThere()) {
            return 0;
        }
        $now = $this->days->now();
        $today = $this->days->dayOf($now);
        // For each agreement a version of which asks a day still to come, the highest such version: only
        // a person who signed below it can be asked.
        $highest = [];
        foreach (AgreementVersion::query()->where('sign_again_by', '>', $today)->groupBy('agreement_id')->selectRaw('agreement_id, max(number) as highest')->get() as $row) {
            $highest[(int) $row->getAttribute('agreement_id')] = (int) $row->getAttribute('highest');
        }
        if ($highest === []) {
            return 0;
        }
        $announced = 0;
        foreach (Agreement::query()->whereKey(array_keys($highest))->orderBy('id')->get() as $agreement) {
            $below = AgreementVersion::query()->select('id')->where('agreement_id', $agreement->id)->where('number', '<', $highest[$agreement->id]);
            Person::query()->whereNull('merged_into_person_id')
                ->whereIn('id', AgreementSignature::query()->select('person_id')->whereIn('agreement_version_id', $below))
                ->chunkById(self::CHUNK, function (Collection $chunk) use ($agreement, $now, $today, &$announced): void {
                    /** @var list<Person> $people */
                    $people = array_values($chunk->all());
                    $byKey = [];
                    foreach ($people as $person) {
                        $byKey[$person->id] = $person;
                    }
                    foreach ($this->signatures->askedToSignAgain($people, $agreement, $now) as $personId => $asked) {
                        if ($this->announceOnce($byKey[$personId], $agreement, $asked['signAgainBy'], $asked['versionNumber'], self::momentOn($asked['signAgainBy'], $today))) {
                            $announced++;
                        }
                    }
                });
        }

        return $announced;
    }

    /**
     * The moment a person asked to sign again by a day is at on another day before it.
     *
     * @param  string  $signAgainBy  The day to sign again by, `Y-m-d`.
     * @param  string  $today  The day, `Y-m-d`, before it.
     */
    public static function momentOn(string $signAgainBy, string $today): string
    {
        return $today >= MembershipFacts::addDays($signAgainBy, -self::DUE_SOON_DAYS) ? self::DUE_SOON : self::ASKED;
    }

    /**
     * Claim a moment for a person and announce it, once.
     *
     * @param  Person  $person  The person asked.
     * @param  Agreement  $agreement  The agreement.
     * @param  string  $signAgainBy  The day, `Y-m-d`.
     * @param  int  $versionNumber  The number of the version that asks it.
     * @param  string  $moment  The moment.
     * @return bool Whether it was announced now; false where it was before.
     */
    private function announceOnce(Person $person, Agreement $agreement, string $signAgainBy, int $versionNumber, string $moment): bool
    {
        return $this->database->transaction(function () use ($person, $agreement, $signAgainBy, $versionNumber, $moment): bool {
            $claimed = $this->store->statement(
                WorkingTable::AgreementAnnouncements,
                'INSERT INTO agreement_announcements (person_id, agreement_id, sign_again_by, moment, announced_at) VALUES (?, ?, ?, ?, ?::timestamptz) ON CONFLICT DO NOTHING',
                [$person->id, $agreement->id, $signAgainBy, $moment, CarbonImmutable::instance($this->days->now())->utc()->format(self::MOMENT_FORMAT)],
            );
            if ($claimed !== 1) {
                return false;
            }
            $this->hooks->announce(HookName::AgreementSignAgainDue, [
                'personId' => $person->public_id,
                'agreementKey' => $agreement->key,
                'versionNumber' => $versionNumber,
                'signAgainBy' => $signAgainBy,
            ]);

            return true;
        });
    }
}
