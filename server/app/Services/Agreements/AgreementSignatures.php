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
 * sign for themselves: a guardian on record signs for them, and is named on the signature. A guardian's
 * reach ends on the child's eighteenth birthday, and so does what their signature counts for; it stays on
 * record, as every signature does.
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
     * Whether each of some people is current in an agreement at a moment: their signatures of it read in
     * one statement for them all, and judged for each as {@see isCurrent()} judges them.
     *
     * @param  list<Person>  $people  The people.
     * @param  Agreement  $agreement  The agreement.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return array<int, bool>
     */
    #[\Override]
    public function currentOfEach(array $people, Agreement $agreement, \DateTimeImmutable $at): array
    {
        if ($people === []) {
            return [];
        }
        $versionKeys = AgreementVersion::query()->where('agreement_id', $agreement->id)->pluck('id')->all();
        $byPerson = [];
        if ($versionKeys !== []) {
            $found = AgreementSignature::query()->whereIn('person_id', array_map(static fn (Person $person): int => $person->id, $people))->whereIn('agreement_version_id', $versionKeys)
                ->where('signed_at', '<=', $at->format(self::MOMENT_FORMAT))->withExists('void')->orderBy('signed_at')->orderBy('id')->get()->all();
            foreach ($found as $signature) {
                if ($signature->getAttribute('void_exists') !== true) {
                    $byPerson[$signature->person_id][] = $signature;
                }
            }
        }
        $current = [];
        foreach ($people as $person) {
            $current[$person->id] = $this->judged($person, [$agreement], ['byAgreement' => [$agreement->id => $byPerson[$person->id] ?? []], 'numbers' => [], 'voided' => []], $at)[$agreement->id];
        }

        return $current;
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
        $refusal = $this->signerRefusal($signature->person, $signature->guardian, $now);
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
     * current, and their signatures, the newest first, a voided one among them, marked as not counted.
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
            $states[] = new PersonAgreementState($agreement, $current[$agreement->id], $currentIn[$agreement->id], $theirs, $signatures['numbers'], $voidedKeys);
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
     * known to be under 18; and one they gave themselves only where they were not under 18 on the day they
     * gave it, by the date of birth on record now, so a child who signed before their date of birth was
     * known is never made current by it (AGR-8, AGE-7).
     *
     * @param  Person  $person  The person.
     * @param  list<Agreement>  $agreements  The agreements.
     * @param  array{byAgreement: array<int, list<AgreementSignature>>, numbers: array<int, int>, voided: array<int, list<AgreementSignature>>}  $signatures  Their signatures up to the moment; the voided ones are not judged.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return array<int, bool> By the agreements' row keys.
     */
    private function judged(Person $person, array $agreements, array $signatures, \DateTimeImmutable $at): array
    {
        $age = $this->ages->ageOn($person, $at);
        $guardianCounts = $age !== null && $age < self::ADULT_AGE;
        $current = [];
        foreach ($agreements as $agreement) {
            $current[$agreement->id] = false;
            foreach ($signatures['byAgreement'][$agreement->id] ?? [] as $signature) {
                $lifetime = $agreement->signature_lifetime_days;
                $inTime = $lifetime === null || $signature->signed_at->addDays($lifetime) > $at;
                $counts = $signature->guardian_person_id === null ? $this->signedAsAdult($person, $signature) : $guardianCounts;
                if ($inTime && $counts) {
                    $current[$agreement->id] = true;
                }
            }
        }

        return $current;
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
     * each version signed, leaving out every one a merge voided, which are given apart, read in the same
     * statement.
     *
     * @param  Person  $person  The person.
     * @param  list<Agreement>  $agreements  The agreements.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return array{byAgreement: array<int, list<AgreementSignature>>, numbers: array<int, int>, voided: array<int, list<AgreementSignature>>} The signatures that count by the agreements' row keys, the versions' numbers by their row keys, and the voided ones by the agreements' row keys.
     */
    private function signaturesOf(Person $person, array $agreements, \DateTimeImmutable $at): array
    {
        $voided = [];
        if ($agreements === []) {
            return ['byAgreement' => [], 'numbers' => [], 'voided' => []];
        }
        $versions = AgreementVersion::query()->whereIn('agreement_id', array_map(static fn (Agreement $agreement): int => $agreement->id, $agreements))->get(['id', 'agreement_id', 'number']);
        $agreementOf = [];
        $numbers = [];
        foreach ($versions as $version) {
            $agreementOf[$version->id] = $version->agreement_id;
            $numbers[$version->id] = $version->number;
        }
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

        return ['byAgreement' => $byAgreement, 'numbers' => $numbers, 'voided' => $voided];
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
