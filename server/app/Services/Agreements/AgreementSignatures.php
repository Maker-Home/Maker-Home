<?php

declare(strict_types=1);

namespace App\Services\Agreements;

use App\Contracts\Agreements\AgreementRepository;
use App\Contracts\HookAnnouncer;
use App\Contracts\People\GuardianshipRepository;
use App\Contracts\People\Minors;
use App\Enums\Agreements\AgreementSigner;
use App\Enums\Agreements\AgreementSigningPlace;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\RefusalCode;
use App\Models\Agreements\AgreementSignature;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentVersion;
use App\Models\People\Person;
use App\Services\Memberships\MembershipDays;
use App\Services\People\UnmergedPeople;
use App\Support\Agreements\AgreementReaders;
use App\Support\Agreements\PersonAgreementState;
use App\Support\Agreements\RecordSignatureRequest;
use App\Support\Audit\RecordGone;
use App\Support\People\AgeOnRecord;
use App\Support\PeopleSets\PeopleSets;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Signatures, and whether a person is current (AGR-2, AGR-3, AGR-5, AGR-8, AGE-7): the one
 * place a signature is recorded, and the one rule of currency, which {@see AgreementRepository} states.
 *
 * A signature is recorded inside the caller's transaction, with the person it is for and the guardian
 * who signs held against a merge (MEM-14), under the shared lock on its agreement that publishing waits
 * for, and only of the version that is current then. A merge of either that commits first leaves nothing recorded; one
 * that comes after moves the signature to the person kept. A person known to be under 18 is current
 * only once two have signed, in any order: they themselves, and a parent or guardian (AGR-8). Under 18 is
 * decided by {@see Minors} alone. A guardian on record signs for them, and is named on the signature; or,
 * through a signature request at a session's check-in or at onboarding, or on a paper an admin records, a
 * parent or guardian signs in the name they give, with no guardian on record named, and the signature is
 * marked so (AGR-6, AGR-7, MEM-22). Both count alike as the guardian's part. Each signer's part is a
 * row of its own. On the child's eighteenth birthday neither counts any more, and they sign as an adult;
 * both stay on record, as every signature does. A version published to require everyone to sign again
 * keeps a day: from that day, in the organization's days, a signature of an earlier version stops
 * counting.
 */
