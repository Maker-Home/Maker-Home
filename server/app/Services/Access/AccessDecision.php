<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Contracts\Access\AccessAgeLines;
use App\Contracts\Access\AccessAgreements;
use App\Contracts\Access\AccessCertifications;
use App\Contracts\Access\AccessDoors;
use App\Contracts\Access\AccessHours;
use App\Contracts\Access\AccessImports;
use App\Contracts\Access\AccessPlans;
use App\Contracts\Access\AccessPresence;
use App\Contracts\Access\AccessRegistrations;
use App\Contracts\Access\AccessRules;
use App\Contracts\Access\AccessUnlocks;
use App\Contracts\Capabilities\AccessRuleRequest;
use App\Contracts\Memberships\MembershipStatuses;
use App\Contracts\People\GuardianshipRepository;
use App\Contracts\People\PersonAges;
use App\Contracts\SettingsReader;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Access\AccessNotice;
use App\Enums\Access\AccessReason;
use App\Enums\Certifications\CertificationState;
use App\Enums\Events\AgeLine;
use App\Enums\Events\RegistrationState;
use App\Enums\Hardware\HardwareLocationType;
use App\Enums\Memberships\MembershipStatus;
use App\Models\Areas\Area;
use App\Models\Certifications\Certification;
use App\Models\People\Person;
use App\Models\Tools\Tool;
use App\Services\Memberships\MembershipDays;
use App\Support\Access\AccessQuestion;
use App\Support\Access\AccessResult;
use App\Support\Access\AccessSettings;
use App\Support\Access\AccessUnlock;
use App\Support\Access\AgeLineInForce;
use App\Support\Access\AreaHoursInForce;
use App\Support\Access\CertificationShortfall;
use App\Support\Access\HandUnlock;
use App\Support\Access\HoursAtMoment;
use App\Support\Access\PlaceCertifications;
use App\Support\Access\PlanGrant;
use App\Support\Access\RegistrationAccess;
use App\Support\Access\RuleVerdict;
use App\Support\Access\UnlockCandidate;
use App\Support\Access\UnlockQuestion;
use App\Support\Areas\AreaChain;
use App\Support\Events\HeldParts;
use App\Support\Events\MeetingSpan;
use App\Support\Hours\WeeklyHours;
use App\Support\Memberships\PersonStatus;

