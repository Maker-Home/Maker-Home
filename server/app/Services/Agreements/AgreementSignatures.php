<?php

declare(strict_types=1);

namespace App\Services\Agreements;

use App\Contracts\Agreements\Agreements;
use App\Contracts\HookAnnouncer;
use App\Contracts\People\Guardianships;
use App\Contracts\People\PersonAges;
use App\Enums\Agreements\AgreementSigningPlace;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\RefusalCode;
use App\Models\Agreements\Agreement;
use App\Models\Agreements\AgreementSignature;
use App\Models\Agreements\AgreementVersion;
use App\Models\People\Person;
use App\Services\Memberships\MembershipDays;
use App\Services\People\StandingPeople;
use App\Support\Agreements\PersonAgreementState;
use App\Support\Agreements\SignatureToRecord;
use App\Support\Audit\RecordGone;
use App\Support\Refusal;
use Illuminate\Database\ConnectionInterface;

/**
 * Signatures, and whether a person is current (docs/design.md AGR-2, AGR-3, AGR-5, AGR-8, AGE-7): the one
 * place a signature is recorded, and the one rule of currency, which {@see Agreements} states.
 *
 * A signature is recorded inside the caller's transaction, with the person it is for and the guardian
 * who signs held against a merge (MEM-14), under the shared lock on its agreement that publishing waits
 * for, and only of the version that is current then. A merge of either that commits first leaves nothing recorded; one
 * that comes after moves the signature to the person kept. A person known to be under 18 does not
 * sign for themselves: a guardian on record signs for them, and is named on the signature; or, through a
 * signature request at a class's check-in alone, a parent or guardian signs in the name they type, with
 * no guardian on record named, and the signature is marked so (AGR-6, AGR-8). Both count alike. A guardian's
 * reach ends on the child's eighteenth birthday, and so does what their signature counts for; it stays on
 * record, as every signature does. A version published to require everyone to sign again keeps a day:
 * from that day, in the organization's days, a signature of an earlier version no longer counts.
 */
