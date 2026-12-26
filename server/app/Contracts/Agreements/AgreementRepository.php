<?php

declare(strict_types=1);

namespace App\Contracts\Agreements;

use App\Models\Agreements\AgreementSignature;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentVersion;
use App\Models\People\Person;
use App\Support\Agreements\RecordSignatureRequest;
use App\Support\Audit\RecordGone;
use App\Support\Refusal;

/**
 * What other parts ask of agreements (AGR-2, AGR-3, AGR-4, AGR-5, AGR-8, MEM-4): what a person
 * still has to sign, whether they are current in an agreement, and recording a signature inside the
 * caller's own transaction, so that joining, the portal and a hand-over record it with the change it
 * belongs to.
 *
 * A person is current in an agreement at a moment when signatures of its versions from then or before
 * still count: each one that has not run out, where the agreement's signatures run out. A person known
 * to be under 18 needs two, in any order: a guardian's, and their own given while under 18, so neither
 * counts from the eighteenth birthday. Anyone else needs one they gave themselves where the date of birth
 * on record does not show them under 18 on the day they gave it (AGR-3, AGR-8, AGE-7). A new version
 * published without a day ends nobody's currency. One published to require everyone to sign again keeps
 * a day: from that day, in the organization's time zone, a signature of an earlier version stops
 * counting, and the person is current again once they sign that version or a later one (AGR-3).
 */
interface AgreementRepository
{
    /**
     * The current version of each agreement that a membership whose cover begins at a moment is held to,
     * and in which a person is not current then, in the agreements' order (MEM-4, MEM-6): what joining asks
     * to be signed. Held to means what the standing condition holds a cover at pending for: an agreement
     * required on the cover's first day, where that day is on or after the day agreements took effect
     * here, so with that setting empty nothing is asked. A person not on file yet has signed nothing.
     *
     * @param  ?Person  $person  The person; null for one not on file yet.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return list<DocumentVersion>
     */
    public function listUnsigned(?Person $person, \DateTimeImmutable $at): array;

    /**
     * Whether a person is current in an agreement at a moment.
     *
     * @param  Person  $person  The person.
     * @param  Document  $agreement  The agreement.
     * @param  \DateTimeImmutable  $at  The moment.
     */
    public function isCurrent(Person $person, Document $agreement, \DateTimeImmutable $at): bool;

    /**
     * Whether each of some people is current in an agreement at a moment, as {@see isCurrent()} answers
     * it for one, in a fixed number of statements however many they are.
     *
     * @param  list<Person>  $people  The people.
     * @param  Document  $agreement  The agreement.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return array<int, bool> By the people's row keys.
     */
    public function isCurrentByPerson(array $people, Document $agreement, \DateTimeImmutable $at): array;

    /**
     * Whether each of some people is current in the agreement asked of them at a moment, as {@see isCurrent()}
     * answers it for one, in a fixed number of statements however many people and agreements there are.
     *
     * @param  array<array-key, array{0: Person, 1: Document}>  $asked  Each person and the agreement asked of them.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return array<array-key, bool> By the keys of what was asked.
     */
    public function isCurrentOfEach(array $asked, \DateTimeImmutable $at): array;

    /**
     * Whether each of some agreements is asked of each of some people (AGR-4): asked while the person may read
     * it as its audience, everyone or the people in its set, the set read as it stands now. What a person owes is
     * what is asked of them and not current. One reading of each agreement's set for the whole batch.
     *
     * @param  list<Person>  $people  The people.
     * @param  list<Document>  $agreements  The agreements.
     * @return array<int, array<int, bool>> By the person's row key, then the agreement's.
     */
    public function listRequired(array $people, array $agreements): array;

    /**
     * Record a signature, now, inside the caller's transaction, and announce `agreement.signed` once it
     * commits. The person and the guardian are held against a merge until the transaction ends, so a
     * signature is never left on a record that was merged away (MEM-14).
     *
     * @param  RecordSignatureRequest  $signature  What is signed, for whom and by whom.
     * @return AgreementSignature|Refusal A refusal: `unknownReference` for a document that, under its lock,
     *                                    is not one to be signed or is retired; `versionNotCurrent` for a version that is not its
     *                                    agreement's current one; `guardianNeeded` for a guardian who is not
     *                                    on record for a person under 18, or a person under 18 recorded on
     *                                    paper with no guardian.
     *
     * @throws \LogicException When no transaction is open.
     * @throws RecordGone When the person or the guardian was merged into another record, which an
     *                    operation answers as not found.
     */
    public function recordSignature(RecordSignatureRequest $signature): AgreementSignature|Refusal;
}