/**
 * The one decider of access (docs/design.md ACC-1, ACC-2, EVT-34, EVT-35, EVT-36, P5): whether a person
 * may come in at a moment, with every reason it finds, in the order of ACC-2's steps. Nothing else
 * decides: not the check that asks it, not the resolver of a credential, not the words a reader shows,
 * not the record of a check. It reads and never writes.
 *
 * It takes these steps of ACC-2 now. Step 1: a credential that resolved to nobody on record is refused as
 * unknown, and one that is the person's and does not work now is refused for its own reason: a badge's
 * code too old or too far ahead, used already, or from a phone whose enrollment was revoked (ACC-5). Step 2: a suspended person is refused. Step 3: a place that is out of service refuses everyone
 * (ACC-12), and nobody passes a mark yet; then a tool that is not free, one with an open session that the
 * scan does not belong to, refuses `inUse` (ACC-9), naming nobody. The steps after it are still taken,
 * for their reasons.
 *
 * Step 4, a reason to be there. For a class pass it reads that pass's registration and nothing else of the
 * person, so a fixed code never carries a membership's access (D303), through {@see AccessRegistrations},
 * which the registrations part implements. In this order: the registration is confirmed and not
 * canceled, and its class is not canceled, else `registrationCanceled`, saying whether it was the class;
 * it is not refunded, everything paid for it having gone back by a refund or by a void into credit
 * (EVT-35), else `registrationCanceled` saying it was refunded;
 * the tool or the area the reader is located at is on the class's list, exactly, else `passNotValidHere`;
 * the moment is inside the window of one of the class's meetings, from so long before it starts up to,
 * but not including, so long after it ends, else `passNotValidNow`, with when the next window opens or
 * none. A meeting held in areas holds the place for the parts of the rows whose area is in the place's
 * chain, and for the whole meeting where no row does ({@see HeldParts}), so the window is around each such
 * part (EVT-25): a door above every area named keeps the meeting's, an area's door its part's, and a tool or
 * an area inside a named area that area's part's; at an area, the address the confirmation went to is proven, else `addressNotConfirmed` (a tool
 * asks nothing of it); and where the place waits for an instructor, one is there, else
 * `instructorNotPresent`. A tool waits where the class sets it to; an outside door, the way into the
 * outermost area that has a reader (D285), waits where the class sets its outside doors to (D122).
 * Whether an area is an outside door is asked of {@see AccessDoors} here, and only where the class sets
 * its outside doors to wait, so no asker can leave it out. The window that counts for the instructor is
 * that of the meeting or its part that holds the moment, the one that opened first where two do, from its
 * opening up to the moment. An instructor is a person the class names to teach it at the scan (EVT-11). An outside
 * door that waits opens once an instructor was let in inside that window at that area or at an area or a
 * tool inside it; a tool that waits, once an instructor was let in at that tool inside it, a session
 * started or extended there, or once an instructor checked the registration in at a meeting a window of
 * whose spans holds the moment, the check-in made inside the window of that meeting, never of its part
 * (EVT-9): one made before it opened, an early one among them, does not count. Let in is an allowed check made to open, as {@see AccessPresence} answers it
 * from the access record: an ask, a refused check, and one before the window opened never count, and
 * nothing of it is stored (P6). The presence is asked only where the place waits, and in one statement for
 * every registration that waits at the place.
 *
 * For any other credential, step 4 asks the membership first: standing at the moment, worked out by
 * {@see MembershipStatuses::getStatusAt()} alone, where pending and lapsed each refuse with their own
 * reason, and none or an ended membership refuses as no membership. Where it is good or grace, a
 * membership lets the person in only where its plan covers the place at the hour (MEM-3, ACC-16): each
 * membership in good standing or grace that covers the person is read with its plan on the organization's
 * day of the moment, the areas the plan grants and its hours, through {@see AccessPlans}, which the
 * memberships part implements. A plan that grants no area covers every place; otherwise it covers an area
 * it grants, an area inside one, an area above one, which is the way in to it, and a tool whose area chain
 * holds one, and nothing beside a granted area, no tool in no area and no hardware located nowhere, which
 * only a plan of every area covers. One membership's plan must cover both the place and the hour. The hour is inside where, on the organization's wall clock, it is in a period of
 * the plan's hours, or the plan has none, and in a period of every area of the place's chain that has
 * hours, read through {@see AccessHours}, which the areas part implements; at no place no area's hours are
 * asked. A plan that covers the place at an hour inside allows, with no notice through a membership in good
 * standing, which is taken first, and saying the payment is overdue through one in grace (MEM-6, PAY-23).
 * Where none allows, a place no plan covers refuses `planNotValidHere`, and one a plan covers, outside the
 * hours, refuses `outsideHours`, saying when it next opens for the person within 7 days, or that it does
 * not. Where the membership does not allow, it asks for the person's confirmed registrations at the same
 * reader (EVT-36): the same steps as a pass's, the address and the instructor among them, and never a plan
 * or an area's hours, since a class's window is its hours. One that holds allows. Otherwise the reason is
 * `addressNotConfirmed` where a registration stopped at the address, else `instructorNotPresent` where one
 * stopped at the instructor, else the membership's. A suspension is read through the same standing, which answers suspended whatever covers
 * the person, so a suspended person's one reason is the suspension. Confirmed, canceled and the window are read at the moment from the registration's and the class's own
 * moments, and the plans, the areas they grant and the hours as they are set now (P6). The moment may be
 * past or to come, and is answered from what held on its day.
 *
 * Step 5, the agreements the place requires ({@see agreements()}, ACC-30), read through
 * {@see AccessAgreements}: the person is current in every agreement the place's area and each area above it
 * lists, a person under 18 with both signatures each asks (AGR-8), else `agreementMissing`, naming each they
 * are not current in, in the place's order. At hardware placed nowhere and a tool in no area, the place
 * requires what every area at the top that is not retired lists. Where no area lists an agreement, nothing
 * is asked. The ID check is never asked here. It is asked of every credential, a class pass and a
 * registration as of a membership. While the move from the import source is under way (MIG-24), a member
 * not current in them whose record came from the import and who is in good standing is not refused for
 * them before the day the setting {@see AccessSettings::IMPORTED_MEMBERS_AGREEMENTS_ASKED_FROM} names, whatever
 * the credential, and the answer says the agreements were not asked; with no day set, and for anyone else,
 * they are asked as above.
 *
 * Step 6, age ({@see aged()}), at a tool or an area and not at no place: the line in force there for the
 * person's band on the organization's day of the moment, read through {@see AccessAgeLines} with the chain
 * the asker read, the strictest of the place's own and of each area above it. Where every band's line
 * there is alone, nothing is asked. A person with no date of birth is refused `ageLimit`, as registration
 * refuses an unknown age (AGE-1). A line not at all refuses `ageLimit`, naming the age the youngest older
 * band starts at whose line lets it in. A line with a guardian lets the person in where one of their
 * guardians on record ({@see GuardianshipRepository::getGuardians()}) was present at the area the place is (for a
 * tool, the nearest area up its chain with a reader, {@see AccessDoors::findNearestWithReader()}), the tool
 * itself where it is in no area, within the setting {@see AccessSettings::GUARDIAN_PRESENCE_SECONDS} up to
 * the moment, as {@see AccessPresence} answers it; otherwise `guardianRequired`, saying where none is on
 * record. No certification, role or registration lifts a line (AGE-10, PRM-10). The band is
 * {@see PersonAges}'s, and the decider reads no date of birth itself.
 *
 * Step 7, certifications ({@see certified()}), read through {@see AccessCertifications}, with where a
 * holding stands worked out by the certifications part's one place for it: current and due count, and a
 * due one that counted tells the person it expires soon where nothing else is told. It is not taken for a
 * class pass, which reads its registration alone, and is passed where a registration let the person in
 * at step 4, or holds at the place now; the step is taken otherwise, the membership's refusal or not.
 * Where it finds something lacking and a registration at the place stopped at the address or at the
 * instructor, that reason is given before what lacks, so the person is told what truly stops them.
 *
 * Step 8, the rules plugins add (INT-10), read through {@see AccessRules}, which the integrations part
 * implements, so nothing here names a plugin (P3). It is asked for any credential once the person is known
 * and is not suspended, after steps 5 to 7, or for a class pass after the pass's own steps and steps 5
 * and 6, whatever they found, so every reason is collected; never where the answer ended before it. A rule
 * is handed public ids alone: the person, the place's type and id, the areas of its chain nearest first,
 * the moment in UTC and the type of the credential, and never what was scanned. A rule that allows or has
 * no opinion changes nothing, so no rule lets in anyone an earlier step refused; one that denies adds
 * `ruleDenied`, and one that failed, could not be made, does not fit or ran past its time adds
 * `ruleFailed`, each with its plugin's name, in the rules' order, after every reason of steps 3 to 7.
 *
 * For any credential but a class pass, every reason is collected from the out-of-service step on (ACC-3):
 * a reader shows the first, and the portal all of them: out of service first, then in use. Steps 5 and 6 are taken whatever steps 4 and 7
 * find. For a class pass whose registration is found, steps 5 and 6 are taken after the pass's own steps,
 * and their reasons collected after its reason (EVT-34); a pass reads nothing else of the person. The steps before it, an unknown credential, a
 * credential's own refusal and a suspension, are each the one reason, and so are a place out of service
 * and then a tool in use for a class pass, whose registration is then not read.
 *
 * Each later step of ACC-2 is one more step of this class, taken in its place in the order: never a
 * second path.
 *
 * The second question ({@see unlockedAmong()}, EVT-39, HW-16): whether the area or the tool a piece of
 * hardware is located at is kept unlocked by itself at a moment, and until when, with no person asked
 * about. It reads the spans through {@see AccessUnlocks}, which the events part implements, in one
 * statement for each type of place of one moment, and counts an admin's unlock of the piece asking as one
 * more span, for that piece alone. A place is unlocked when all hold: no out-of-service mark is on it or on
 * an area above it (ACC-12); an event that is published or private, and not canceled, names the place
 * with a set time, or an admin's unlock of the piece holds; and the moment is inside a span of it. A span runs from
 * the opening of a meeting's window for the time stored, cut at the setting
 * {@see AccessSettings::DOOR_UNLOCK_MAX_SECONDS} as it stands now, its opening included and its end not;
 * spans at one area that overlap or meet run as one, so the answer's end is the end of the joined span
 * that holds the moment. What it names is the one whose own span holds the moment and ends last: an event,
 * the lower row key on a tie, and an event before an admin's unlock on a tie. Neither an area's hours nor a
 * plan's apply, and nobody is asked. Only the place the hardware is located at counts, exactly, as for a
 * pass: hardware located nowhere is never unlocked, and an area inside or above the one named is not it.
 * The moments inside a window at which the answer changes ({@see changesBetween()}) are read from the same
 * spans, so the clock that announces them states no rule of its own. No offline path asks it (P9). It reads
 * and never writes: the access record's one entry for each reader and span is {@see AccessCheck}'s.
 */
