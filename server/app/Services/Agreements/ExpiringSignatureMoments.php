<?php

declare(strict_types=1);

namespace App\Services\Agreements;

use App\Contracts\HookAnnouncer;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\HookName;
use App\Enums\WorkingTable;
use App\Models\Agreements\AgreementSignature;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentVersion;
use App\Models\People\Person;
use App\Services\Audit\WorkingStore;
use App\Services\Memberships\MembershipDays;
use App\Support\Agreements\AgreementsSettings;
use App\Support\Memberships\MembershipDetails;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Collection;

/**
 * The moment a person whose signature of an agreement runs out is told of it ahead (docs/design.md
 * AGR-10, NTF-4, P6), announced once for a person, an agreement and the day they are no longer current,
 * as the hook `agreement.signatureExpiring`: from the day that is as many days before it as the setting
 * `agreementsExpiringNoticeDays` gives, or, for a person first found inside those days, then.
 *
 * Who is told is {@see AgreementSignatures::expiringOfEach()}: current in the agreement now, and no longer
 * current from a day still to come inside those days because a signature reaches the end of its lifetime;
 * a person under 18 among them. A run announces what is due when it runs, so nothing is told late, and
 * nothing from the day. A new signature gives a new day, and so a moment of its own.
 *
 * While the setting `agreementsExpiringNoticesEnabled` is off, a run reads nobody, claims nothing and
 * announces nothing. Which moment was announced to whom is working state, kept in
 * `agreement_announcements` beside the moments of signing again, claimed in the transaction that announces
 * the hook, so a run tried again, two runs at once and a run by hand announce each once. Until the claims'
 * table is there, a run finds nobody. Only an agreement that must be signed, is not retired and whose
 * signatures run out is read.
 */
final readonly class ExpiringSignatureMoments
{
    /** The moment the person is told their signature runs out. */
    public const string EXPIRING = 'expiring';

    /** How many people a run reads at once. */
    private const int CHUNK = 200;

    /** How a moment is given to the database. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction each moment is announced in. Its default connection is asked at each call.
     * @param  AgreementSignatures  $signatures  Whose signature runs out, and when.
     * @param  AgreementAnnouncementsTable  $table  Whether the claims' table is there yet.
     * @param  WorkingStore  $store  The claims.
     * @param  HookAnnouncer  $hooks  Announces each moment.
     * @param  MembershipDays  $days  The time now and the organization's today.
     * @param  SettingsReader  $settings  Whether people are told, and how many days ahead.
     * @param  AskedAgreements  $asked  Whom each agreement is asked of, read once for a run.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private AgreementSignatures $signatures,
        private AgreementAnnouncementsTable $table,
        private WorkingStore $store,
        private HookAnnouncer $hooks,
        private MembershipDays $days,
        private SettingsReader $settings,
        private AskedAgreements $asked,
    ) {}

    /**
     * Announce, once each, every person whose signature of an agreement runs out within the days ahead.
     *
     * @return int How many were announced in this run.
     */
    public function announce(): int
    {
        if (! $this->settings->boolean(AgreementsSettings::EXPIRING_NOTICES_ENABLED) || ! $this->table->isThere()) {
            return 0;
        }
        $now = $this->days->now();
        $lastDay = MembershipDetails::addDays($this->days->dayOf($now), self::daysAhead($this->settings->integer(AgreementsSettings::EXPIRING_NOTICE_DAYS)));
        $announced = 0;
        foreach (Document::query()->where('signing', true)->whereNull('retired_at')->whereNotNull('signing_lifetime_days')->orderBy('id')->get() as $agreement) {
            $lifetime = (int) $agreement->signing_lifetime_days;
            $readers = $this->asked->readersOf([$agreement]);
            // Only a signature given within the lifetime can count now; a day more keeps a change of the clock in.
            $signed = AgreementSignature::query()->select('person_id')
                ->whereIn('document_version_id', DocumentVersion::query()->select('id')->where('document_id', $agreement->id))
                ->where('signed_at', '>', CarbonImmutable::instance($now)->subDays($lifetime + 1)->utc()->format(self::MOMENT_FORMAT));
            Person::query()->whereNull('merged_into_person_id')
                ->whereIn('id', $signed)
                ->chunkById(self::CHUNK, function (Collection $chunk) use ($agreement, $now, $lastDay, $readers, &$announced): void {
                    /** @var list<Person> $people */
                    $people = array_values($chunk->all());
                    $byKey = [];
                    foreach ($people as $person) {
                        $byKey[$person->id] = $person;
                    }
                    foreach ($this->signatures->expiringOfEach($people, $agreement, $now, $lastDay, $readers) as $personId => $expiring) {
                        if ($this->announceOnce($byKey[$personId], $agreement, $expiring['expiresOn'], $expiring['versionNumber'])) {
                            $announced++;
                        }
                    }
                });
        }

        return $announced;
    }

    /**
     * How many days ahead people are told, from the setting's value, held inside its bounds.
     *
     * @param  int  $days  The setting's value.
     */
    public static function daysAhead(int $days): int
    {
        return min(max($days, AgreementsSettings::LEAST_EXPIRING_NOTICE_DAYS), AgreementsSettings::MOST_EXPIRING_NOTICE_DAYS);
    }

    /**
     * Claim the moment for a person and announce it, once.
     *
     * @param  Person  $person  The person.
     * @param  Document  $agreement  The agreement.
     * @param  string  $expiresOn  The first day they are no longer current, `Y-m-d`.
     * @param  int  $versionNumber  The number of the version current now.
     * @return bool Whether it was announced now; false where it was before.
     */
    private function announceOnce(Person $person, Document $agreement, string $expiresOn, int $versionNumber): bool
    {
        return $this->connections->connection()->transaction(function () use ($person, $agreement, $expiresOn, $versionNumber): bool {
            $claimed = $this->store->statement(
                WorkingTable::AgreementAnnouncements,
                'INSERT INTO agreement_announcements (person_id, document_id, sign_again_by, moment, announced_at) VALUES (?, ?, ?, ?, ?::timestamptz) ON CONFLICT DO NOTHING',
                [$person->id, $agreement->id, $expiresOn, self::EXPIRING, CarbonImmutable::instance($this->days->now())->utc()->format(self::MOMENT_FORMAT)],
            );
            if ($claimed !== 1) {
                return false;
            }
            $this->hooks->announce(HookName::AgreementSignatureExpiring, [
                'personId' => $person->public_id,
                'documentId' => $agreement->public_id,
                'versionNumber' => $versionNumber,
                'expiresOn' => $expiresOn,
            ]);

            return true;
        });
    }
}
