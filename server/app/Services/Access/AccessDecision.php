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
use App\Enums\Hardware\HardwareLocationType;
use App\Enums\Memberships\MembershipStatus;
use App\Enums\Sessions\AgeLine;
use App\Enums\Sessions\RegistrationState;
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
use App\Support\Hours\WeeklyHours;
use App\Support\Memberships\PersonStatus;
use App\Support\Sessions\HeldParts;
use App\Support\Sessions\TimeSpan;

/**
 * The one decider of access (ACC-1, ACC-2, P5): whether a person may come in at a place at a moment, with
 * every reason it finds in the order of ACC-2's steps, and whether a place is kept unlocked by itself.
 *
 * It reads and never writes, so it answers for a moment past or to come from what held on that day (P6),
 * and nothing else decides: not the check that asks it, not a credential's resolver, not the words a
 * reader shows. An unknown credential, a credential's own refusal (ACC-5) and a suspension each end the
 * walk with that one reason; from the out-of-service step on every reason is collected (ACC-3), the
 * agreements and the age asked whatever the membership and the certifications found, and for a session
 * pass after the pass's own steps, which read its registration and nothing else of the person (EVT-33,
 * EVT-34, EVT-35, EVT-36). A rule a plugin adds is asked last, with public ids alone, and can only take
 * away (INT-10). Everything outside access is read through the interfaces the other parts implement, so
 * this class names no plugin (P3) and reads no date of birth, standing or holding itself. The second
 * question (EVT-39, HW-16) joins the spans of sessions and an admin's unlock into one answer, and the
 * moments at which that answer changes are read from the same spans, so the clock that announces them
 * states no rule of its own.
 */