final readonly class AgreementSignatures implements AgreementRepository
{
    /** How a moment is handed to a query: with its microseconds and its offset, so no zone shifts it. */
    public const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /**
     * @param  ConnectionResolverInterface  $connections  Whether the caller's transaction is open. Its default connection is asked at each call.
     * @param  AgreementDocuments  $repository  The agreements, their versions and their lock.
     * @param  GuardianshipRepository  $guardianships  Who answers for a child.
     * @param  Minors  $minors  Whether a person is under 18 at a moment, the one place it is decided.
     * @param  MembershipDays  $days  The time now and the organization's days.
     * @param  HookAnnouncer  $hooks  Announces a signature.
     * @param  UnmergedPeople  $standing  Holds the signer's rows against a merge for the write.
     * @param  AgreementHolds  $holds  Which agreements a cover is held to.
     * @param  GuardianNotOnRecordColumn  $notOnRecord  Whether a signature keeps that a guardian not on record signed it yet.
     * @param  PeopleSets  $sets  Whether the person a signature is for is in the set an agreement is for.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private AgreementDocuments $repository,
        private GuardianshipRepository $guardianships,
        private Minors $minors,
        private MembershipDays $days,
        private HookAnnouncer $hooks,
        private UnmergedPeople $standing,
        private AgreementHolds $holds,
        private GuardianNotOnRecordColumn $notOnRecord,
        private PeopleSets $sets,
        private AskedAgreements $asked,
    ) {}

    /**
     * The current version of each agreement a membership whose cover begins at a moment is held to, as
     * {@see AgreementHolds} answers it for the standing condition too, asked of the person
     * ({@see AskedAgreements}) and in which they are not current then, by the title each stands at.
     *
     * @param  ?Person  $person  The person; null for one not on file yet.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return list<DocumentVersion>
     */
    #[\Override]
    public function listUnsigned(?Person $person, \DateTimeImmutable $at): array
    {
        $heldTo = $this->holds->heldTo($this->days->dayOf($at));
        /** @var list<Document> $held */
        $held = $heldTo === [] ? [] : $this->asked->of($person, array_values(Document::query()->whereKey($heldTo)->orderBy('id')->get()->all()), $at);
        $current = $this->repository->currentVersions($held);
        usort($held, static fn (Document $one, Document $other): int => [$current[$one->id]->title, $one->id] <=> [$current[$other->id]->title, $other->id]);
        $currentIn = $person === null ? [] : $this->currentIn($person, $held, $at);
        $toSign = [];
        foreach ($held as $agreement) {
            if (! ($currentIn[$agreement->id] ?? false)) {
                $toSign[] = $current[$agreement->id];
            }
        }

        return $toSign;
    }

    /**
     * Whether a person is current in an agreement at a moment.
     *
     * @param  \DateTimeImmutable  $at  The moment.
     */
    #[\Override]
    public function isCurrent(Person $person, Document $agreement, \DateTimeImmutable $at): bool
    {
        return $this->currentIn($person, [$agreement], $at)[$agreement->id];
    }

    /**
     * Whether each of some people is current in an agreement at a moment: the agreement's versions read
     * in one statement and their signatures of it in one more for them all, and judged for each as
     * {@see isCurrent()} judges them.
     *
     * @param  \DateTimeImmutable  $at  The moment.
     * @param  list<Person>  $people  The people.
     * @return array<int, bool>
     */
    #[\Override]
    public function isCurrentByPerson(array $people, Document $agreement, \DateTimeImmutable $at): array
    {
        $current = [];
        foreach ($this->signaturesOfEach($people, $agreement, $at) as $personId => ['age' => $age, 'signatures' => $theirs]) {
            $current[$personId] = $this->judged($age, [$agreement], $theirs, $at)[$agreement->id];
        }

        return $current;
    }

    /**
     * Whether each of some people is current in the agreement asked of them at a moment, judged as
     * {@see isCurrent()} judges one: the agreements' versions read in one statement, the people's signatures of
     * them in one more for them all, and their ages in at most one.
     *
     * @param  array<array-key, array{0: Person, 1: Document}>  $asked  Each person and the agreement asked of them.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return array<array-key, bool> By the keys of what was asked.
     */
    #[\Override]
    public function isCurrentOfEach(array $asked, \DateTimeImmutable $at): array
    {
        if ($asked === []) {
            return [];
        }
        $people = [];
        $agreements = [];
        foreach ($asked as [$person, $agreement]) {
            $people[$person->id] = $person;
            $agreements[$agreement->id] = $agreement;
        }
        $each = $this->signaturesOfAll(array_values($people), array_values($agreements), $at);
        $current = [];
        foreach ($asked as $key => [$person, $agreement]) {
            ['age' => $age, 'signatures' => $theirs] = $each[$person->id];
            $current[$key] = $this->judged($age, [$agreement], $theirs, $at)[$agreement->id];
        }

        return $current;
    }

    /**
     * Whether each of some agreements is asked of each of some people, as {@see AskedAgreements::ofEach()} reads it.
     *
     * @param  list<Document>  $agreements  The agreements.
     * @return array<int, array<int, bool>> By the person's row key, then the agreement's.
     */
    #[\Override]
    public function listRequired(array $people, array $agreements): array
    {
        return $this->asked->ofEach($people, $agreements);
    }

    /**
     * Who still signs an agreement for each of some people at a moment, as {@see statesOf()} answers it
     * for one, each person asked of one agreement: the agreements' versions read in one statement and the
     * people's signatures of them in one more for them all.
     *
     * @param  array<int, array{0: Person, 1: Document}>  $asked  Each person and the agreement asked of them.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return array<int, list<AgreementSigner>> By the keys of what was asked: the person first, then the guardian; empty where they are current.
     */
    public function stillToSignOfEach(array $asked, \DateTimeImmutable $at): array
    {
        return array_map(static fn (array $parts): array => $parts['stillToSign'], $this->partsOfEach($asked, $at));
    }

    /**
     * The parts an agreement takes for each of some people at a moment, and who of them still signs, read
     * as {@see stillToSignOfEach()} reads it: the parts are `person` alone for an adult, and `person` then
     * `guardian` for a person under 18 as {@see Minors} answers it; who still signs is always among them.
     *
     * @param  array<int, array{0: Person, 1: Document}>  $asked  Each person and the agreement asked of them.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return array<int, array{signers: list<AgreementSigner>, stillToSign: list<AgreementSigner>}> By the keys of what was asked.
     */
    public function partsOfEach(array $asked, \DateTimeImmutable $at): array
    {
        if ($asked === []) {
            return [];
        }
        $people = [];
        $agreements = [];
        foreach ($asked as [$person, $agreement]) {
            $people[$person->id] = $person;
            $agreements[$agreement->id] = $agreement;
        }
        $each = $this->signaturesOfAll(array_values($people), array_values($agreements), $at);
        $parts = [];
        foreach ($asked as $key => [$person, $agreement]) {
            ['age' => $age, 'signatures' => $theirs] = $each[$person->id];
            $parts[$key] = ['signers' => $this->signersOf($age, $at), 'stillToSign' => $this->stillToSignOf($age, [$agreement], $theirs, $at)[$agreement->id]];
        }

        return $parts;
    }

    /**
     * The parts an agreement takes for each of some people at a moment, whatever they have signed: `person`
     * alone for an adult, and `person` then `guardian` for a person under 18 as {@see Minors} answers it,
     * their ages read in at most one statement.
     *
     * @param  \DateTimeImmutable  $at  The moment.
     * @param  list<Person>  $people  The people.
     * @return array<int, list<AgreementSigner>> By the people's row keys.
     */
    public function signersOfEach(array $people, \DateTimeImmutable $at): array
    {
        $signers = [];
        foreach ($this->minors->getAgesOnRecordByPerson($people) as $key => $age) {
            $signers[$key] = $this->signersOf($age, $at);
        }

        return $signers;
    }

    /**
     * Which of a person's signatures of one agreement count toward their being current at a moment, by
     * the rule {@see isCurrent()} keeps: not voided, of a version that still counts, not expired, and given
     * as the part their age at the moment takes.
     *
     * @param  \DateTimeImmutable  $at  The moment.
     * @return array<int, true> By the signatures' row keys; one that does not count is left out.
     */
    public function countingOf(Person $person, Document $agreement, \DateTimeImmutable $at): array
    {
        $age = $this->minors->getAgeOnRecord($person);

        return $this->countingKeys($age, $agreement, $this->signaturesOf($person, [$agreement], $at), $at);
    }

    /**
     * Whether the person each of some signatures is for was current in its agreement at the moment it was
     * signed, by the signatures they had given by then, that one among them, judged as {@see isCurrent()}
     * judges them at that moment: signing once makes an adult current, and a person under 18 is current
     * with the second of their two parts. Read in a fixed number of statements, whatever the number of
     * signatures, people and agreements.
     *
     * @param  list<AgreementSignature>  $signatures  The signatures.
     * @return array<int, bool> By the signatures' row keys.
     *
     * @throws \LogicException When a signature's version names no agreement on file.
     */
    public function currentWhenSigned(array $signatures): array
    {
        if ($signatures === []) {
            return [];
        }
        $agreementOf = [];
        foreach (DocumentVersion::query()->whereKey(array_values(array_unique(array_map(static fn (AgreementSignature $signature): int => $signature->document_version_id, $signatures))))->get(['id', 'document_id']) as $version) {
            $agreementOf[$version->id] = $version->document_id;
        }
        /** @var array<int, Document> $agreements */
        $agreements = Document::query()->whereKey(array_values(array_unique($agreementOf)))->get()->keyBy('id')->all();
        /** @var list<Person> $people */
        $people = array_values(Person::query()->whereKey(array_values(array_unique(array_map(static fn (AgreementSignature $signature): int => $signature->person_id, $signatures))))->get()->all());
        $latest = max(array_map(static fn (AgreementSignature $signature): \DateTimeImmutable => $signature->signed_at, $signatures));
        $of = array_values($agreements);
        if ($of === []) {
            throw new \LogicException('A signature is of a version of an agreement on file.');
        }
        $each = $this->signaturesOfAll($people, $of, $latest);
        $current = [];
        foreach ($signatures as $signature) {
            ['age' => $age, 'signatures' => $given] = $each[$signature->person_id];
            $current[$signature->id] = $this->judgedWhenSigned($age, $agreements[$agreementOf[$signature->document_version_id]], $given, $signature);
        }

        return $current;
    }

    /**
     * Whether a person is current in each of some agreements at a moment, as {@see currentIn()} answers
     * it, and whether they were current when each of some of their signatures of them was given, as
     * {@see currentWhenSigned()} answers it, from the one reading of their signatures up to the moment.
     *
     * @param  \DateTimeImmutable  $at  The moment.
     * @param  list<AgreementSignature>  $given  Some of their signatures of the agreements, given by the moment.
     * @param  list<Document>  $agreements  The agreements.
     * @return array{current: array<int, bool>, whenSigned: array<int, bool>} By the agreements' row keys, and by the signatures' row keys; a signature voided or not of the agreements is not current.
     */
    public function currentNowAndWhenSigned(Person $person, array $agreements, \DateTimeImmutable $at, array $given): array
    {
        $signatures = $this->signaturesOf($person, $agreements, $at);
        $age = $this->minors->getAgeOnRecord($person);
        $byKey = [];
        foreach ($agreements as $agreement) {
            $byKey[$agreement->id] = $agreement;
        }
        $whenSigned = [];
        foreach ($given as $signature) {
            $whenSigned[$signature->id] = false;
            foreach ($signatures['byAgreement'] as $agreementKey => $theirs) {
                foreach ($theirs as $counted) {
                    if ($counted->id === $signature->id) {
                        $whenSigned[$signature->id] = $this->judgedWhenSigned($age, $byKey[$agreementKey], $signatures, $counted);
                    }
                }
            }
        }

        return ['current' => $this->judged($age, $agreements, $signatures, $at), 'whenSigned' => $whenSigned];
    }

    /**
     * Who of some people is asked to sign an agreement again by a day still to come, at a moment
     * (AGR-3): each who is current in it then, as {@see isCurrentByPerson()} judges them, and has a day to
     * sign again by, as {@see statesOf()} answers it: being current, it is after the moment's day, in the
     * organization's days. A person under 18 is asked as anyone else is, by the earlier day of their own
     * part and their guardian's (AGR-8). Each asked is given the day and the number of the version that
     * holds it, whether they are under 18 then, and who of them still signs again: for a person under 18
     * each part that has a day to sign again by, the person's own and the guardian's, so a part signed of
     * the new version already is not asked again; for anyone else the person alone. A person not asked
     * is left out, and so is one the agreement is not asked of at all ({@see AskedAgreements}). The versions are
     * read in one statement and the signatures of them all in one more.
     *
     * @param  \DateTimeImmutable  $at  The moment.
     * @param  ?AgreementReaders  $readers  Whom it is asked of, read once for a run over many batches; null to read it here.
     * @param  list<Person>  $people  The people.
     * @return array<int, array{signAgainBy: string, versionNumber: int, under18: bool, toSignAgain: non-empty-list<AgreementSigner>}> By the people's row keys.
     */
    public function askedToSignAgain(array $people, Document $agreement, \DateTimeImmutable $at, ?AgreementReaders $readers = null): array
    {
        $people = $this->askedAmong($people, $agreement, $readers);
        $asked = [];
        foreach ($this->signaturesOfEach($people, $agreement, $at) as $personId => ['age' => $age, 'signatures' => $theirs]) {
            $again = $this->againOf($age, $theirs['byAgreement'][$agreement->id], $theirs['numbers'], $theirs['againBy'][$agreement->id] ?? [], $at);
            if ($again === null || ! $this->judged($age, [$agreement], $theirs, $at)[$agreement->id]) {
                continue;
            }
            $under18 = $this->isMinor($age, $at);
            $toSignAgain = [AgreementSigner::Person];
            if ($under18) {
                $signed = $theirs['byAgreement'][$agreement->id];
                $toSignAgain = array_values(array_filter(AgreementSigner::cases(), static fn (AgreementSigner $part): bool => self::dayToSignAgain(array_values(array_filter($signed, static fn (AgreementSignature $signature): bool => $signature->signer() === $part)), $theirs['numbers'], $theirs['againBy'][$agreement->id] ?? []) !== null));
            }
            if ($toSignAgain === []) {
                continue;
            }
            $asked[$personId] = ['signAgainBy' => $again['day'], 'versionNumber' => $again['number'], 'under18' => $under18, 'toSignAgain' => $toSignAgain];
        }

        return $asked;
    }

    /**
     * Who of some people stops being current in an agreement by a day because a signature expires, at a
     * moment (AGR-10): each who is current in it then, as {@see isCurrentByPerson()} judges them, and is no
     * longer current from a day after the moment's and on or before the last day, in the organization's
     * days, because a signature that counts for them reaches the end of the agreement's lifetime. For an
     * agreement whose signatures never expire it answers nobody. Each is given that day, the first on which
     * they are not current, the number of the version current now, whether they are under 18 then,
     * and the parts whose counting signature expires by the last day: for anyone not under 18 the person
     * alone; for a person under 18 their own part, a parent or guardian's, or both (AGR-8). A person is left
     * out where something else ends their being current on or before that day: a day to sign again by
     * (AGR-3), or turning 18 (AGE-7), and so is one the agreement is not asked of ({@see AskedAgreements}).
     * Nothing is stored. The versions are read in one statement and the signatures of them all in one more.
     *
     * @param  \DateTimeImmutable  $at  The moment.
     * @param  string  $lastDay  The last day looked at, `Y-m-d`, in the organization's days.
     * @param  ?AgreementReaders  $readers  Whom it is asked of, read once for a run over many batches; null to read it here.
     * @param  list<Person>  $people  The people.
     * @return array<int, array{expiresOn: string, versionNumber: int, under18: bool, toSign: non-empty-list<AgreementSigner>}> By the people's row keys.
     */
    public function expiringOfEach(array $people, Document $agreement, \DateTimeImmutable $at, string $lastDay, ?AgreementReaders $readers = null): array
    {
        $lifetime = $agreement->signing_lifetime_days;
        if ($lifetime === null) {
            return [];
        }
        $today = $this->days->dayOf($at);
        $people = $this->askedAmong($people, $agreement, $readers);
        $expiring = [];
        foreach ($this->signaturesOfEach($people, $agreement, $at) as $personId => ['age' => $age, 'signatures' => $theirs]) {
            if (! $this->judged($age, [$agreement], $theirs, $at)[$agreement->id]) {
                continue;
            }
            $under18 = $this->isMinor($age, $at);
            // The moment each part stops counting: the latest end among its signatures that count now.
            $expiry = [];
            foreach ($this->counting($age, $agreement, $theirs, $at, $under18) as $signature) {
                $end = $signature->signed_at->addDays($lifetime)->toDateTimeImmutable();
                $part = $signature->signer()->value;
                if (! isset($expiry[$part]) || $end > $expiry[$part]) {
                    $expiry[$part] = $end;
                }
            }
            if ($expiry === []) {
                continue;
            }
            $expiresOn = $this->days->dayOf(min($expiry));
            if ($expiresOn <= $today || $expiresOn > $lastDay) {
                continue;
            }
            $again = $this->againOf($age, $theirs['byAgreement'][$agreement->id], $theirs['numbers'], $theirs['againBy'][$agreement->id] ?? [], $at);
            if ($again !== null && $again['day'] <= $expiresOn) {
                continue;
            }
            if ($under18 && ! $this->isMinor($age, $this->days->startOf($expiresOn))) {
                continue;
            }
            $toSign = array_values(array_filter($this->signersOf($age, $at), fn (AgreementSigner $part): bool => isset($expiry[$part->value]) && $this->days->dayOf($expiry[$part->value]) <= $lastDay));
            if ($toSign === [] || $theirs['numbers'] === []) {
                continue;
            }
            $expiring[$personId] = ['expiresOn' => $expiresOn, 'versionNumber' => max($theirs['numbers']), 'under18' => $under18, 'toSign' => $toSign];
        }

        return $expiring;
    }

    /**
     * Record a signature, inside the caller's transaction: now, or at the moment it was signed where it
     * carries one, held to the version current at that moment. One signed on paper is held to no version:
     * an admin records it against the version on the paper, whichever that is (AGR-7). Nor is one an import
     * brings, which names the version its source's day was in force on (MIG-2).
     *
     * @param  RecordSignatureRequest  $signature  What is signed, for whom and by whom.
     * @return AgreementSignature|Refusal A refusal: `unknownReference` naming `documentId` for a document
     *                                    that, under the lock, need not be signed or is retired;
     *                                    `versionNotCurrent` naming `versionNumber`;
     *                                    `audienceExcludes` naming the set for a person the agreement is not
     *                                    for, the child where a guardian signs, since an agreement is signed by
     *                                    whoever may read it;
     *                                    `guardianNeeded` for a guardian not on record for a person under
     *                                    18, or a parent or guardian's signature for a person who is not.
     *
     * @throws \LogicException When no transaction is open.
     * @throws RecordGone When the person or the guardian was merged into another record.
     */
    #[\Override]
    public function recordSignature(RecordSignatureRequest $signature): AgreementSignature|Refusal
    {
        if ($this->connections->connection()->transactionLevel() === 0) {
            throw new \LogicException('A signature is recorded inside the transaction of the change it belongs to.');
        }
        $this->standing->hold($signature->person, ...($signature->guardian === null ? [] : [$signature->guardian]));
        $agreement = $this->repository->lockToSign($this->repository->agreementOf($signature->version));
        if (! $agreement->mustBeSigned() || $agreement->retired_at !== null) {
            // Signing was cleared, or the document retired, while the signer waited on the lock.
            return new Refusal(RefusalCode::UnknownReference, 'There is no agreement with that id.', 'The document is no longer one that must be signed, or it is retired.', ['documentId' => 'No agreement has this id.']);
        }
        $current = match (true) {
            // The paper, or the source an import read, is the evidence of what was signed, so either is held to no version (AGR-7, MIG-2).
            $signature->place === AgreementSigningPlace::Paper, $signature->place === AgreementSigningPlace::Imported => $signature->version,
            $signature->signedAt === null => $this->repository->currentVersions([$agreement])[$agreement->id],
            default => $this->currentAt($signature->version, $signature->signedAt),
        };
        if ($current->id !== $signature->version->id) {
            return new Refusal(
                RefusalCode::VersionNotCurrent,
                'A newer version of this agreement has been published. Read and sign that one.',
                "Version {$signature->version->number} of {$agreement->public_id} is not the current one; version {$current->number} is.",
                ['versionNumber' => "Version {$current->number} is the current one."],
            );
        }
        $now = $signature->signedAt ?? $this->days->now();
        $audience = $agreement->audience();
        // Signing follows reading (CNT-7): the person it is for is in the set the agreement is for, read as the
        // set's own rule reads it for a document, since the caller here may be a key, a tablet or nobody.
        if ($audience !== null && ! $this->sets->containsForDocument($audience, $signature->person, $agreement, $now)) {
            return new Refusal(
                RefusalCode::AudienceExcludes,
                'This agreement is not for this person, so it can\'t be signed for them.',
                "The agreement is for the set {$audience->key->value}, and the person the signature is for is not in it.",
                audience: $audience,
            );
        }
        $refusal = $signature->guardianNotOnRecord ? $this->notOnRecordRefusal($signature, $now) : $this->signerRefusal($signature, $now);
        if ($refusal !== null) {
            return $refusal;
        }
        $record = new AgreementSignature([
            'document_version_id' => $signature->version->id,
            'person_id' => $signature->person->id,
            'guardian_person_id' => $signature->guardian?->id,
            'place' => $signature->place,
            'name_as_signed' => $signature->nameAsSigned,
            'signed_at' => $now,
            // Written only where a request is named, so a signature given any other way is kept as before.
            ...($signature->signatureRequestKey === null ? [] : ['signature_request_id' => $signature->signatureRequestKey]),
            // Copied once, from records the server holds, and never worked out again (AGR-2).
            'credential_type' => $signature->credentialType,
            'pointed_by_person_id' => $signature->pointedByPersonKey,
            // While the column's migration is pending, a signature is kept without it, and none is so marked.
            ...($this->notOnRecord->isThere() ? ['signed_by_guardian_not_on_record' => $signature->guardianNotOnRecord] : []),
        ]);
        $record->save();
        $this->hooks->announce(HookName::AgreementSigned, [
            'signatureId' => $record->public_id,
            'personId' => $signature->person->public_id,
            'documentId' => $agreement->public_id,
            'versionNumber' => $signature->version->number,
            'guardianPersonId' => $signature->guardian?->public_id,
        ]);

        return $record;
    }

    /**
     * The refusal of a signature that would change nothing (AGR-8): a second signature of the same part,
     * the person's own or a guardian's, of the same version, where one of that part and version counts
     * now, as {@see stillToSignOf()} counts it, and the agreement's signatures never expire. Every other
     * signature is taken as before: one of a newer version, signed ahead of a day to sign again (AGR-3),
     * and a renewal of an agreement whose signatures expire, whenever it is made.
     *
     * @param  RecordSignatureRequest  $signature  What is to be signed, now.
     * @return ?Refusal A refusal with code `alreadySigned`, naming who signed the part only where the
     *                  caller may know it: the person, for their own part, or the guardian who is signing,
     *                  where they signed it themselves; otherwise a parent or guardian. Null where the
     *                  signature is taken.
     */
    public function alreadySigned(RecordSignatureRequest $signature): ?Refusal
    {
        $agreement = $this->repository->agreementOf($signature->version);
        if ($agreement->signing_lifetime_days !== null) {
            return null;
        }
        $now = $this->days->now();
        $part = $signature->guardian !== null || $signature->guardianNotOnRecord ? AgreementSigner::Guardian : AgreementSigner::Person;
        $signatures = $this->signaturesOf($signature->person, [$agreement], $now);
        $age = $this->minors->getAgeOnRecord($signature->person);
        foreach ($this->counting($age, $agreement, $signatures, $now, $this->isMinor($age, $now)) as $counted) {
            if ($counted->signer() !== $part || $counted->document_version_id !== $signature->version->id) {
                continue;
            }
            $name = match (true) {
                $part === AgreementSigner::Person => $signature->person->display_name,
                $signature->guardian !== null && $counted->guardian_person_id === $signature->guardian->id => $signature->guardian->display_name,
                default => 'A parent or guardian',
            };

            return new Refusal(RefusalCode::AlreadySigned, "{$name} has signed this already.", "A signature of the {$part->value}'s part of this version counts already, and the agreement's signatures never expire.");
        }

        return null;
    }

    /**
     * Where a person stands in each of some agreements at a moment: its current version, whether it is asked of
     * them (AGR-4), whether they are current, who still signs it for them, empty for one not asked, the day by
     * which they must sign again, and their signatures, the newest first, a voided one among them, marked as not
     * counted.
     *
     * @param  \DateTimeImmutable  $at  The moment.
     * @param  ?list<int>  $asked  The row keys of the agreements asked of the person, where the caller read them already
     *                             ({@see AskedAgreements::inUseAskedOf()}); null to read them here.
     * @param  list<Document>  $agreements  The agreements.
     * @return list<PersonAgreementState> In the agreements' order.
     */
    public function statesOf(Person $person, array $agreements, \DateTimeImmutable $at, ?array $asked = null): array
    {
        $asked = array_flip($asked ?? array_map(static fn (Document $agreement): int => $agreement->id, $this->asked->of($person, array_values(array_filter($agreements, static fn (Document $agreement): bool => $agreement->retired_at === null)), $at)));
        $current = $this->repository->currentVersions($agreements);
        $signatures = $this->signaturesOf($person, $agreements, $at);
        $voided = $signatures['voided'];
        $age = $this->minors->getAgeOnRecord($person);
        $stillToSign = $this->stillToSignOf($age, $agreements, $signatures, $at);
        $signers = $this->signersOf($age, $at);
        $states = [];
        foreach ($agreements as $agreement) {
            $theirs = [...($signatures['byAgreement'][$agreement->id] ?? []), ...($voided[$agreement->id] ?? [])];
            usort($theirs, static fn (AgreementSignature $one, AgreementSignature $other): int => [$other->signed_at, $other->id] <=> [$one->signed_at, $one->id]);
            $voidedKeys = array_fill_keys(array_map(static fn (AgreementSignature $signature): int => $signature->id, $voided[$agreement->id] ?? []), true);
            $signAgainBy = $this->againOf($age, $signatures['byAgreement'][$agreement->id] ?? [], $signatures['numbers'], $signatures['againBy'][$agreement->id] ?? [], $at)['day'] ?? null;
            $isAsked = isset($asked[$agreement->id]);
            $states[] = new PersonAgreementState($agreement, $current[$agreement->id], $stillToSign[$agreement->id] === [], $theirs, $signatures['numbers'], $signers, $this->countingKeys($age, $agreement, $signatures, $at), $voidedKeys, $signAgainBy, $isAsked ? $stillToSign[$agreement->id] : [], $isAsked);
        }

        return $states;
    }

    /**
     * Of some people, those an agreement is asked of, as {@see AskedAgreements::readersOf()} reads it: everyone for
     * an agreement for everyone, with nothing read, and by the readers a run read once where it gives them.
     *
     * @param  ?AgreementReaders  $readers  Whom it is asked of, read once for a run; null to read it here.
     * @param  list<Person>  $people  The people.
     * @return list<Person> In their order.
     */
    private function askedAmong(array $people, Document $agreement, ?AgreementReaders $readers): array
    {
        if ($people === [] || $agreement->audience() === null) {
            return $people;
        }

        return ($readers ?? $this->asked->readersOf([$agreement]))->among($people, $agreement);
    }

    /**
     * Whether a person is current in each of some agreements at a moment.
     *
     * @param  \DateTimeImmutable  $at  The moment.
     * @param  list<Document>  $agreements  The agreements.
     * @return array<int, bool> By the agreements' row keys.
     */
    public function currentIn(Person $person, array $agreements, \DateTimeImmutable $at): array
    {
        return $this->judged($this->minors->getAgeOnRecord($person), $agreements, $this->signaturesOf($person, $agreements, $at), $at);
    }

    /**
     * Each person some signatures name, the people they are for, the guardians who signed and who had
     * pointed a check-in tablet, read at once with their public ids and display names.
     *
     * @param  list<AgreementSignature>  $signatures  The signatures.
     * @return array<int, Person> By the people's row keys.
     */
    public function peopleNamedBy(array $signatures): array
    {
        $keys = [];
        foreach ($signatures as $signature) {
            $keys[$signature->person_id] = true;
            if ($signature->guardian_person_id !== null) {
                $keys[$signature->guardian_person_id] = true;
            }
            if ($signature->pointed_by_person_id !== null) {
                $keys[$signature->pointed_by_person_id] = true;
            }
        }
        if ($keys === []) {
            return [];
        }
        $people = [];
        foreach (Person::query()->whereKey(array_keys($keys))->get(['id', 'public_id', 'display_name']) as $person) {
            $people[$person->id] = $person;
        }

        return $people;
    }

    /**
     * Whether a person is current in each agreement, from their signatures of it: current where no part
     * is still to sign, as {@see stillToSignOf()} reads it.
     *
     * @param  AgeOnRecord  $age  The person, with what is on record of their age.
     * @param  array{byAgreement: array<int, list<AgreementSignature>>, numbers: array<int, int>, voided: array<int, list<AgreementSignature>>, againBy: array<int, array<int, string>>}  $signatures  Their signatures up to the moment; the voided ones are not judged.
     * @param  \DateTimeImmutable  $at  The moment.
     * @param  list<Document>  $agreements  The agreements.
     * @return array<int, bool> By the agreements' row keys.
     */
    private function judged(AgeOnRecord $age, array $agreements, array $signatures, \DateTimeImmutable $at): array
    {
        return array_map(static fn (array $missing): bool => $missing === [], $this->stillToSignOf($age, $agreements, $signatures, $at));
    }

    /**
     * Who still signs each agreement for a person at a moment, from their signatures of it (AGR-3, AGR-8,
     * AGE-7). A signature counts that has not expired, where the agreement's signatures expire, and that
     * is of a version no version numbered above it has required everyone to sign again by the moment's
     * day, in the organization's days, or an earlier one. A person known to be under 18 then needs two
     * that count, in any order and of any versions: a guardian's, on record or not, and their own, given
     * while they were under 18. Anyone else needs one of their own, given where they were not under 18 on
     * the day they gave it, by what is on record of their age now, so a child who signed before their date
     * of birth was known is never made current by it alone, and nothing a guardian gave counts for them.
     * Under 18 is asked of {@see Minors}, the one place it is decided.
     *
     * @param  AgeOnRecord  $age  The person, with what is on record of their age.
     * @param  array{byAgreement: array<int, list<AgreementSignature>>, numbers: array<int, int>, voided: array<int, list<AgreementSignature>>, againBy: array<int, array<int, string>>}  $signatures  Their signatures up to the moment; the voided ones are not judged.
     * @param  \DateTimeImmutable  $at  The moment.
     * @param  list<Document>  $agreements  The agreements.
     * @return array<int, list<AgreementSigner>> By the agreements' row keys: the person first, then the guardian; empty where they are current.
     */
    private function stillToSignOf(AgeOnRecord $age, array $agreements, array $signatures, \DateTimeImmutable $at): array
    {
        $minor = $this->isMinor($age, $at);
        $needed = $this->signersOf($age, $at);
        $missing = [];
        foreach ($agreements as $agreement) {
            $counted = [];
            foreach ($this->counting($age, $agreement, $signatures, $at, $minor) as $signature) {
                $counted[$signature->signer()->value] = true;
            }
            $missing[$agreement->id] = array_values(array_filter($needed, static fn (AgreementSigner $signer): bool => ! isset($counted[$signer->value])));
        }

        return $missing;
    }

    /**
     * The parts an agreement takes for a person at a moment: `person` alone for an adult, and `person` then
     * `guardian` for a person known to be under 18.
     *
     * @param  AgeOnRecord  $age  The person, with what is on record of their age.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return list<AgreementSigner>
     */
    private function signersOf(AgeOnRecord $age, \DateTimeImmutable $at): array
    {
        return $this->isMinor($age, $at) ? [AgreementSigner::Person, AgreementSigner::Guardian] : [AgreementSigner::Person];
    }

    /**
     * The row keys of a person's signatures of an agreement that count at a moment, as {@see counting()}
     * finds them.
     *
     * @param  AgeOnRecord  $age  The person, with what is on record of their age.
     * @param  array{byAgreement: array<int, list<AgreementSignature>>, numbers: array<int, int>, voided: array<int, list<AgreementSignature>>, againBy: array<int, array<int, string>>}  $signatures  Their signatures up to the moment; the voided ones are not judged.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return array<int, true>
     */
    private function countingKeys(AgeOnRecord $age, Document $agreement, array $signatures, \DateTimeImmutable $at): array
    {
        $keys = [];
        foreach ($this->counting($age, $agreement, $signatures, $at, $this->isMinor($age, $at)) as $signature) {
            $keys[$signature->id] = true;
        }

        return $keys;
    }

    /**
     * A person's signatures of an agreement that count at a moment, each for the part it gives, as
     * {@see stillToSignOf()} counts them.
     *
     * @param  AgeOnRecord  $age  The person, with what is on record of their age.
     * @param  array{byAgreement: array<int, list<AgreementSignature>>, numbers: array<int, int>, voided: array<int, list<AgreementSignature>>, againBy: array<int, array<int, string>>}  $signatures  Their signatures up to the moment.
     * @param  \DateTimeImmutable  $at  The moment.
     * @param  bool  $minor  Whether the person is known to be under 18 at the moment.
     * @return list<AgreementSignature>
     */
    private function counting(AgeOnRecord $age, Document $agreement, array $signatures, \DateTimeImmutable $at, bool $minor): array
    {
        $today = $this->days->dayOf($at);
        $lowest = 1;
        foreach ($signatures['againBy'][$agreement->id] ?? [] as $number => $day) {
            if ($day <= $today && $number > $lowest) {
                $lowest = $number;
            }
        }
        $lifetime = $agreement->signing_lifetime_days;
        $counting = [];
        foreach ($signatures['byAgreement'][$agreement->id] ?? [] as $signature) {
            $inTime = $lifetime === null || $signature->signed_at->addDays($lifetime) > $at;
            $recentEnough = ($signatures['numbers'][$signature->document_version_id] ?? 0) >= $lowest;
            $byGuardian = $signature->signer() === AgreementSigner::Guardian;
            $counts = $minor ? ($byGuardian || ! $this->signedAsAdult($age, $signature)) : (! $byGuardian && $this->signedAsAdult($age, $signature));
            if ($inTime && $recentEnough && $counts) {
                $counting[] = $signature;
            }
        }

        return $counting;
    }

    /**
     * Whether a person was current in an agreement at the moment one of their signatures of it was given,
     * by those of their signatures given by then.
     *
     * @param  AgeOnRecord  $age  The person, with what is on record of their age.
     * @param  Document  $agreement  The agreement the signature is of.
     * @param  array{byAgreement: array<int, list<AgreementSignature>>, numbers: array<int, int>, voided: array<int, list<AgreementSignature>>, againBy: array<int, array<int, string>>}  $signatures  Their signatures up to that moment or later; the later ones are left out.
     */
    private function judgedWhenSigned(AgeOnRecord $age, Document $agreement, array $signatures, AgreementSignature $signature): bool
    {
        $signatures['byAgreement'][$agreement->id] = array_values(array_filter($signatures['byAgreement'][$agreement->id] ?? [], static fn (AgreementSignature $earlier): bool => $earlier->signed_at <= $signature->signed_at));

        return $this->judged($age, [$agreement], $signatures, $signature->signed_at)[$agreement->id];
    }

    /**
     * Whether a person is known to be under 18 at a moment, as {@see Minors} decides it: by the date of
     * birth, else by the age saved on them; with neither, nothing says they are.
     *
     * @param  AgeOnRecord  $age  The person, with what is on record of their age.
     * @param  \DateTimeImmutable  $at  The moment.
     */
    private function isMinor(AgeOnRecord $age, \DateTimeImmutable $at): bool
    {
        return $this->minors->isUnder18OnDate($age, $at);
    }

    /**
     * Each of some people's signatures of one agreement up to a moment, the voided ones left out, as
     * {@see judged()} takes them, as {@see signaturesOfAll()} reads them.
     *
     * @param  \DateTimeImmutable  $at  The moment.
     * @param  list<Person>  $people  The people.
     * @return array<int, array{age: AgeOnRecord, signatures: array{byAgreement: array<int, list<AgreementSignature>>, numbers: array<int, int>, voided: array<int, list<AgreementSignature>>, againBy: array<int, array<int, string>>}}> By the people's row keys.
     */
    private function signaturesOfEach(array $people, Document $agreement, \DateTimeImmutable $at): array
    {
        if ($people === []) {
            return [];
        }
        $each = $this->signaturesOfAll($people, [$agreement], $at);
        foreach ($each as $personId => $theirs) {
            $each[$personId]['signatures']['byAgreement'][$agreement->id] ??= [];
        }

        return $each;
    }

    /**
     * Each of some people's signatures of some agreements up to a moment, the voided ones left out, as
     * {@see judged()} takes them, with what is on record of each one's age: the agreements' versions read
     * in one statement, their signatures of them in one more for them all, and their ages in at most one.
     *
     * @param  \DateTimeImmutable  $at  The moment.
     * @param  list<Person>  $people  The people.
     * @param  non-empty-list<Document>  $agreements  The agreements.
     * @return array<int, array{age: AgeOnRecord, signatures: array{byAgreement: array<int, list<AgreementSignature>>, numbers: array<int, int>, voided: array<int, list<AgreementSignature>>, againBy: array<int, array<int, string>>}}> By the people's row keys.
     */
    private function signaturesOfAll(array $people, array $agreements, \DateTimeImmutable $at): array
    {
        ['agreementOf' => $agreementOf, 'numbers' => $numbers, 'againBy' => $againBy] = $this->versionsOf($agreements);
        $byPerson = [];
        if ($agreementOf !== [] && $people !== []) {
            $found = AgreementSignature::query()->whereIn('person_id', array_map(static fn (Person $person): int => $person->id, $people))->whereIn('document_version_id', array_keys($agreementOf))
                ->where('signed_at', '<=', $at->format(self::MOMENT_FORMAT))->withExists('void')->orderBy('signed_at')->orderBy('id')->get()->all();
            foreach ($found as $signature) {
                if ($signature->getAttribute('void_exists') !== true) {
                    $byPerson[$signature->person_id][$agreementOf[$signature->document_version_id]][] = $signature;
                }
            }
        }
        $ages = $this->minors->getAgesOnRecordByPerson($people);
        $each = [];
        foreach ($people as $person) {
            $each[$person->id] = ['age' => $ages[$person->id], 'signatures' => ['byAgreement' => $byPerson[$person->id] ?? [], 'numbers' => $numbers, 'voided' => [], 'againBy' => $againBy]];
        }

        return $each;
    }

    /**
     * Whether a person who signed for themselves was not under 18 that day, by what is on record of their
     * age now; with nothing on record, nothing says they were.
     *
     * @param  AgeOnRecord  $age  The person, with what is on record of their age.
     * @param  AgreementSignature  $signature  Their own signature.
     */
    private function signedAsAdult(AgeOnRecord $age, AgreementSignature $signature): bool
    {
        return ! $this->isMinor($age, $signature->signed_at->toDateTimeImmutable());
    }

    /**
     * A person's signatures of some agreements made up to a moment, the oldest first, with the number of
     * each version and the days to sign again by, leaving out every one a merge voided, which are given
     * apart, read in the same statement.
     *
     * @param  \DateTimeImmutable  $at  The moment.
     * @param  list<Document>  $agreements  The agreements.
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
            $query = AgreementSignature::query()->where('person_id', $person->id)->whereIn('document_version_id', array_keys($agreementOf))
                ->where('signed_at', '<=', $at->format(self::MOMENT_FORMAT));
            $found = $query->withExists('void')->orderBy('signed_at')->orderBy('id')->get()->all();
        }
        foreach ($found as $signature) {
            if ($signature->getAttribute('void_exists') === true) {
                $voided[$agreementOf[$signature->document_version_id]][] = $signature;
            } else {
                $byAgreement[$agreementOf[$signature->document_version_id]][] = $signature;
            }
        }

        return ['byAgreement' => $byAgreement, 'numbers' => $numbers, 'voided' => $voided, 'againBy' => $againBy];
    }

    /**
     * The versions of some agreements, read in one statement without their text: the agreement and the
     * number of each, and the day to sign again by of each that keeps one.
     *
     * @param  non-empty-list<Document>  $agreements  The agreements.
     * @return array{agreementOf: array<int, int>, numbers: array<int, int>, againBy: array<int, array<int, string>>} The agreements' and the numbers by the versions' row keys, and the days by the agreements' row keys and the versions' numbers.
     */
    private function versionsOf(array $agreements): array
    {
        $versions = DocumentVersion::query()->whereIn('document_id', array_map(static fn (Document $agreement): int => $agreement->id, $agreements))->get(['id', 'document_id', 'number', 'sign_again_by']);
        $agreementOf = [];
        $numbers = [];
        $againBy = [];
        foreach ($versions as $version) {
            $agreementOf[$version->id] = $version->document_id;
            $numbers[$version->id] = $version->number;
            $day = $version->getAttribute('sign_again_by');
            if (is_string($day)) {
                $againBy[$version->document_id][$version->number] = $day;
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
     * @param  AgeOnRecord  $age  The person, with what is on record of their age.
     * @param  list<AgreementSignature>  $signed  Their signatures of it that are not voided.
     * @param  array<int, int>  $numbers  The versions' numbers by their row keys.
     * @param  array<int, string>  $againBy  Its days to sign again by, by the versions' numbers.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return ?array{day: string, number: int}
     */
    private function againOf(AgeOnRecord $age, array $signed, array $numbers, array $againBy, \DateTimeImmutable $at): ?array
    {
        if (! $this->isMinor($age, $at)) {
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
        $highest = max(array_map(static fn (AgreementSignature $signature): int => $numbers[$signature->document_version_id] ?? 0, $signed));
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
     * @param  DocumentVersion  $version  A version of the agreement.
     * @param  \DateTimeImmutable  $at  The moment.
     */
    private function currentAt(DocumentVersion $version, \DateTimeImmutable $at): DocumentVersion
    {
        $newer = DocumentVersion::query()->where('document_id', $version->document_id)->where('number', '>', $version->number)
            ->where('created_at', '<=', $at->format(self::MOMENT_FORMAT))->orderByDesc('number')->first();

        return $newer ?? $version;
    }

    /**
     * Why a signature by a parent or guardian not on record may not be recorded, if it may not: it is taken
     * only for a person under 18, naming no guardian, once the column that keeps it is there: through a
     * signature request, at a session's check-in, a check-in tablet included, or at onboarding, or on paper, where an admin records the
     * name written there (AGR-6, AGR-7, AGR-8, MEM-22). Every other way of signing refuses it as a person
     * under 18 signing without a guardian on record is refused.
     *
     * @param  RecordSignatureRequest  $signature  The signature, marked as by a guardian not on record.
     * @param  \DateTimeImmutable  $now  The moment of signing.
     */
    private function notOnRecordRefusal(RecordSignatureRequest $signature, \DateTimeImmutable $now): ?Refusal
    {
        $taken = $this->isMinor($this->minors->getAgeOnRecord($signature->person), $now)
            && $signature->guardian === null
            && ((in_array($signature->place, [AgreementSigningPlace::CheckIn, AgreementSigningPlace::CheckInTablet, AgreementSigningPlace::Onboarding], true) && $signature->signatureRequestKey !== null) || $signature->place === AgreementSigningPlace::Paper)
            && $this->notOnRecord->isThere();

        return $taken ? null : new Refusal(
            RefusalCode::GuardianNeeded,
            'Only a guardian on record signs for a person under 18.',
            'A signature by a guardian not on record is taken only for a person under 18, through a signature request at a class\'s check-in or at onboarding, or on paper.',
        );
    }

    /**
     * Why the signer may not sign this, if they may not: a person signs their own part at any age, on
     * paper too (AGR-7); and a guardian signs only for a person under 18 they are on record for.
     *
     * @param  \DateTimeImmutable  $now  The moment of signing.
     */
    private function signerRefusal(RecordSignatureRequest $signature, \DateTimeImmutable $now): ?Refusal
    {
        $under18 = $this->isMinor($this->minors->getAgeOnRecord($signature->person), $now);
        $guardian = $signature->guardian;
        if ($guardian === null) {
            return null;
        }
        if ($under18) {
            foreach ($this->guardianships->getGuardians($signature->person) as $onRecord) {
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