final readonly class AgreementSignatures implements Agreements
{
    /** The age from which a person signs for themselves. */
    private const int ADULT_AGE = 18;

    /** How a moment is handed to a query: with its microseconds and its offset, so no zone shifts it. */
    public const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /**
     * @param  ConnectionInterface  $database  Whether the caller's transaction is open.
     * @param  AgreementBook  $book  The agreements, their versions and their lock.
     * @param  Guardianships  $guardianships  Who answers for a child.
     * @param  PersonAges  $ages  A person's age on a day.
     * @param  MembershipDays  $days  The time now and the organization's days.
     * @param  HookAnnouncer  $hooks  Announces a signature.
     * @param  StandingPeople  $standing  Holds the signer's rows against a merge for the write.
     * @param  AgreementHolds  $holds  Which agreements a cover is held to.
     * @param  GuardianNotOnRecordColumn  $notOnRecord  Whether a signature keeps that a guardian not on record signed it yet.
     */
    public function __construct(
        private ConnectionInterface $database,
        private AgreementBook $book,
        private Guardianships $guardianships,
        private PersonAges $ages,
        private MembershipDays $days,
        private HookAnnouncer $hooks,
        private StandingPeople $standing,
        private AgreementHolds $holds,
        private GuardianNotOnRecordColumn $notOnRecord,
    ) {}

    /**
     * The current version of each agreement a membership whose cover begins at a moment is held to, as
     * {@see AgreementHolds} answers it for the standing condition too, in which a person is not current
     * then.
     *
     * @param  ?Person  $person  The person; null for one not on file yet.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return list<AgreementVersion>
     */
    #[\Override]
    public function stillToSign(?Person $person, \DateTimeImmutable $at): array
    {
        $heldTo = $this->holds->heldTo($this->days->dayOf($at));
        /** @var list<Agreement> $held */
        $held = $heldTo === [] ? [] : array_values(Agreement::query()->whereKey($heldTo)->orderBy('key')->get()->all());
        $current = $this->book->currentVersions($held);
        $currentIn = $person === null ? [] : $this->currentIn($person, $held, $at);
        $toSign = [];
        foreach ($held as $agreement) {
            if (! ($currentIn[$agreement->id] ?? false)) {
                $toSign[] = $current[$agreement->id];
            }
        }

        return $this->book->withText($toSign);
    }

    /**
     * Whether a person is current in an agreement at a moment.
     *
     * @param  Person  $person  The person.
     * @param  Agreement  $agreement  The agreement.
     * @param  \DateTimeImmutable  $at  The moment.
     */
    #[\Override]
    public function isCurrent(Person $person, Agreement $agreement, \DateTimeImmutable $at): bool
    {
        return $this->currentIn($person, [$agreement], $at)[$agreement->id];
    }

    /**
     * Whether each of some people is current in an agreement at a moment: the agreement's versions read
     * in one statement and their signatures of it in one more for them all, and judged for each as
     * {@see isCurrent()} judges them.
     *
     * @param  list<Person>  $people  The people.
     * @param  Agreement  $agreement  The agreement.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return array<int, bool>
     */
    #[\Override]
    public function currentOfEach(array $people, Agreement $agreement, \DateTimeImmutable $at): array
    {
        $current = [];
        foreach ($this->signaturesOfEach($people, $agreement, $at) as $personId => ['person' => $person, 'signatures' => $theirs]) {
            $current[$personId] = $this->judged($person, [$agreement], $theirs, $at)[$agreement->id];
        }

        return $current;
    }

    /**
     * Who of some people is asked to sign an agreement again by a day still to come, at a moment
     * (AGR-3): each who is current in it then, as {@see currentOfEach()} judges them, is not known to be
     * under 18 then, and has a day to sign again by, as {@see statesOf()} answers it: being current, it is
     * after the moment's day, in the organization's days. Each asked is given the day and the number of
     * the version that holds it; a person not asked is left out. A person under 18 never signs alone, so
     * is not asked (AGR-8). The versions are read in one statement and the signatures of them all in one
     * more.
     *
     * @param  list<Person>  $people  The people.
     * @param  Agreement  $agreement  The agreement.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return array<int, array{signAgainBy: string, versionNumber: int}> By the people's row keys.
     */
    public function askedToSignAgain(array $people, Agreement $agreement, \DateTimeImmutable $at): array
    {
        $asked = [];
        foreach ($this->signaturesOfEach($people, $agreement, $at) as $personId => ['person' => $person, 'signatures' => $theirs]) {
            $age = $this->ages->ageOn($person, $at);
            if ($age !== null && $age < self::ADULT_AGE) {
                continue;
            }
            $again = self::dayToSignAgain($theirs['byAgreement'][$agreement->id], $theirs['numbers'], $theirs['againBy'][$agreement->id] ?? []);
            if ($again === null || ! $this->judged($person, [$agreement], $theirs, $at)[$agreement->id]) {
                continue;
            }
            $asked[$personId] = ['signAgainBy' => $again['day'], 'versionNumber' => $again['number']];
        }

        return $asked;
    }

    /**
     * Record a signature, inside the caller's transaction: now, or at the moment it was signed where it
     * carries one, held to the version current at that moment. One signed on paper is held to no version:
     * an admin records it against the version on the paper, whichever that is (AGR-7).
     *
     * @param  SignatureToRecord  $signature  What is signed, for whom and by whom.
     * @return AgreementSignature|Refusal A refusal: `versionNotCurrent` naming `versionNumber`;
     *                                    `guardianNeeded` for a person under 18 signing for themselves, or a
     *                                    guardian not on record for a person under 18.
     *
     * @throws \LogicException When no transaction is open.
     * @throws RecordGone When the person or the guardian was merged into another record.
     */
    #[\Override]
    public function record(SignatureToRecord $signature): AgreementSignature|Refusal
    {
        if ($this->database->transactionLevel() === 0) {
            throw new \LogicException('A signature is recorded inside the transaction of the change it belongs to.');
        }
        $this->standing->hold($signature->person, ...($signature->guardian === null ? [] : [$signature->guardian]));
        $agreement = $this->book->agreementOf($signature->version);
        $this->book->lockToSign($agreement);
        $current = match (true) {
            // The paper is the evidence of what was signed, so one on paper is held to no version (AGR-7).
            $signature->place === AgreementSigningPlace::Paper => $signature->version,
            $signature->signedAt === null => $this->book->currentVersions([$agreement])[$agreement->id],
            default => $this->currentAt($signature->version, $signature->signedAt),
        };
        if ($current->id !== $signature->version->id) {
            return new Refusal(
                RefusalCode::VersionNotCurrent,
                'A newer version of this agreement has been published. Read and sign that one.',
                "Version {$signature->version->number} of {$agreement->key} is not the current one; version {$current->number} is.",
                ['versionNumber' => "Version {$current->number} is the current one."],
            );
        }
        $now = $signature->signedAt ?? $this->days->now();
        $refusal = $signature->guardianNotOnRecord ? $this->notOnRecordRefusal($signature, $now) : $this->signerRefusal($signature->person, $signature->guardian, $now);
        if ($refusal !== null) {
            return $refusal;
        }
        $record = new AgreementSignature([
            'agreement_version_id' => $signature->version->id,
            'person_id' => $signature->person->id,
            'guardian_person_id' => $signature->guardian?->id,
            'place' => $signature->place,
            'name_as_signed' => $signature->nameAsSigned,
            'signed_at' => $now,
            // Written only where a request is named, so a signature given any other way is kept as before.
            ...($signature->signatureRequestKey === null ? [] : ['signature_request_id' => $signature->signatureRequestKey]),
            // While the column's migration is pending, a signature is kept without it, and none is so marked.
            ...($this->notOnRecord->isThere() ? ['signed_by_guardian_not_on_record' => $signature->guardianNotOnRecord] : []),
        ]);
        $record->save();
        $this->hooks->announce(HookName::AgreementSigned, [
            'signatureId' => $record->public_id,
            'personId' => $signature->person->public_id,
            'agreementKey' => $agreement->key,
            'versionNumber' => $signature->version->number,
            'guardianPersonId' => $signature->guardian?->public_id,
        ]);

        return $record;
    }

    /**
     * Where a person stands in each of some agreements at a moment: its current version, whether they are
     * current, the day by which they must sign again, and their signatures, the newest first, a voided one
     * among them, marked as not counted.
     *
     * @param  Person  $person  The person.
     * @param  list<Agreement>  $agreements  The agreements.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return list<PersonAgreementState> In the agreements' order.
     */
    public function statesOf(Person $person, array $agreements, \DateTimeImmutable $at): array
    {
        $current = $this->book->currentVersions($agreements);
        $signatures = $this->signaturesOf($person, $agreements, $at);
        $voided = $signatures['voided'];
        $currentIn = $this->judged($person, $agreements, $signatures, $at);
        $states = [];
        foreach ($agreements as $agreement) {
            $theirs = [...($signatures['byAgreement'][$agreement->id] ?? []), ...($voided[$agreement->id] ?? [])];
            usort($theirs, static fn (AgreementSignature $one, AgreementSignature $other): int => [$other->signed_at, $other->id] <=> [$one->signed_at, $one->id]);
            $voidedKeys = array_fill_keys(array_map(static fn (AgreementSignature $signature): int => $signature->id, $voided[$agreement->id] ?? []), true);
            $signAgainBy = self::signAgainBy($signatures['byAgreement'][$agreement->id] ?? [], $signatures['numbers'], $signatures['againBy'][$agreement->id] ?? []);
            $states[] = new PersonAgreementState($agreement, $current[$agreement->id], $currentIn[$agreement->id], $theirs, $signatures['numbers'], $voidedKeys, $signAgainBy);
        }

        return $states;
    }

    /**
     * Whether a person is current in each of some agreements at a moment.
     *
     * @param  Person  $person  The person.
     * @param  list<Agreement>  $agreements  The agreements.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return array<int, bool> By the agreements' row keys.
     */
    public function currentIn(Person $person, array $agreements, \DateTimeImmutable $at): array
    {
        return $this->judged($person, $agreements, $this->signaturesOf($person, $agreements, $at), $at);
    }

    /**
     * The public id of each person some signatures name, the people they are for and the guardians who
     * signed.
     *
     * @param  list<AgreementSignature>  $signatures  The signatures.
     * @return array<int, string> By the people's row keys.
     */
    public function peopleNamedBy(array $signatures): array
    {
        $keys = [];
        foreach ($signatures as $signature) {
            $keys[$signature->person_id] = true;
            if ($signature->guardian_person_id !== null) {
                $keys[$signature->guardian_person_id] = true;
            }
        }
        if ($keys === []) {
            return [];
        }
        $ids = [];
        foreach (Person::query()->whereKey(array_keys($keys))->get(['id', 'public_id']) as $person) {
            $ids[$person->id] = $person->public_id;
        }

        return $ids;
    }

    /**
     * Whether a person is current in each agreement, from their signatures of it: one counts that has not
     * run out where the agreement's signatures run out; one a guardian gave only while the person is
     * known to be under 18; one they gave themselves only where they were not under 18 on the day they
     * gave it, by the date of birth on record now, so a child who signed before their date of birth was
     * known is never made current by it (AGR-8, AGE-7); and one of a version only where no version numbered
     * above it requires everyone to sign again by the moment's day, in the organization's days, or an
     * earlier one (AGR-3).
     *
     * @param  Person  $person  The person.
     * @param  list<Agreement>  $agreements  The agreements.
     * @param  array{byAgreement: array<int, list<AgreementSignature>>, numbers: array<int, int>, voided: array<int, list<AgreementSignature>>, againBy: array<int, array<int, string>>}  $signatures  Their signatures up to the moment; the voided ones are not judged.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return array<int, bool> By the agreements' row keys.
     */
    private function judged(Person $person, array $agreements, array $signatures, \DateTimeImmutable $at): array
    {
        $age = $this->ages->ageOn($person, $at);
        $guardianCounts = $age !== null && $age < self::ADULT_AGE;
        $today = $this->days->dayOf($at);
        $current = [];
        foreach ($agreements as $agreement) {
            $current[$agreement->id] = false;
            $lowest = 1;
            foreach ($signatures['againBy'][$agreement->id] ?? [] as $number => $day) {
                if ($day <= $today && $number > $lowest) {
                    $lowest = $number;
                }
            }
            foreach ($signatures['byAgreement'][$agreement->id] ?? [] as $signature) {
                $lifetime = $agreement->signature_lifetime_days;
                $inTime = $lifetime === null || $signature->signed_at->addDays($lifetime) > $at;
                // A guardian's signature, on record or not, counts while the person is under 18 (AGR-8).
                $byGuardian = $signature->guardian_person_id !== null || $signature->getAttribute('signed_by_guardian_not_on_record') === true;
                $counts = $byGuardian ? $guardianCounts : $this->signedAsAdult($person, $signature);
                $recentEnough = ($signatures['numbers'][$signature->agreement_version_id] ?? 0) >= $lowest;
                if ($inTime && $counts && $recentEnough) {
                    $current[$agreement->id] = true;
                }
            }
        }

        return $current;
    }

    /**
     * Each of some people's signatures of one agreement up to a moment, the voided ones left out, as
     * {@see judged()} takes them: the agreement's versions read in one statement, and their signatures of
     * it in one more for them all.
     *
     * @param  list<Person>  $people  The people.
     * @param  Agreement  $agreement  The agreement.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return array<int, array{person: Person, signatures: array{byAgreement: array<int, list<AgreementSignature>>, numbers: array<int, int>, voided: array<int, list<AgreementSignature>>, againBy: array<int, array<int, string>>}}> By the people's row keys.
     */
    private function signaturesOfEach(array $people, Agreement $agreement, \DateTimeImmutable $at): array
    {
        if ($people === []) {
            return [];
        }
        $versions = $this->versionsOf([$agreement]);
        $byPerson = [];
        if ($versions['numbers'] !== []) {
            $found = AgreementSignature::query()->whereIn('person_id', array_map(static fn (Person $person): int => $person->id, $people))->whereIn('agreement_version_id', array_keys($versions['numbers']))
                ->where('signed_at', '<=', $at->format(self::MOMENT_FORMAT))->withExists('void')->orderBy('signed_at')->orderBy('id')->get()->all();
            foreach ($found as $signature) {
                if ($signature->getAttribute('void_exists') !== true) {
                    $byPerson[$signature->person_id][] = $signature;
                }
            }
        }
        $each = [];
        foreach ($people as $person) {
            $each[$person->id] = ['person' => $person, 'signatures' => ['byAgreement' => [$agreement->id => $byPerson[$person->id] ?? []], 'numbers' => $versions['numbers'], 'voided' => [], 'againBy' => $versions['againBy']]];
        }

        return $each;
    }

    /**
     * Whether a person who signed for themselves was not under 18 that day, by the date of birth on
     * record now; with none on record, nothing says they were.
     *
     * @param  Person  $person  The person.
     * @param  AgreementSignature  $signature  Their own signature.
     */
    private function signedAsAdult(Person $person, AgreementSignature $signature): bool
    {
        $age = $this->ages->ageOn($person, $signature->signed_at);

        return $age === null || $age >= self::ADULT_AGE;
    }

    /**
     * A person's signatures of some agreements made up to a moment, the oldest first, with the number of
     * each version and the days to sign again by, leaving out every one a merge voided, which are given
     * apart, read in the same statement.
     *
     * @param  Person  $person  The person.
     * @param  list<Agreement>  $agreements  The agreements.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return array{byAgreement: array<int, list<AgreementSignature>>, numbers: array<int, int>, voided: array<int, list<AgreementSignature>>, againBy: array<int, array<int, string>>} The signatures that count by the agreements' row keys, the versions' numbers by their row keys, the voided ones by the agreements' row keys, and each day to sign again by, by the agreements' row keys and the versions' numbers.
     */
    private function signaturesOf(Person $person, array $agreements, \DateTimeImmutable $at): array
    {
        $voided = [];
        if ($agreements === []) {
            return ['byAgreement' => [], 'numbers' => [], 'voided' => [], 'againBy' => []];
        }
        ['agreementOf' => $agreementOf, 'numbers' => $numbers, 'againBy' => $againBy] = $this->versionsOf($agreements);
        $byAgreement = [];
        $found = [];
        if ($agreementOf !== []) {
            $query = AgreementSignature::query()->where('person_id', $person->id)->whereIn('agreement_version_id', array_keys($agreementOf))
                ->where('signed_at', '<=', $at->format(self::MOMENT_FORMAT));
            $found = $query->withExists('void')->orderBy('signed_at')->orderBy('id')->get()->all();
        }
        foreach ($found as $signature) {
            if ($signature->getAttribute('void_exists') === true) {
                $voided[$agreementOf[$signature->agreement_version_id]][] = $signature;
            } else {
                $byAgreement[$agreementOf[$signature->agreement_version_id]][] = $signature;
            }
        }

        return ['byAgreement' => $byAgreement, 'numbers' => $numbers, 'voided' => $voided, 'againBy' => $againBy];
    }

    /**
     * The versions of some agreements, read in one statement without their text: the agreement and the
     * number of each, and the day to sign again by of each that keeps one.
     *
     * @param  non-empty-list<Agreement>  $agreements  The agreements.
     * @return array{agreementOf: array<int, int>, numbers: array<int, int>, againBy: array<int, array<int, string>>} The agreements' and the numbers by the versions' row keys, and the days by the agreements' row keys and the versions' numbers.
     */
    private function versionsOf(array $agreements): array
    {
        $columns = $this->book->keepsSignAgainBy() ? ['id', 'agreement_id', 'number', 'sign_again_by'] : ['id', 'agreement_id', 'number'];
        $versions = AgreementVersion::query()->whereIn('agreement_id', array_map(static fn (Agreement $agreement): int => $agreement->id, $agreements))->get($columns);
        $agreementOf = [];
        $numbers = [];
        $againBy = [];
        foreach ($versions as $version) {
            $agreementOf[$version->id] = $version->agreement_id;
            $numbers[$version->id] = $version->number;
            $day = $version->getAttribute('sign_again_by');
            if (is_string($day)) {
                $againBy[$version->agreement_id][$version->number] = $day;
            }
        }

        return ['agreementOf' => $agreementOf, 'numbers' => $numbers, 'againBy' => $againBy];
    }

    /**
     * The day by which a person must sign an agreement again: the earliest day to sign again by among the
     * versions numbered above the highest they signed, a voided signature left out; null where none of
     * them keeps one, or where they signed nothing that is not voided. It is given whether the day has
     * come or not.
     *
     * @param  list<AgreementSignature>  $signed  Their signatures of it that are not voided.
     * @param  array<int, int>  $numbers  The versions' numbers by their row keys.
     * @param  array<int, string>  $againBy  Its days to sign again by, by the versions' numbers.
     */
    private static function signAgainBy(array $signed, array $numbers, array $againBy): ?string
    {
        return self::dayToSignAgain($signed, $numbers, $againBy)['day'] ?? null;
    }

    /**
     * The day by which a person must sign an agreement again, as {@see signAgainBy()} gives it, with the
     * number of the version that holds it: of two that hold the same day, the lower.
     *
     * @param  list<AgreementSignature>  $signed  Their signatures of it that are not voided.
     * @param  array<int, int>  $numbers  The versions' numbers by their row keys.
     * @param  array<int, string>  $againBy  Its days to sign again by, by the versions' numbers.
     * @return ?array{day: string, number: int}
     */
    private static function dayToSignAgain(array $signed, array $numbers, array $againBy): ?array
    {
        if ($signed === []) {
            return null;
        }
        $highest = max(array_map(static fn (AgreementSignature $signature): int => $numbers[$signature->agreement_version_id] ?? 0, $signed));
        $earliest = null;
        foreach ($againBy as $number => $day) {
            if ($number > $highest && ($earliest === null || $day < $earliest['day'] || ($day === $earliest['day'] && $number < $earliest['number']))) {
                $earliest = ['day' => $day, 'number' => $number];
            }
        }

        return $earliest;
    }

    /**
     * The version of an agreement that was current at a moment: the newest that had taken its place by then.
     *
     * @param  AgreementVersion  $version  A version of the agreement.
     * @param  \DateTimeImmutable  $at  The moment.
     */
    private function currentAt(AgreementVersion $version, \DateTimeImmutable $at): AgreementVersion
    {
        $newer = AgreementVersion::query()->where('agreement_id', $version->agreement_id)->where('number', '>', $version->number)
            ->where('created_at', '<=', $at->format(self::MOMENT_FORMAT))->orderByDesc('number')->first();

        return $newer ?? $version;
    }

    /**
     * Why a signature by a parent or guardian not on record may not be recorded, if it may not: it is taken
     * only for a person under 18, through a signature request at a class's check-in, naming no guardian,
     * once the column that keeps it is there (AGR-6, AGR-8). Every other way of signing refuses it as a
     * person under 18 signing without a guardian on record is refused.
     *
     * @param  SignatureToRecord  $signature  The signature, marked as by a guardian not on record.
     * @param  \DateTimeImmutable  $now  The moment of signing.
     */
    private function notOnRecordRefusal(SignatureToRecord $signature, \DateTimeImmutable $now): ?Refusal
    {
        $age = $this->ages->ageOn($signature->person, $now);
        $taken = $age !== null && $age < self::ADULT_AGE
            && $signature->guardian === null
            && $signature->place === AgreementSigningPlace::CheckIn
            && $signature->signatureRequestKey !== null
            && $this->notOnRecord->isThere();

        return $taken ? null : new Refusal(
            RefusalCode::GuardianNeeded,
            'Only a guardian on record signs for a person under 18.',
            'A signature by a guardian not on record is taken only for a person under 18, through a signature request at a class\'s check-in.',
        );
    }

    /**
     * Why the signer may not sign this, if they may not: a person known to be under 18 signs through a
     * guardian, and a guardian signs only for a person under 18 they are on record for.
     *
     * @param  Person  $person  Whom it is for.
     * @param  ?Person  $guardian  The guardian who signs; null where the person does.
     * @param  \DateTimeImmutable  $now  The moment of signing.
     */
    private function signerRefusal(Person $person, ?Person $guardian, \DateTimeImmutable $now): ?Refusal
    {
        $age = $this->ages->ageOn($person, $now);
        $under18 = $age !== null && $age < self::ADULT_AGE;
        if ($guardian === null && ! $under18) {
            return null;
        }
        if ($guardian !== null && $under18) {
            foreach ($this->guardianships->guardiansOf($person) as $onRecord) {
                if ($onRecord->id === $guardian->id) {
                    return null;
                }
            }
        }

        return new Refusal(
            RefusalCode::GuardianNeeded,
            $guardian === null ? 'A person under 18 has their agreements signed by a guardian on record.' : 'Only a guardian on record signs for a person under 18.',
            $guardian === null ? 'The person is under 18 by their date of birth; a guardian on record signs for them.' : 'The guardian named is not on record for this person, or the person is not under 18.',
        );
    }
}
