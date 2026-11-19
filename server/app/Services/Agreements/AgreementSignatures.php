<?php

declare(strict_types=1);

namespace App\Services\Agreements;

use App\Contracts\Agreements\Agreements;
use App\Contracts\HookAnnouncer;
use App\Contracts\People\Guardianships;
use App\Contracts\People\PersonAges;
use App\Enums\Agreements\AgreementSigner;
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
 * that comes after moves the signature to the person kept. A person known to be under 18 is current
 * only once two have signed, in any order: they themselves, and a parent or guardian (AGR-8). A guardian
 * on record signs for them, and is named on the signature; or, through a signature request at a class's
 * check-in alone, a parent or guardian signs in the name they type, with no guardian on record named, and
 * the signature is marked so (AGR-6). Both count alike as the guardian's part. Each signer's part is a
 * row of its own. On the child's eighteenth birthday neither counts any more, and they sign as an adult;
 * both stay on record, as every signature does. A version published to require everyone to sign again
 * keeps a day: from that day, in the organization's days, a signature of an earlier version no longer
 * counts.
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
     * (AGR-3): each who is current in it then, as {@see currentOfEach()} judges them, and has a day to
     * sign again by, as {@see statesOf()} answers it: being current, it is after the moment's day, in the
     * organization's days. A person under 18 is asked as anyone else is, by the earlier day of their own
     * part and their guardian's (AGR-8). Each asked is given the day and the number of the version that
     * holds it; a person not asked is left out. The versions are read in one statement and the signatures
     * of them all in one more.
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
            $again = $this->againOf($person, $theirs['byAgreement'][$agreement->id], $theirs['numbers'], $theirs['againBy'][$agreement->id] ?? [], $at);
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
     *                                    `guardianNeeded` for a guardian not on record for a person under
     *                                    18, or a person under 18 recorded on paper with no guardian.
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
        $refusal = $signature->guardianNotOnRecord ? $this->notOnRecordRefusal($signature, $now) : $this->signerRefusal($signature, $now);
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
     * The refusal of a signature that would change nothing (AGR-8): a second signature of the same part,
     * the person's own or a guardian's, of the same version, where one of that part and version counts
     * now, as {@see stillToSignOf()} counts it, and the agreement's signatures never run out. Every other
     * signature is taken as before: one of a newer version, signed ahead of a day to sign again (AGR-3),
     * and a renewal of an agreement whose signatures run out, whenever it is made.
     *
     * @param  SignatureToRecord  $signature  What is to be signed, now.
     * @return ?Refusal A refusal with code `alreadySigned`, naming who signed the part only where the
     *                  caller may know it: the person, for their own part, or the guardian who is signing,
     *                  where they signed it themselves; otherwise a parent or guardian. Null where the
     *                  signature is taken.
     */
    public function alreadySigned(SignatureToRecord $signature): ?Refusal
    {
        $agreement = $this->book->agreementOf($signature->version);
        if ($agreement->signature_lifetime_days !== null) {
            return null;
        }
        $now = $this->days->now();
        $part = $signature->guardian !== null || $signature->guardianNotOnRecord ? AgreementSigner::Guardian : AgreementSigner::Person;
        $signatures = $this->signaturesOf($signature->person, [$agreement], $now);
        foreach ($this->counting($signature->person, $agreement, $signatures, $now, $this->isMinor($signature->person, $now)) as $counted) {
            if ($counted->signer() !== $part || $counted->agreement_version_id !== $signature->version->id) {
                continue;
            }
            $name = match (true) {
                $part === AgreementSigner::Person => $signature->person->display_name,
                $signature->guardian !== null && $counted->guardian_person_id === $signature->guardian->id => $signature->guardian->display_name,
                default => 'A parent or guardian',
            };

            return new Refusal(RefusalCode::AlreadySigned, "{$name} has signed this already.", "A signature of the {$part->value}'s part of this version counts already, and the agreement's signatures never run out.");
        }

        return null;
    }

    /**
     * Where a person stands in each of some agreements at a moment: its current version, whether they are
     * current, who still signs it for them, the day by which they must sign again, and their signatures,
     * the newest first, a voided one among them, marked as not counted.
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
        $stillToSign = $this->stillToSignOf($person, $agreements, $signatures, $at);
        $states = [];
        foreach ($agreements as $agreement) {
            $theirs = [...($signatures['byAgreement'][$agreement->id] ?? []), ...($voided[$agreement->id] ?? [])];
            usort($theirs, static fn (AgreementSignature $one, AgreementSignature $other): int => [$other->signed_at, $other->id] <=> [$one->signed_at, $one->id]);
            $voidedKeys = array_fill_keys(array_map(static fn (AgreementSignature $signature): int => $signature->id, $voided[$agreement->id] ?? []), true);
            $signAgainBy = $this->againOf($person, $signatures['byAgreement'][$agreement->id] ?? [], $signatures['numbers'], $signatures['againBy'][$agreement->id] ?? [], $at)['day'] ?? null;
            $states[] = new PersonAgreementState($agreement, $current[$agreement->id], $stillToSign[$agreement->id] === [], $theirs, $signatures['numbers'], $voidedKeys, $signAgainBy, $stillToSign[$agreement->id]);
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
     * Whether a person is current in each agreement, from their signatures of it: current where no part
     * is still to sign, as {@see stillToSignOf()} reads it.
     *
     * @param  Person  $person  The person.
     * @param  list<Agreement>  $agreements  The agreements.
     * @param  array{byAgreement: array<int, list<AgreementSignature>>, numbers: array<int, int>, voided: array<int, list<AgreementSignature>>, againBy: array<int, array<int, string>>}  $signatures  Their signatures up to the moment; the voided ones are not judged.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return array<int, bool> By the agreements' row keys.
     */
    private function judged(Person $person, array $agreements, array $signatures, \DateTimeImmutable $at): array
    {
        return array_map(static fn (array $missing): bool => $missing === [], $this->stillToSignOf($person, $agreements, $signatures, $at));
    }

    /**
     * Who still signs each agreement for a person at a moment, from their signatures of it (AGR-3, AGR-8,
     * AGE-7). A signature counts that has not run out, where the agreement's signatures run out, and that
     * is of a version no version numbered above it has required everyone to sign again by the moment's
     * day, in the organization's days, or an earlier one. A person known to be under 18 then needs two
     * that count, in any order and of any versions: a guardian's, on record or not, and their own, given
     * while they were under 18. Anyone else needs one of their own, given where they were not under 18 on
     * the day they gave it, by the date of birth on record now, so a child who signed before their date of
     * birth was known is never made current by it alone, and nothing a guardian gave counts for them.
     *
     * @param  Person  $person  The person.
     * @param  list<Agreement>  $agreements  The agreements.
     * @param  array{byAgreement: array<int, list<AgreementSignature>>, numbers: array<int, int>, voided: array<int, list<AgreementSignature>>, againBy: array<int, array<int, string>>}  $signatures  Their signatures up to the moment; the voided ones are not judged.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return array<int, list<AgreementSigner>> By the agreements' row keys: the person first, then the guardian; empty where they are current.
     */
    private function stillToSignOf(Person $person, array $agreements, array $signatures, \DateTimeImmutable $at): array
    {
        $minor = $this->isMinor($person, $at);
        $needed = $minor ? [AgreementSigner::Person, AgreementSigner::Guardian] : [AgreementSigner::Person];
        $missing = [];
        foreach ($agreements as $agreement) {
            $counted = [];
            foreach ($this->counting($person, $agreement, $signatures, $at, $minor) as $signature) {
                $counted[$signature->signer()->value] = true;
            }
            $missing[$agreement->id] = array_values(array_filter($needed, static fn (AgreementSigner $signer): bool => ! isset($counted[$signer->value])));
        }

        return $missing;
    }

    /**
     * A person's signatures of an agreement that count at a moment, each for the part it gives, as
     * {@see stillToSignOf()} counts them.
     *
     * @param  Person  $person  The person.
     * @param  Agreement  $agreement  The agreement.
     * @param  array{byAgreement: array<int, list<AgreementSignature>>, numbers: array<int, int>, voided: array<int, list<AgreementSignature>>, againBy: array<int, array<int, string>>}  $signatures  Their signatures up to the moment.
     * @param  \DateTimeImmutable  $at  The moment.
     * @param  bool  $minor  Whether the person is known to be under 18 at the moment.
     * @return list<AgreementSignature>
     */
    private function counting(Person $person, Agreement $agreement, array $signatures, \DateTimeImmutable $at, bool $minor): array
    {
        $today = $this->days->dayOf($at);
        $lowest = 1;
        foreach ($signatures['againBy'][$agreement->id] ?? [] as $number => $day) {
            if ($day <= $today && $number > $lowest) {
                $lowest = $number;
            }
        }
        $lifetime = $agreement->signature_lifetime_days;
        $counting = [];
        foreach ($signatures['byAgreement'][$agreement->id] ?? [] as $signature) {
            $inTime = $lifetime === null || $signature->signed_at->addDays($lifetime) > $at;
            $recentEnough = ($signatures['numbers'][$signature->agreement_version_id] ?? 0) >= $lowest;
            $byGuardian = $signature->signer() === AgreementSigner::Guardian;
            $counts = $minor ? ($byGuardian || ! $this->signedAsAdult($person, $signature)) : (! $byGuardian && $this->signedAsAdult($person, $signature));
            if ($inTime && $recentEnough && $counts) {
                $counting[] = $signature;
            }
        }

        return $counting;
    }

    /**
     * Whether a person is known to be under 18 at a moment, by the date of birth on record; with none on
     * record, nothing says they are.
     *
     * @param  Person  $person  The person.
     * @param  \DateTimeImmutable  $at  The moment.
     */
    private function isMinor(Person $person, \DateTimeImmutable $at): bool
    {
        $age = $this->ages->ageOn($person, $at);

        return $age !== null && $age < self::ADULT_AGE;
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
     * The day by which a person must sign an agreement again, with the number of the version that holds
     * it, as {@see dayToSignAgain()} reads it from their signatures: for a person known to be under 18 at
     * the moment, read for their own part and for their guardian's apart, and the earlier of the two
     * (AGR-8). It is given whether the day has come or not.
     *
     * @param  Person  $person  The person.
     * @param  list<AgreementSignature>  $signed  Their signatures of it that are not voided.
     * @param  array<int, int>  $numbers  The versions' numbers by their row keys.
     * @param  array<int, string>  $againBy  Its days to sign again by, by the versions' numbers.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return ?array{day: string, number: int}
     */
    private function againOf(Person $person, array $signed, array $numbers, array $againBy, \DateTimeImmutable $at): ?array
    {
        if (! $this->isMinor($person, $at)) {
            return self::dayToSignAgain($signed, $numbers, $againBy);
        }
        $earliest = null;
        foreach (AgreementSigner::cases() as $part) {
            $again = self::dayToSignAgain(array_values(array_filter($signed, static fn (AgreementSignature $signature): bool => $signature->signer() === $part)), $numbers, $againBy);
            if ($again !== null && ($earliest === null || [$again['day'], $again['number']] < [$earliest['day'], $earliest['number']])) {
                $earliest = $again;
            }
        }

        return $earliest;
    }

    /**
     * The day by which a person must sign an agreement again: the earliest day to sign again by among the
     * versions numbered above the highest of some signatures, a voided one left out, with the number of
     * the version that holds it, of two that hold the same day the lower; null where none of them keeps
     * one, or where there are no signatures.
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
     * Why the signer may not sign this, if they may not: a person signs their own part at any age, but a
     * person known to be under 18 is recorded on paper only with a guardian on record named (AGR-7); and a
     * guardian signs only for a person under 18 they are on record for.
     *
     * @param  SignatureToRecord  $signature  The signature.
     * @param  \DateTimeImmutable  $now  The moment of signing.
     */
    private function signerRefusal(SignatureToRecord $signature, \DateTimeImmutable $now): ?Refusal
    {
        $under18 = $this->isMinor($signature->person, $now);
        $guardian = $signature->guardian;
        if ($guardian === null) {
            return $under18 && $signature->place === AgreementSigningPlace::Paper ? new Refusal(
                RefusalCode::GuardianNeeded,
                'A paper signature of a person under 18 is recorded with the guardian on record who signed it.',
                'The person is under 18 by their date of birth; a paper signature names the guardian on record.',
            ) : null;
        }
        if ($under18) {
            foreach ($this->guardianships->guardiansOf($signature->person) as $onRecord) {
                if ($onRecord->id === $guardian->id) {
                    return null;
                }
            }
        }

        return new Refusal(
            RefusalCode::GuardianNeeded,
            'Only a guardian on record signs for a person under 18.',
            'The guardian named is not on record for this person, or the person is not under 18.',
        );
    }
}