final readonly class AccessDecision
{
    /**
     * @param  MembershipStatuses  $statuses  Where a person stands at a moment.
     * @param  AccessRegistrations  $registrations  A class pass's registration, and a person's registrations near a moment.
     * @param  AccessDoors  $doors  Whether an area a reader is located at is an outside door.
     * @param  AccessCertifications  $certifications  What a place asks for, and where a person's holdings stand.
     * @param  AccessAgreements  $agreements  The agreements a place requires that a person is not current in.
     * @param  AccessAgeLines  $ageLines  The line in force for every band at a place.
     * @param  PersonAges  $ages  A person's band at a moment.
     * @param  GuardianshipRepository  $guardians  A person's guardians on record.
     * @param  AccessPresence  $presence  Who was present at a place: a guardian, or an instructor of a class.
     * @param  SettingsReader  $settings  How long a guardian's scan counts as their being present, and from when imported members are asked for agreements.
     * @param  AccessImports  $imports  Whether a person came from the import.
     * @param  MembershipDays  $days  The organization's day of a moment, and its time zone.
     * @param  AccessPlans  $plans  What each membership in good standing or grace that covers a person grants them.
     * @param  AccessHours  $hours  The hours of each area of a place's chain.
     * @param  AccessRules  $rules  The answers of the rules plugins add.
     * @param  AccessUnlocks  $unlocks  The spans a door might be kept unlocked by itself for.
     */
    public function __construct(
        private MembershipStatuses $statuses,
        private AccessRegistrations $registrations,
        private AccessDoors $doors,
        private AccessCertifications $certifications,
        private AccessAgreements $agreements,
        private AccessAgeLines $ageLines,
        private PersonAges $ages,
        private GuardianshipRepository $guardians,
        private AccessPresence $presence,
        private SettingsReader $settings,
        private AccessImports $imports,
        private MembershipDays $days,
        private AccessPlans $plans,
        private AccessHours $hours,
        private AccessRules $rules,
        private AccessUnlocks $unlocks,
    ) {}

    /**
     * Decide.
     *
     * @param  AccessQuestion  $question  Who, when, where, on what, and whether the place is in service.
     */
    public function decide(AccessQuestion $question): AccessResult
    {
        if ($question->person === null) {
            return AccessResult::refused(AccessReason::CredentialUnknown);
        }
        if ($question->credentialRefusal !== null) {
            return AccessResult::refused($question->credentialRefusal);
        }
        $personStatus = $this->statuses->getStatusAt($question->person, $question->at);
        $status = $personStatus->status;
        if ($status === MembershipStatus::Suspended) {
            return AccessResult::refused(AccessReason::Suspended);
        }
        if (! $question->inService && $question->credentialType === AccessCredentialType::ClassPass) {
            return AccessResult::refused(AccessReason::OutOfService);
        }
        if ($question->inUse && $question->credentialType === AccessCredentialType::ClassPass) {
            return AccessResult::refused(AccessReason::InUse);
        }
        if ($question->credentialType === AccessCredentialType::ClassPass && $question->credentialKey !== null) {
            return $this->byPass($question->credentialKey, $question, $status);
        }
        $closed = [...($question->inService ? [] : [AccessReason::OutOfService]), ...($question->inUse ? [AccessReason::InUse] : [])];

        $membership = match ($status) {
            MembershipStatus::Good, MembershipStatus::Grace => $this->byPlan($personStatus, $question),
            MembershipStatus::Pending => AccessResult::refused(AccessReason::MembershipPending),
            MembershipStatus::Lapsed => AccessResult::refused(AccessReason::MembershipLapsed),
            MembershipStatus::Ended, null => AccessResult::refused(AccessReason::NoMembership),
        };
        $entry = $membership->allowed ? $membership : $this->byRegistration($question->person, $question, $membership);
        $agreements = $this->agreements($question->person, $question, $status);
        $age = $this->aged($question->person, $question);
        [$shortfalls, $due, $stopped] = $entry->allowed && ! $membership->allowed ? [[], false, null] : $this->certified($question->person, $question, $membership->allowed);
        $result = self::collected($closed, $stopped ?? $entry, $agreements, $age, $shortfalls)->afterRules($this->ruled($question->person, $question));

        if ($result->allowed && $result->notice === null && $due) {
            $soon = AccessResult::allowed(AccessNotice::CertificationExpiresSoon);

            return $result->agreementsNotAsked ? $soon->withAgreementsNotAsked() : $soon;
        }

        return $result;
    }

    /**
     * The second question for one place: whether it is kept unlocked by itself at the moment, and until when.
     *
     * @param  UnlockQuestion  $question  Where, when, and whether it is in service.
     * @return ?AccessUnlock Null where it is locked.
     */
    public function unlocked(UnlockQuestion $question): ?AccessUnlock
    {
        return $this->unlockedAmong([$question])[0];
    }

    /**
     * The second question for each of some places (see the class comment): the spans of every area asked
     * about at one moment read in one statement.
     *
     * @param  list<UnlockQuestion>  $questions  The questions.
     * @return array<int, ?AccessUnlock> By the question's place in the list; null where its place is locked.
     */
    public function unlockedAmong(array $questions): array
    {
        $answers = [];
        $asked = [];
        foreach ($questions as $index => $question) {
            $answers[$index] = null;
            if ($question->place !== null && $question->inService) {
                $asked[$question->at->format('U.u')][$index] = $question;
            }
        }
        if ($asked === []) {
            return $answers;
        }
        $limit = $this->settings->integer(AccessSettings::DOOR_UNLOCK_MAX_SECONDS);
        foreach ($asked as $atOnce) {
            $first = $atOnce[array_key_first($atOnce)];
            $areaKeys = [];
            $toolKeys = [];
            foreach ($atOnce as $question) {
                if ($question->place instanceof Area) {
                    $areaKeys[] = $question->place->id;
                } elseif ($question->place instanceof Tool) {
                    $toolKeys[] = $question->place->id;
                }
            }
            $spans = [];
            foreach ($this->unlocks->listCandidatesAt(array_values(array_unique($areaKeys)), $first->at, array_values(array_unique($toolKeys))) as $candidate) {
                if (self::unlocks($candidate)) {
                    $spans[self::placeOf($candidate)][] = [$candidate->opensAt, $candidate->opensAt->modify('+'.min($candidate->unlockSeconds, $limit).' seconds'), $candidate->eventKey, null];
                }
            }
            foreach ($atOnce as $index => $question) {
                $place = $question->place;
                $own = $place === null ? [] : $spans[($place instanceof Tool ? 't' : 'a').$place->id] ?? [];
                if ($question->byHand !== null) {
                    $own[] = [$question->byHand->startedAt, $question->byHand->endsAt, null, $question->byHand];
                }
                $answers[$index] = self::spanHolding($own, $question->at);
            }
        }

        return $answers;
    }

    /**
     * Every moment inside a window at which the second question's answer changes for a place, as the spans
     * of events and the admins' unlocks given stand: the opening and the end of each joined span of a place
     * that falls inside it, each once. A mark and the place's hardware are not asked of: a
     * moment named is a moment to look again, and the answer at it is still worked out at each read.
     *
     * @param  \DateTimeImmutable  $from  The window's start, included.
     * @param  \DateTimeImmutable  $to  Its end, not included.
     * @param  list<array{0: Tool|Area, 1: HandUnlock}>  $byHand  The admins' unlocks that hold or begin inside the window, each with the place of its piece.
     * @return list<array{0: int, 1: bool, 2: \DateTimeImmutable}> Each change: the place's row key, whether it is a tool, and the moment, in the order of the moments.
     */
    public function changesBetween(\DateTimeImmutable $from, \DateTimeImmutable $to, array $byHand = []): array
    {
        $limit = $this->settings->integer(AccessSettings::DOOR_UNLOCK_MAX_SECONDS);
        $spans = [];
        foreach ($this->unlocks->listCandidatesBetween($from, $to) as $candidate) {
            if (self::unlocks($candidate)) {
                $spans[self::placeOf($candidate)][] = [$candidate->opensAt, $candidate->opensAt->modify('+'.min($candidate->unlockSeconds, $limit).' seconds')];
            }
        }
        foreach ($byHand as [$place, $hand]) {
            $spans[($place instanceof Tool ? 't' : 'a').$place->id][] = [$hand->startedAt, $hand->endsAt];
        }
        $changes = [];
        foreach ($spans as $place => $placeSpans) {
            usort($placeSpans, static fn (array $one, array $other): int => $one[0] <=> $other[0]);
            $joined = [];
            foreach ($placeSpans as [$opens, $ends]) {
                $last = array_key_last($joined);
                if ($last !== null && $opens <= $joined[$last][1]) {
                    $joined[$last][1] = max($joined[$last][1], $ends);
                } else {
                    $joined[] = [$opens, $ends];
                }
            }
            foreach ($joined as $span) {
                foreach ($span as $moment) {
                    if ($moment >= $from && $moment < $to) {
                        $changes[] = [(int) substr($place, 1), $place[0] === 't', $moment];
                    }
                }
            }
        }
        usort($changes, static fn (array $one, array $other): int => $one[2] <=> $other[2]);

        return $changes;
    }

    /**
     * The key a candidate's place is gathered under: `a` and an area's row key, or `t` and a tool's.
     *
     * @param  UnlockCandidate  $candidate  The span.
     */
    private static function placeOf(UnlockCandidate $candidate): string
    {
        return ($candidate->atTool ? 't' : 'a').$candidate->placeKey;
    }

    /**
     * Whether a span's event keeps a door unlocked at all: published or private, and not canceled. A draft
     * keeps nothing unlocked.
     *
     * @param  UnlockCandidate  $candidate  The span.
     */
    private static function unlocks(UnlockCandidate $candidate): bool
    {
        return ! $candidate->canceled && ($candidate->published || $candidate->private);
    }

    /**
     * The joined span of some spans at one place that holds a moment: its end, after every span that
     * overlaps or meets it is joined, and what keeps the place unlocked, the one whose own span holds the
     * moment and ends last: an event, the lower row key on a tie, or an admin's unlock, which an event
     * goes before on a tie.
     *
     * @param  list<array{0: \DateTimeImmutable, 1: \DateTimeImmutable, 2: ?int, 3: ?HandUnlock}>  $spans  Each span's opening, its end once cut at the limit, and its event's row key or the admin's unlock.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return ?AccessUnlock Null where no span holds the moment.
     */
    private static function spanHolding(array $spans, \DateTimeImmutable $at): ?AccessUnlock
    {
        $named = null;
        foreach ($spans as [$opens, $ends, $eventKey, $hand]) {
            if ($opens > $at || $at >= $ends) {
                continue;
            }
            $rank = $eventKey ?? PHP_INT_MAX;
            if ($named === null || $ends > $named[0] || (($ends <=> $named[0]) === 0 && $rank < $named[3])) {
                $named = [$ends, $eventKey, $hand, $rank];
            }
        }
        if ($named === null) {
            return null;
        }
        $until = $named[0];
        do {
            $grown = false;
            foreach ($spans as [$opens, $ends]) {
                if ($opens <= $until && $ends > $until) {
                    $until = $ends;
                    $grown = true;
                }
            }
        } while ($grown);

        return new AccessUnlock($until, $named[1], $named[2]);
    }

    /**
     * Step 7 (CERT-2): every certification the tool lists and every one an area on the way marks as
     * required is held, current or due for renewal; and at each area on the way, the top first, that marks
     * none as required and has certifications attached to it or to anything inside it, one of those is
     * held. A required one first, the top first, then the tool's own, then each area's. An area whose
     * choices hold a certification already found lacking adds nothing, since that one would let the person
     * in. Where something lacks and the membership allowed, a registration that holds at the place now, as
     * step 4 reads it, passes the step (EVT-36); one that stopped at the address or at the instructor is
     * said, so the person is told what truly stops them, before what lacks. No role passes it. Where the
     * hardware is located nowhere it asks nothing.
     *
     * @param  Person  $person  The person.
     * @param  AccessQuestion  $question  The question.
     * @param  bool  $membershipAllowed  Whether the membership allowed, so that a registration was not read yet.
     * @return array{0: list<CertificationShortfall>, 1: bool, 2: ?AccessResult} What lacks, whether one that
     *                                                                           counted is due for renewal, and the
     *                                                                           refusal of a registration that stopped
     *                                                                           at the address or the instructor.
     */
    private function certified(Person $person, AccessQuestion $question, bool $membershipAllowed): array
    {
        if ($question->place === null) {
            return [[], false, null];
        }
        $asked = $this->certifications->listRequiredAt($question->place);
        $keys = $asked->keys();
        if ($keys === []) {
            return [[], false, null];
        }
        [$shortfalls, $due] = self::lacking($asked, $this->certifications->getStatuses($person, $keys, $question->at));
        if ($shortfalls === [] || ! $membershipAllowed) {
            return [$shortfalls, $due, null];
        }
        $registration = $this->byRegistration($person, $question, AccessResult::refused(AccessReason::NoMembership));
        if ($registration->allowed) {
            return [[], false, null];
        }

        return [$shortfalls, $due, $registration->reasons === [AccessReason::NoMembership] ? null : $registration];
    }

    /**
     * Step 7's certifications alone (ACC-2, CERT-2) for each of some people at a place, by the one rule
     * the step reads ({@see lacking()}), what the place asks read as the step reads it: the people who lack
     * nothing the place asks. Nothing else of the decision is taken: not the standing, the agreements, the age
     * line, a registration or whether the place is in service.
     *
     * @param  Tool|Area  $place  The tool or the area.
     * @param  list<Person>  $people  The people.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return list<int> The row keys of those who lack nothing, in the order given.
     */
    public function certifiedAmong(Tool|Area $place, array $people, \DateTimeImmutable $at): array
    {
        return $this->certifiedAt([$this->certifications->listRequiredAt($place)], $people, $at)[0];
    }

    /**
     * As {@see certifiedAmong()}, at each of some places whose asks are already read, with the people's
     * holdings of everything any of them asks read once for them all: a reader that asks of many places
     * reads each place once.
     *
     * @param  array<array-key, PlaceCertifications>  $asked  What each place asks, as {@see AccessCertifications::listRequiredAt()} reads it.
     * @param  list<Person>  $people  The people.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return array<array-key, list<int>> By the place's key in `$asked`, the row keys of those who lack nothing, in the order given.
     */
    public function certifiedAt(array $asked, array $people, \DateTimeImmutable $at): array
    {
        $keys = [];
        foreach ($asked as $place) {
            array_push($keys, ...$place->keys());
        }
        $keys = array_values(array_unique($keys));
        $statuses = $keys === [] ? [] : $this->certifications->getStatusesByPerson($people, $keys, $at);
        $certified = [];
        foreach ($asked as $index => $place) {
            $certified[$index] = [];
            foreach ($people as $person) {
                if (self::lacking($place, $statuses[$person->id] ?? [])[0] === []) {
                    $certified[$index][] = $person->id;
                }
            }
        }

        return $certified;
    }

    /**
     * The rule of step 7 over a person's holdings: what a place asks that they lack, a required one first,
     * the top first, then the tool's own, then each area's any-one-of; and whether one that counted is due
     * for renewal. {@see certified()} and {@see certifiedAmong()} both read it.
     *
     * @param  PlaceCertifications  $asked  What the place asks.
     * @param  array<int, CertificationState>  $statuses  Where the person's holdings of what it asks stand, by the certification's row key.
     * @return array{0: list<CertificationShortfall>, 1: bool} What lacks, and whether one that counted is due for renewal.
     */
    private static function lacking(PlaceCertifications $asked, array $statuses): array
    {
        $shortfalls = [];
        $named = [];
        $due = false;
        $one = static function (Certification $certification, ?Area $area) use ($statuses, &$shortfalls, &$named, &$due): void {
            if (isset($named[$certification->id])) {
                return;
            }
            $named[$certification->id] = true;
            $state = $statuses[$certification->id] ?? null;
            if ($state === CertificationState::DueForRenewal) {
                $due = true;
            }
            if ($state !== CertificationState::Current && $state !== CertificationState::DueForRenewal) {
                $shortfalls[] = new CertificationShortfall($state === CertificationState::Expired ? AccessReason::CertificationExpired : AccessReason::CertificationMissing, $certification, $area);
            }
        };
        foreach ($asked->areas as $level) {
            foreach ($level->required as $certification) {
                $one($certification, $level->area);
            }
        }
        foreach ($asked->tool as $certification) {
            $one($certification, null);
        }
        $lacking = array_map(static fn (CertificationShortfall $shortfall): int => $shortfall->certification->id ?? 0, $shortfalls);
        foreach ($asked->areas as $level) {
            if ($level->required !== [] || $level->inside === []) {
                continue;
            }
            $held = array_values(array_filter($level->inside, static fn (int $key): bool => in_array($statuses[$key] ?? null, [CertificationState::Current, CertificationState::DueForRenewal], true)));
            if ($held !== []) {
                $due = $due || array_filter($held, static fn (int $key): bool => $statuses[$key] === CertificationState::Current) === [];

                continue;
            }
            if (array_intersect($level->inside, $lacking) === []) {
                $shortfalls[] = new CertificationShortfall(AccessReason::CertificationMissing, null, $level->area, $level->choices);
            }
        }

        return [$shortfalls, $due];
    }

    /**
     * Step 5 (ACC-30, AGR-4): whether the person is current at the moment in every agreement the place
     * requires: the place's chain as the asker read it, read here only where it read none, and empty at no
     * place, where every area at the top is asked. A member not current in them who came from the import and
     * is in good standing is not asked for them before the organization's day the setting names (MIG-24),
     * and the answer says they were not asked; with no day set everyone is asked. The ID check is never asked.
     *
     * @param  Person  $person  The person.
     * @param  AccessQuestion  $question  The question.
     * @param  ?MembershipStatus  $status  Where the person stands at the moment.
     * @return ?AccessResult The refusal, or an answer that allows saying the agreements were not asked; null where the person is current in all, or the place requires none.
     */
    private function agreements(Person $person, AccessQuestion $question, ?MembershipStatus $status): ?AccessResult
    {
        $place = $question->place;
        $chain = $question->chain ?? ($place === null ? new AreaChain([]) : self::chainOf($place));
        $missing = $this->agreements->listNotCurrent($person, $chain, $question->at);
        if ($missing === []) {
            return null;
        }

        return $this->notAskedYet($person, $question->at, $status) ? AccessResult::allowed()->withAgreementsNotAsked() : AccessResult::agreementsMissing($missing);
    }

    /**
     * Whether the agreements are not asked yet of a person (MIG-24): the setting names a day that has not come on
     * the organization's days, the person is in good standing, and their record came from the import, which
     * is read last and only then.
     *
     * @param  Person  $person  The person.
     * @param  \DateTimeImmutable  $at  The moment.
     * @param  ?MembershipStatus  $status  Where the person stands at the moment.
     */
    private function notAskedYet(Person $person, \DateTimeImmutable $at, ?MembershipStatus $status): bool
    {
        $from = $this->settings->text(AccessSettings::IMPORTED_MEMBERS_AGREEMENTS_ASKED_FROM);

        return $from !== '' && $status === MembershipStatus::Good && $this->days->dayOf($at) < $from && $this->imports->isImported($person);
    }

    /**
     * Step 6: whether the line in force at the place for the person's band lets them in, with their guardian
     * present where it asks one (AGE-4, AGE-5, AGE-10). At no place it asks nothing.
     *
     * @param  Person  $person  The person.
     * @param  AccessQuestion  $question  The question, with the place's chain where the asker read it.
     * @return ?AccessResult The refusal; null where the line lets the person in.
     */
    private function aged(Person $person, AccessQuestion $question): ?AccessResult
    {
        $place = $question->place;
        if ($place === null) {
            return null;
        }
        $lines = $this->ageLines->listLines($place, $question->chain);
        if (array_filter($lines, static fn (AgeLineInForce $line): bool => $line->inForce !== AgeLine::Alone) === []) {
            return null;
        }
        $band = $this->ages->getBandAt($person, $question->at);
        if ($band === null) {
            return AccessResult::ageLimit(true, null);
        }
        foreach ($lines as $index => $line) {
            if ($line->band->from !== $band->from) {
                continue;
            }

            return match ($line->inForce) {
                AgeLine::Alone => null,
                AgeLine::NotAtAll => AccessResult::ageLimit(false, self::oldEnoughFrom(array_slice($lines, $index + 1))),
                AgeLine::WithGuardian => $this->guardianPresent($person, $question, $place),
            };
        }

        return null;
    }

    /**
     * The age the youngest of some older bands starts at whose line in force lets it in at all.
     *
     * @param  list<AgeLineInForce>  $older  The lines of the bands older than the person's, youngest first.
     * @return ?int Null where none does.
     */
    private static function oldEnoughFrom(array $older): ?int
    {
        foreach ($older as $line) {
            if ($line->inForce !== AgeLine::NotAtAll) {
                return $line->band->from;
            }
        }

        return null;
    }

    /**
     * Whether one of the person's guardians on record was present, by an allowed scan within the setting's
     * seconds up to the moment, at the area the place is: the area itself; for a tool, the nearest area of
     * its chain, its own first, at which a reader that can ask is located, since nobody badges into an area
     * with none, and its own area where none has one, when the refusal says to ask an admin, since no door
     * can be scanned at; or the tool itself where it is in no area.
     *
     * @param  Person  $person  The person.
     * @param  AccessQuestion  $question  The question.
     * @param  Tool|Area  $place  Where the hardware is located.
     * @return ?AccessResult The refusal; null where a guardian was present.
     */
    private function guardianPresent(Person $person, AccessQuestion $question, Tool|Area $place): ?AccessResult
    {
        $guardians = $this->guardians->getGuardians($person);
        if ($guardians === []) {
            return AccessResult::guardianRequired(true);
        }
        $where = $place;
        $noReader = false;
        if ($place instanceof Tool) {
            $chain = $question->chain ?? ($place->area_id === null || $place->area === null ? new AreaChain([]) : $place->area->chain());
            $nearest = $chain->areas === [] ? null : $this->doors->findNearestWithReader($chain->areas, $question->at);
            $noReader = $chain->areas !== [] && $nearest === null;
            $where = $chain->areas === [] ? $place : ($nearest ?? $chain->areas[0]);
        }
        $seconds = $this->settings->integer(AccessSettings::GUARDIAN_PRESENCE_SECONDS);

        return $this->presence->listPresent($guardians, $where, $seconds, $question->at) === [] ? AccessResult::guardianRequired(false, $noReader) : null;
    }

    /**
     * Every reason found from the out-of-service step on, in ACC-2's order (ACC-3): around step 4's answer,
     * or a class pass's own, then step 5's, step 6's and step 7's, with what each says. That the agreements
     * were not asked is said only of an answer that allows, since a check refused for anything let nobody past.
     *
     * @param  list<AccessReason>  $closed  Step 3's reasons: out of service, then in use, or none.
     * @param  AccessResult  $entry  Step 4's answer, or a class pass's own.
     * @param  ?AccessResult  $agreements  Step 5's refusal, or its answer that the agreements were not asked; null where it found nothing.
     * @param  ?AccessResult  $age  Step 6's refusal; null where it found nothing.
     * @param  list<CertificationShortfall>  $shortfalls  What step 7 found lacking.
     */
    private static function collected(array $closed, AccessResult $entry, ?AccessResult $agreements, ?AccessResult $age, array $shortfalls): AccessResult
    {
        $reasons = [
            ...$closed,
            ...$entry->reasons,
            ...($agreements->reasons ?? []),
            ...($age->reasons ?? []),
            ...array_map(static fn (CertificationShortfall $shortfall): AccessReason => $shortfall->reason, $shortfalls),
        ];
        if ($reasons === []) {
            return $agreements !== null && $agreements->agreementsNotAsked ? $entry->withAgreementsNotAsked() : $entry;
        }

        return new AccessResult(
            false,
            $reasons,
            null,
            $closed === [] ? $entry->opensAt : null,
            $closed === [] && $entry->eventCanceled,
            $shortfalls,
            $agreements->missingAgreements ?? [],
            $age !== null && $age->birthDateMissing,
            $age?->oldEnoughFrom,
            $age !== null && $age->noGuardianOnRecord,
            false,
            $age !== null && $age->noReaderToScan,
            $closed === [] && $entry->registrationRefunded,
        );
    }

    /**
     * Step 4 for a membership in good standing or grace: what each membership that covers the person grants
     * them, read through {@see AccessPlans} from the standing already found, so nothing of it is read
     * again. A grant covers the place where its plan grants every area, and otherwise where the place is a
     * granted area, inside one or above one, or a tool whose area chain holds one. A grant that covers the
     * place allows at a moment inside its plan's hours and the hours of every area of the place's chain:
     * one grant must hold both. The areas' hours are read through {@see AccessHours} only where a grant
     * covers the place, and the chain is read here only where the asker did not and a grant names an
     * area. One in good standing is taken before one in grace, which says the payment is overdue. Where
     * none allows: `noMembership` where nothing is granted, `planNotValidHere` where no grant covers the
     * place, and otherwise `outsideHours`, with the earliest moment within 7 days at which a grant that
     * covers it and the areas' hours all hold.
     *
     * @param  PersonStatus  $status  Where the person stands, good or grace, with each membership that covers them.
     * @param  AccessQuestion  $question  The question.
     */
    private function byPlan(PersonStatus $status, AccessQuestion $question): AccessResult
    {
        $grants = $this->plans->listGrants($status, $question->at);
        if ($grants === []) {
            return AccessResult::refused(AccessReason::NoMembership);
        }
        $place = $question->place;
        $chain = $question->chain;
        if ($place !== null && $chain === null && array_filter($grants, static fn (PlanGrant $grant): bool => $grant->areaKeys !== []) !== []) {
            $chain = self::chainOf($place);
        }
        $covering = array_values(array_filter($grants, static fn (PlanGrant $grant): bool => self::covers($grant, $place, $chain)));
        if ($covering === []) {
            return AccessResult::refused(AccessReason::PlanNotValidHere);
        }
        $areaHours = $place === null ? [] : array_map(static fn (AreaHoursInForce $inForce): WeeklyHours => $inForce->hours, $this->hours->listHours($place, $chain));
        $zone = $this->days->zone();
        $grace = false;
        foreach ($covering as $grant) {
            if (HoursAtMoment::inside($question->at, [$grant->hours, ...$areaHours], $zone)) {
                if ($grant->status === MembershipStatus::Good) {
                    return AccessResult::allowed();
                }
                $grace = true;
            }
        }
        if ($grace) {
            return AccessResult::allowed(AccessNotice::PaymentOverdue);
        }
        $opensAt = null;
        foreach ($covering as $grant) {
            $opens = HoursAtMoment::nextOpening($question->at, [$grant->hours, ...$areaHours], $zone);
            if ($opens !== null && ($opensAt === null || $opens < $opensAt)) {
                $opensAt = $opens;
            }
        }

        return AccessResult::outsideHours($opensAt);
    }

    /**
     * Whether a grant covers a place: every place, hardware located nowhere among them, where its plan
     * grants every area; otherwise an area that is granted, inside a granted one, or above one, the way in
     * to it, and not one beside it; a tool whose area chain holds a granted area; and so no tool in no area
     * and no hardware located nowhere, which is not inside, above or among what the plan grants.
     *
     * @param  PlanGrant  $grant  The grant.
     * @param  Tool|Area|null  $place  Where the hardware is located.
     * @param  ?AreaChain  $chain  The place's chain: the area and every area above it, or the tool's, empty for a tool in no area; read wherever a grant names an area.
     */
    private static function covers(PlanGrant $grant, Tool|Area|null $place, ?AreaChain $chain): bool
    {
        if ($grant->areaKeys === []) {
            return true;
        }
        if ($place === null) {
            return false;
        }
        foreach ($chain->areas ?? [] as $area) {
            if (in_array($area->id, $grant->areaKeys, true)) {
                return true;
            }
        }

        return $place instanceof Area && in_array($place->id, $grant->aboveKeys, true);
    }

    /**
     * A place's chain, read now where the asker did not read it: an area and every area above it, or a
     * tool's area and every area above it, empty for a tool in no area.
     *
     * @param  Tool|Area  $place  The place.
     */
    private static function chainOf(Tool|Area $place): AreaChain
    {
        if ($place instanceof Area) {
            return $place->chain();
        }

        return $place->area_id === null || $place->area === null ? new AreaChain([]) : $place->area->chain();
    }

    /**
     * Step 4 for a class pass: its registration, the class's places, its window, the address and the
     * instructor; then steps 5 and 6, whose reasons come after its own.
     *
     * @param  int  $classPassKey  The pass's row key.
     * @param  AccessQuestion  $question  The question.
     * @param  ?MembershipStatus  $status  Where the person stands, which step 5 reads.
     */
    private function byPass(int $classPassKey, AccessQuestion $question, ?MembershipStatus $status): AccessResult
    {
        $registration = $this->registrations->findByClassPass($classPassKey);
        if ($registration === null || $question->person === null) {
            return AccessResult::refused(AccessReason::CredentialUnknown);
        }

        return self::collected([], $this->passSteps($registration, $question), $this->agreements($question->person, $question, $status), $this->aged($question->person, $question), [])
            ->afterRules($this->ruled($question->person, $question));
    }

    /**
     * Step 8: each plugin's rule's answer, asked with public ids alone, the moment in UTC. Where no rule may
     * be asked, nothing is built or read. The place's chain is the one the asker read, and read here only
     * where it read none.
     *
     * @param  Person  $person  The person, known and not suspended.
     * @param  AccessQuestion  $question  The question.
     * @return list<RuleVerdict>
     */
    private function ruled(Person $person, AccessQuestion $question): array
    {
        if (! $this->rules->hasRules()) {
            return [];
        }
        $place = $question->place;
        $chain = $place === null ? [] : ($question->chain ?? self::chainOf($place))->areas;

        return $this->rules->listVerdicts(new AccessRuleRequest(
            $person->public_id,
            match (true) {
                $place instanceof Tool => HardwareLocationType::Tool,
                $place instanceof Area => HardwareLocationType::Area,
                default => null,
            },
            $place?->public_id,
            array_map(static fn (Area $area): string => $area->public_id, $chain),
            $question->at->setTimezone(new \DateTimeZone('UTC')),
            $question->credentialType,
        ));
    }

    /**
     * A class pass's own steps, its registration found, in their order: the registration stands and is not
     * refunded, the class names the place, the moment is in a window, the address at an area, and the
     * instructor where the place waits. A member's registration is read by the same steps (EVT-36).
     *
     * @param  RegistrationAccess  $registration  The pass's registration.
     * @param  AccessQuestion  $question  The question.
     */
    private function passSteps(RegistrationAccess $registration, AccessQuestion $question): AccessResult
    {
        return $this->registrationSteps([$registration], $question)[0];
    }

    /**
     * A pass's own steps for each of some registrations at one place and moment, with whether the place is
     * an outside door asked at most once, and whether an instructor was there read once for all of them
     * that wait for one ({@see instructorsThere()}).
     *
     * @param  list<RegistrationAccess>  $registrations  The registrations.
     * @param  AccessQuestion  $question  The question.
     * @return list<AccessResult> Each registration's answer, in the order given.
     */
    private function registrationSteps(array $registrations, AccessQuestion $question): array
    {
        $place = $question->place;
        $outside = null;
        $chain = null;
        $answers = [];
        $waiting = [];
        foreach ($registrations as $index => $registration) {
            $answers[$index] = AccessResult::allowed();
            // The place's chain is read only where a meeting names its areas, once for them all.
            if ($registration->heldParts !== [] && $place !== null) {
                $chain ??= array_map(static fn (Area $area): int => $area->id, ($question->chain ?? self::chainOf($place))->areas);
            }
            $spans = self::spansFor($registration, $registration->heldParts === [] ? [] : ($chain ?? []));
            if ($registration->eventCanceled || $registration->state !== RegistrationState::Confirmed) {
                $answers[$index] = AccessResult::registrationCanceled($registration->eventCanceled);
            } elseif ($registration->refunded) {
                $answers[$index] = AccessResult::registrationRefunded();
            } elseif (! self::names($registration, $place)) {
                $answers[$index] = AccessResult::refused(AccessReason::PassNotValidHere);
            } elseif (($opens = self::windowAt($registration, $spans, $question->at)) === null) {
                $answers[$index] = AccessResult::passNotValidNow(self::nextOpening($registration, $spans, $question->at));
            } elseif ($place instanceof Area && ! $registration->addressProven) {
                $answers[$index] = AccessResult::refused(AccessReason::AddressNotConfirmed);
            } elseif ($place instanceof Tool && ($registration->access->tools[$place->id] ?? false) && ! self::checkedInByInstructor($registration, $spans, $question->at)) {
                $waiting[$index] = $opens;
            } elseif ($place instanceof Area && $registration->access->instructorFirstAtOutsideDoors && ($outside ??= $this->doors->isExteriorDoor($place, $question->at))) {
                $waiting[$index] = $opens;
            }
        }
        if ($waiting !== [] && $place !== null) {
            $there = $this->instructorsThere(array_map(static fn (int $index): RegistrationAccess => $registrations[$index], array_keys($waiting)), array_values($waiting), $place, $question->at);
            foreach (array_keys($waiting) as $position => $index) {
                if (! $there[$position]) {
                    $answers[$index] = AccessResult::refused(AccessReason::InstructorNotPresent);
                }
            }
        }

        return array_values($answers);
    }

    /**
     * Step 4 for any other credential, where the membership does not allow: a registration of the person
     * that passes a pass's own steps ({@see registrationSteps()}) lets them in. Where none does, the address
     * comes before the instructor, and the membership's refusal is given where no registration stopped at
     * either.
     *
     * @param  Person  $person  The person.
     * @param  AccessQuestion  $question  The question.
     * @param  AccessResult  $membership  The membership's refusal.
     */
    private function byRegistration(Person $person, AccessQuestion $question, AccessResult $membership): AccessResult
    {
        $stopped = [];
        foreach ($this->registrationSteps($this->registrations->listConfirmed($person, $question->at), $question) as $result) {
            if ($result->allowed) {
                return AccessResult::allowed();
            }
            $stopped[] = $result->reasons[0] ?? null;
        }
        foreach ([AccessReason::AddressNotConfirmed, AccessReason::InstructorNotPresent] as $reason) {
            if (in_array($reason, $stopped, true)) {
                return AccessResult::refused($reason);
            }
        }

        return $membership;
    }

    /**
     * Whether a registration's class names the place, exactly: a tool on its list of tools, an area on its
     * list of areas. Nowhere is named by none.
     *
     * @param  RegistrationAccess  $registration  The registration.
     * @param  Tool|Area|null  $place  Where the reader is located.
     */
    private static function names(RegistrationAccess $registration, Tool|Area|null $place): bool
    {
        return match (true) {
            $place instanceof Tool => array_key_exists($place->id, $registration->access->tools),
            $place instanceof Area => in_array($place->id, $registration->access->areaKeys, true),
            default => false,
        };
    }

    /**
     * The spans each meeting of a registration's class holds a place for, by the one rule of
     * {@see HeldParts}: the parts of the rows whose area is in the place's chain, else the whole meeting.
     *
     * @param  RegistrationAccess  $registration  The registration.
     * @param  list<int>  $chainKeys  The row keys of the place's chain; empty where no meeting names its areas, or at no place.
     * @return array<int, list<MeetingSpan>> By the meeting's index.
     */
    private static function spansFor(RegistrationAccess $registration, array $chainKeys): array
    {
        return HeldParts::spans($registration->meetings, $registration->heldParts, $chainKeys);
    }

    /**
     * When the first window after a moment opens.
     *
     * @param  RegistrationAccess  $registration  The registration.
     * @param  array<int, list<MeetingSpan>>  $spans  The spans each meeting holds the place for.
     * @param  \DateTimeImmutable  $at  The moment, in no window.
     * @return ?\DateTimeImmutable Null where every window has closed.
     */
    private static function nextOpening(RegistrationAccess $registration, array $spans, \DateTimeImmutable $at): ?\DateTimeImmutable
    {
        $next = null;
        foreach (array_merge([], ...array_values($spans)) as $span) {
            $opens = self::opens($registration, $span->start);
            if ($opens > $at && ($next === null || $opens < $next)) {
                $next = $opens;
            }
        }

        return $next;
    }

    /**
     * When the window of a meeting, or of a part of it, opens.
     *
     * @param  RegistrationAccess  $registration  The registration.
     * @param  \DateTimeImmutable  $start  The meeting's start, or the part's.
     */
    private static function opens(RegistrationAccess $registration, \DateTimeImmutable $start): \DateTimeImmutable
    {
        return $start->modify('-'.$registration->access->startsBeforeSeconds.' seconds');
    }

    /**
     * When the window that counts at a moment opened: of the spans whose windows hold it, the one that
     * opened first.
     *
     * @param  RegistrationAccess  $registration  The registration.
     * @param  array<int, list<MeetingSpan>>  $spans  The spans each meeting holds the place for.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return ?\DateTimeImmutable Null where no window holds it.
     */
    private static function windowAt(RegistrationAccess $registration, array $spans, \DateTimeImmutable $at): ?\DateTimeImmutable
    {
        $found = null;
        foreach (array_merge([], ...array_values($spans)) as $span) {
            $opens = self::opens($registration, $span->start);
            if ($opens <= $at && $at < self::closes($registration, $span->end) && ($found === null || $opens < $found)) {
                $found = $opens;
            }
        }

        return $found;
    }

    /**
     * When the window of a meeting, or of a part of it, closes: so long after it ends, that moment not included.
     *
     * @param  RegistrationAccess  $registration  The registration.
     * @param  \DateTimeImmutable  $end  The meeting's end, or the part's.
     */
    private static function closes(RegistrationAccess $registration, \DateTimeImmutable $end): \DateTimeImmutable
    {
        return $end->modify('+'.$registration->access->endsAfterSeconds.' seconds');
    }

    /**
     * Whether an instructor of the class checked the registration in at a meeting a window of whose spans
     * at the place holds the moment, the check-in made inside the window of the meeting itself, never of its
     * part: from the meeting's opening up to the moment. So a check-in in one area at the start of the class
     * counts at a tool held for a later part. A check-in made before the meeting's window opened, an early
     * one among them, does not count.
     *
     * @param  RegistrationAccess  $registration  The registration.
     * @param  array<int, list<MeetingSpan>>  $spans  The spans each meeting holds the place for.
     * @param  \DateTimeImmutable  $at  The moment.
     */
    private static function checkedInByInstructor(RegistrationAccess $registration, array $spans, \DateTimeImmutable $at): bool
    {
        foreach ($registration->instructorCheckIns as $index => $checkedInAt) {
            $meeting = $registration->meetings[$index] ?? null;
            if ($meeting === null) {
                continue;
            }
            $holds = array_filter($spans[$index] ?? [], static fn (MeetingSpan $span): bool => self::opens($registration, $span->start) <= $at && $at < self::closes($registration, $span->end)) !== [];
            $opens = self::opens($registration, $meeting->start);
            if ($holds && $opens <= $checkedInAt && $checkedInAt <= $at) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether an instructor of each of some registrations' classes was let in at the place inside its
     * window, from the window's opening up to the moment: the last moment each of their instructors was
     * present there is read in one statement, over the span of the window that opened first, and each
     * registration counts an instructor of its own class whose last moment is at or after its own window
     * opened. The span is cut to whole seconds, rounding toward the moment, so a check before an opening is
     * never read.
     *
     * @param  list<RegistrationAccess>  $registrations  The registrations that wait.
     * @param  list<\DateTimeImmutable>  $opens  When each one's window opened, in the same order.
     * @param  Tool|Area  $place  Where the reader is located.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return list<bool> For each registration, in the order given.
     */
    private function instructorsThere(array $registrations, array $opens, Tool|Area $place, \DateTimeImmutable $at): array
    {
        $people = [];
        foreach ($registrations as $registration) {
            foreach ($registration->instructors as $instructor) {
                $people[$instructor->id] = $instructor;
            }
        }
        if ($people === [] || $opens === []) {
            return array_map(static fn (RegistrationAccess $registration): bool => false, $registrations);
        }
        $first = min($opens);
        $seconds = intdiv((int) $at->format('Uu') - (int) $first->format('Uu'), 1_000_000);
        $last = $this->presence->listLastPresent(array_values($people), $place, $seconds, $at);

        return array_map(static fn (RegistrationAccess $registration, \DateTimeImmutable $opened): bool => array_filter(
            $registration->instructors,
            static fn (Person $instructor): bool => isset($last[$instructor->id]) && $last[$instructor->id] >= $opened,
        ) !== [], $registrations, $opens);
    }
}