final readonly class AccessDecision
{
    /**
     * @param  MembershipStatuses  $statuses  Where a person stands at a moment.
     * @param  AccessRegistrations  $registrations  A session pass's registration, and a person's registrations near a moment.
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

    /** Decide for one person at one place and moment: allowed, or every reason in ACC-2's order, with any notice. */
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
        if (! $question->inService && $question->credentialType === AccessCredentialType::SessionPass) {
            return AccessResult::refused(AccessReason::OutOfService);
        }
        if ($question->inUse && $question->credentialType === AccessCredentialType::SessionPass) {
            return AccessResult::refused(AccessReason::InUse);
        }
        if ($question->credentialType === AccessCredentialType::SessionPass && $question->credentialKey !== null) {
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
     * The second question for each of some places, the spans of every place asked about at one moment read
     * in one statement.
     *
     * @param  list<UnlockQuestion>  $questions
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
                    $spans[self::placeOf($candidate)][] = [$candidate->opensAt, $candidate->opensAt->modify('+'.min($candidate->unlockSeconds, $limit).' seconds'), $candidate->sessionKey, null];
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
     * Every moment inside a window at which the second question's answer changes for a place: the opening
     * and the end of each joined span that falls inside it, each once. A moment named is a moment to look
     * again, not an answer: a mark is not asked of here.
     *
     * @param  \DateTimeImmutable  $from  Included.
     * @param  \DateTimeImmutable  $to  Not included.
     * @param  list<array{0: Tool|Area, 1: HandUnlock}>  $byHand  The admins' unlocks that hold or begin inside the window, each with the place of its piece.
     * @return list<array{0: int, 1: bool, 2: \DateTimeImmutable}> The place's row key, whether it is a tool, and the moment, in the order of the moments.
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

    /** The key a candidate's place is gathered under: `a` and an area's row key, or `t` and a tool's. */
    private static function placeOf(UnlockCandidate $candidate): string
    {
        return ($candidate->atTool ? 't' : 'a').$candidate->placeKey;
    }

    /** Whether a span's session keeps a door unlocked at all: published or private, and not canceled. */
    private static function unlocks(UnlockCandidate $candidate): bool
    {
        return ! $candidate->canceled && ($candidate->published || $candidate->private);
    }

    /**
     * The joined span at one place that holds a moment: its end once every span that overlaps or meets it
     * is joined, named for the one whose own span holds the moment and ends last, a session before an
     * admin's unlock and the lower row key on a tie.
     *
     * @param  list<array{0: \DateTimeImmutable, 1: \DateTimeImmutable, 2: ?int, 3: ?HandUnlock}>  $spans  Each span's opening, its end once cut at the limit, and its session's row key or the admin's unlock.
     * @return ?AccessUnlock Null where no span holds the moment.
     */
    private static function spanHolding(array $spans, \DateTimeImmutable $at): ?AccessUnlock
    {
        $named = null;
        foreach ($spans as [$opens, $ends, $sessionKey, $hand]) {
            if ($opens > $at || $at >= $ends) {
                continue;
            }
            $rank = $sessionKey ?? PHP_INT_MAX;
            if ($named === null || $ends > $named[0] || (($ends <=> $named[0]) === 0 && $rank < $named[3])) {
                $named = [$ends, $sessionKey, $hand, $rank];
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
     * Step 7 (ACC-2, CERT-2). Where something lacks and the membership allowed, a registration that holds at
     * the place passes the step (EVT-36), and one that stopped at the address or the instructor is answered
     * before what lacks, so the person is told what truly stops them. At no place it asks nothing.
     *
     * @param  bool  $membershipAllowed  Whether step 4 allowed by the membership, so that no registration was read yet.
     * @return array{0: list<CertificationShortfall>, 1: bool, 2: ?AccessResult} What lacks, whether a holding that counted is due for renewal, and the refusal of a registration that stopped at the address or the instructor.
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
     * Step 7 alone (CERT-2) for each of some people at a place: nothing else of the decision is taken, not
     * the standing, the agreements, the age line, a registration or whether the place is in service.
     *
     * @param  list<Person>  $people
     * @return list<int> The row keys of those who lack nothing the place asks, in the order given.
     */
    public function certifiedAmong(Tool|Area $place, array $people, \DateTimeImmutable $at): array
    {
        return $this->certifiedAt([$this->certifications->listRequiredAt($place)], $people, $at)[0];
    }

    /**
     * Step 7 alone at each of some places whose asks are already read, the people's holdings of everything
     * any of them asks read once for them all.
     *
     * @param  array<array-key, PlaceCertifications>  $asked  What each place asks.
     * @param  list<Person>  $people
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
     * The one rule of step 7 over a person's holdings: what a place asks that they lack, a required one
     * first, the top first, then the tool's own, then each area's any-one-of. An area whose choices hold a
     * certification already found lacking adds nothing, since that one would let the person in.
     *
     * @param  array<int, CertificationState>  $statuses  By the certification's row key.
     * @return array{0: list<CertificationShortfall>, 1: bool} What lacks, and whether a holding that counted is due for renewal.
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
     * Step 5 (ACC-30, AGR-4, MIG-24). The chain is read here only where the asker read none, and is empty at
     * no place, where every area at the top is asked.
     *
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
     * Whether the agreements are held back from a person (MIG-24): the setting names a day to come on the
     * organization's days, the person is in good standing, and their record came from the import, which is
     * read last and only then.
     */
    private function notAskedYet(Person $person, \DateTimeImmutable $at, ?MembershipStatus $status): bool
    {
        $from = $this->settings->text(AccessSettings::IMPORTED_MEMBERS_AGREEMENTS_ASKED_FROM);

        return $from !== '' && $status === MembershipStatus::Good && $this->days->dayOf($at) < $from && $this->imports->isImported($person);
    }

    /**
     * Step 6 (AGE-4, AGE-5, AGE-10). At no place it asks nothing.
     *
     * @return ?AccessResult The refusal; null where the line in force lets the person in.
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
     * @param  list<AgeLineInForce>  $older  Youngest first.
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
     * seconds up to the moment (AGE-5). For a tool the area that counts is the nearest of its chain with a
     * reader, since nobody badges into an area with none; where none has one the refusal says to ask an
     * admin, since no door can be scanned at.
     *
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
     * Every reason found from the out-of-service step on, in ACC-2's order (ACC-3). That the agreements were
     * not asked is said only of an answer that allows, since a check refused for anything let nobody past.
     *
     * @param  list<AccessReason>  $closed  Step 3's reasons, or none.
     * @param  AccessResult  $entry  Step 4's answer, or a session pass's own.
     * @param  ?AccessResult  $agreements  Null where step 5 found nothing.
     * @param  ?AccessResult  $age  Null where step 6 found nothing.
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
            $closed === [] && $entry->sessionCanceled,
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
     * Step 4 for a membership in good standing or grace (ACC-2, ACC-16, MEM-3). The areas' hours are read
     * only where a grant covers the place, and the chain only where the asker did not read it and a grant
     * names an area.
     *
     * @param  PersonStatus  $status  Good or grace, with each membership that covers the person.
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
     * Whether a grant covers a place (ACC-2, step 4).
     *
     * @param  Tool|Area|null  $place  Null for hardware located nowhere.
     * @param  ?AreaChain  $chain  The place's chain, empty for a tool in no area; null where no grant names an area.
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

    /** A place's chain: an area and every area above it, or a tool's area and every area above it, empty for a tool in no area. */
    private static function chainOf(Tool|Area $place): AreaChain
    {
        if ($place instanceof Area) {
            return $place->chain();
        }

        return $place->area_id === null || $place->area === null ? new AreaChain([]) : $place->area->chain();
    }

    /**
     * Step 4 for a session pass (EVT-34), then steps 5 and 6, whose reasons come after its own.
     *
     * @param  int  $sessionPassKey  The pass's row key.
     */
    private function byPass(int $sessionPassKey, AccessQuestion $question, ?MembershipStatus $status): AccessResult
    {
        $registration = $this->registrations->findBySessionPass($sessionPassKey);
        if ($registration === null || $question->person === null) {
            return AccessResult::refused(AccessReason::CredentialUnknown);
        }

        return self::collected([], $this->passSteps($registration, $question), $this->agreements($question->person, $question, $status), $this->aged($question->person, $question), [])
            ->afterRules($this->ruled($question->person, $question));
    }

    /**
     * Step 8 (INT-10): each rule's answer, asked with public ids alone and the moment in UTC, so no rule is
     * handed what was scanned. Where no plugin brings a rule nothing is made or read.
     *
     * @param  Person  $person  Known and not suspended.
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

    /** A session pass's own steps (EVT-34); a member's registration is read by the same steps (EVT-36). */
    private function passSteps(RegistrationAccess $registration, AccessQuestion $question): AccessResult
    {
        return $this->registrationSteps([$registration], $question)[0];
    }

    /**
     * A pass's own steps for each of some registrations at one place and moment: the registration stands
     * and is not refunded, the class names the place, the moment is in a window, the address at an area,
     * and the instructor where the place waits (EVT-34, EVT-35). Whether the place is an outside door is
     * asked at most once, and whether an instructor was there is read once for all that wait.
     *
     * @param  list<RegistrationAccess>  $registrations
     * @return list<AccessResult> In the order given.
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
            if ($registration->heldParts !== [] && $place !== null) {
                $chain ??= array_map(static fn (Area $area): int => $area->id, ($question->chain ?? self::chainOf($place))->areas);
            }
            $spans = self::spansFor($registration, $registration->heldParts === [] ? [] : ($chain ?? []));
            if ($registration->sessionCanceled || $registration->state !== RegistrationState::Confirmed) {
                $answers[$index] = AccessResult::registrationCanceled($registration->sessionCanceled);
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
     * Step 4 by a member's registration where the membership does not allow (EVT-36): a registration that
     * passes a pass's own steps lets the person in; where none does, the address comes before the instructor,
     * and the membership's refusal stands where no registration stopped at either.
     *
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

    /** Whether a registration's class names the place exactly, a tool on its tools or an area on its areas; nowhere is named by none. */
    private static function names(RegistrationAccess $registration, Tool|Area|null $place): bool
    {
        return match (true) {
            $place instanceof Tool => array_key_exists($place->id, $registration->access->tools),
            $place instanceof Area => in_array($place->id, $registration->access->areaKeys, true),
            default => false,
        };
    }

    /**
     * The spans a registration's class holds a place for (EVT-25), by the one rule of {@see HeldParts}.
     *
     * @param  list<int>  $chainKeys  The row keys of the place's chain; empty where the class names no areas, or at no place.
     * @return list<TimeSpan>
     */
    private static function spansFor(RegistrationAccess $registration, array $chainKeys): array
    {
        return HeldParts::spans($registration->span, $registration->heldParts, $chainKeys);
    }

    /**
     * When the first window after a moment opens.
     *
     * @param  list<TimeSpan>  $spans  The spans the class holds the place for.
     * @return ?\DateTimeImmutable Null where every window has closed.
     */
    private static function nextOpening(RegistrationAccess $registration, array $spans, \DateTimeImmutable $at): ?\DateTimeImmutable
    {
        $next = null;
        foreach ($spans as $span) {
            $opens = self::opens($registration, $span->start);
            if ($opens > $at && ($next === null || $opens < $next)) {
                $next = $opens;
            }
        }

        return $next;
    }

    /** When the window of a class, or of a part of it, opens, so long before its start. */
    private static function opens(RegistrationAccess $registration, \DateTimeImmutable $start): \DateTimeImmutable
    {
        return $start->modify('-'.$registration->access->startsBeforeSeconds.' seconds');
    }

    /**
     * When the window that counts at a moment opened: of the spans whose windows hold it, the one that
     * opened first.
     *
     * @param  list<TimeSpan>  $spans  The spans the class holds the place for.
     * @return ?\DateTimeImmutable Null where no window holds it.
     */
    private static function windowAt(RegistrationAccess $registration, array $spans, \DateTimeImmutable $at): ?\DateTimeImmutable
    {
        $found = null;
        foreach ($spans as $span) {
            $opens = self::opens($registration, $span->start);
            if ($opens <= $at && $at < self::closes($registration, $span->end) && ($found === null || $opens < $found)) {
                $found = $opens;
            }
        }

        return $found;
    }

    /** When the window of a class, or of a part of it, closes: so long after its end, that moment not included. */
    private static function closes(RegistrationAccess $registration, \DateTimeImmutable $end): \DateTimeImmutable
    {
        return $end->modify('+'.$registration->access->endsAfterSeconds.' seconds');
    }

    /**
     * Whether an instructor of the class checked the registration in while a window at the place holds the
     * moment, the check-in made inside the window of the class itself and never of its part, so a check-in
     * at the start of the class counts at a tool held for a later part, and an early one does not count
     * (EVT-9, EVT-34).
     *
     * @param  list<TimeSpan>  $spans  The spans the class holds the place for.
     */
    private static function checkedInByInstructor(RegistrationAccess $registration, array $spans, \DateTimeImmutable $at): bool
    {
        $checkedInAt = $registration->instructorCheckIn;
        if ($checkedInAt === null) {
            return false;
        }
        $holds = array_filter($spans, static fn (TimeSpan $span): bool => self::opens($registration, $span->start) <= $at && $at < self::closes($registration, $span->end)) !== [];
        $opens = self::opens($registration, $registration->span->start);

        return $holds && $opens <= $checkedInAt && $checkedInAt <= $at;
    }

    /**
     * Whether an instructor of each of some registrations' classes was let in at the place inside its window
     * (EVT-34): the last moment each instructor was present is read in one statement over the window that
     * opened first, and each registration counts an instructor of its own class whose last moment is at or
     * after its own window opened. The span is cut to whole seconds, rounding toward the moment, so a check
     * before an opening is never read.
     *
     * @param  list<RegistrationAccess>  $registrations  Those that wait.
     * @param  list<\DateTimeImmutable>  $opens  When each one's window opened, in the same order.
     * @return list<bool> In the order given.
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
