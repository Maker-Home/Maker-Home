<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\Memberships\MembershipStandings;
use App\Contracts\NoShows\RegistrationBlocks;
use App\Contracts\Notifications\DoNotSend;
use App\Contracts\Notifications\TextConsents;
use App\Contracts\People\ChatAccounts;
use App\Contracts\People\ContactDetailsCharge;
use App\Contracts\People\Guardianships;
use App\Contracts\People\Households;
use App\Contracts\People\Minors;
use App\Contracts\People\PersonPhotoFiles;
use App\Contracts\People\PersonRecords;
use App\Contracts\People\SecondFactorStates;
use App\Contracts\People\SignInAddresses;
use App\Contracts\People\Suspensions;
use App\Contracts\PermissionAnswer;
use App\Contracts\Permissions\CourseFieldDecider;
use App\Contracts\Permissions\RecordReach;
use App\Contracts\Permissions\StudentReach;
use App\Contracts\Permissions\VisibleClassesOfMany;
use App\Contracts\Referrals\PersonReferrals;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Courses\InstructorEditableField;
use App\Enums\Notifications\Channel;
use App\Enums\People\ProfileFieldVisibility;
use App\Models\Memberships\Plan;
use App\Models\People\ContactPoint;
use App\Models\People\Person;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Memberships\MembershipPlans;
use App\Support\Api\Caller;
use App\Support\Memberships\PersonStanding;
use App\Support\People\AgeOnRecord;
use App\Support\People\GivenPhoto;
use App\Support\People\GuardianView;
use App\Support\People\PersonView;
use App\Support\People\PersonWhole;
use App\Support\People\PrivatePhotoView;
use App\Support\People\ReachablePoint;
use App\Support\Permissions\CourseFieldReach;
use App\Support\Referrals\PersonReferralFacts;
use Psr\Clock\ClockInterface;

/**
 * Reads together what an answer says about a person (docs/design.md MEM-1, MEM-13, SEC-10), for one
 * caller. Which of its fields leave is the answer writer's, by each field's visibility class; what is
 * read here is only which other people the answer names: a guardian, a child or a household's person
 * is named only to a caller who may see that person's name, as the permission function says. Each
 * guardian comes with the ways to reach them, which leave only to a caller who may see the guardian's
 * contact details, their child among them (D186).
 *
 * The ways to reach a person are the address messages go to by email and their chat accounts. The
 * sign-in address is not among them, since it is of another visibility class, and a phone number is no
 * channel a message travels on, so it stands as a field of its own. Whether the email address works is
 * the do-not-send list's answer, which every send obeys (MSG-6); the reason stored on the point is
 * read only where the list has none.
 *
 * A person's standing is derived as it is read, by the memberships part's one answer (MEM-6): the best
 * of the memberships that cover them, as holder or through their household, and suspended while they
 * are; with it, the plan and the paid-through day of the membership it comes from, read from the same
 * facts and never stored. Whether they leave is the visibility class `account`, the class of the
 * person's memberships. A page of a list reads its plans in one read, and whether each person may be
 * texted in one read of the consents. Until when a block from registering holds (EVT-21) is of the same
 * class, and a page reads it in one statement for everyone on it. Whether a person is under 18 is the one rule's answer
 * (AGR-8), read for a page in at most one statement. Whether a person's legal name is locked
 * is derived from the checks on record (MEM-13), and a page reads it in one statement too. When and by
 * whom each private photo was taken is read for a page in two statements: the photos, and the people
 * who took them. Whether a person has given a photo is read for a page in one statement, by the rule the
 * directory follows ({@see PersonPhotoFiles::givenHolders()}); who is told it is the answer writer's, by
 * the class the photo's purpose declares.
 *
 * A person's referral code, the counts of the referrals they made and the referral they joined by are of
 * the class `account` too, and a page reads them for everyone on it in a fixed number of statements
 * ({@see PersonReferrals}).
 *
 * One person read alone is read whole: with what a row of a list leaves out ({@see PersonWholeFields}).
 *
 * What a person's answer gives beyond the classes the caller sees is read here too (EVT-1): to an
 * instructor whose student the person is, whether they gave a photo, and read alone the record of their
 * private photo; and read alone, the legal name to a caller who may record the person's ID check, which
 * accepts it (MEM-18); and read alone, the record of their private photo to a caller who may set it, for
 * every person or through a course that lists it (MEM-13); and read alone, to an instructor who may set a
 * field a course lists for the person, that field's value and nothing else of its class (EVT-1). A page reads the classes its caller sees of each person in one pass, with whose
 * instructor the caller is, and reads nothing more of a person whose name alone the caller sees, so such a
 * page costs the same however many people it holds.
 */
final readonly class PersonViews
{
    /**
     * @param  PersonRecords  $people  The contact points.
     * @param  SignInAddresses  $signIns  The sign-in address.
     * @param  Guardianships  $guardianships  Guardians and the children they answer for.
     * @param  Households  $households  The household.
     * @param  Suspensions  $suspensions  The suspension that holds.
     * @param  ChatAccounts  $chatAccounts  Accounts at chat transports.
     * @param  SecondFactorStates  $secondFactors  Whether a second factor is set up.
     * @param  ContactDetailsCharge  $charge  Whether the import source is in charge, and when it last brought the person.
     * @param  PermissionAnswer  $permissions  Whose names the caller may see.
     * @param  DoNotSend  $doNotSend  Whether the email address may be sent to.
     * @param  MembershipStandings  $standings  Where the person stands now.
     * @param  TextConsents  $consents  Whether the person may be texted now.
     * @param  PersonWholeFields  $wholeFields  What a person's own read says beyond a row.
     * @param  VisibleClassesOfMany  $many  Whose names the caller may see, of many people at once.
     * @param  MembershipPlans  $plans  The plan a membership is on today.
     * @param  RegistrationBlocks  $blocks  The blocks from registering that hold now.
     * @param  ClockInterface  $clock  The time now.
     * @param  LegalNameLocks  $locks  Whose legal names are locked.
     * @param  PersonPrivatePhotos  $privatePhotos  When and by whom each private photo was taken.
     * @param  Minors  $minors  Whether a person is under 18, the one place it is decided.
     * @param  IntegrationKeyService  $keys  The integration key that suspended a person, where a key did.
     * @param  PersonPhotoFiles  $photos  Who has given a photo.
     * @param  StudentReach  $students  Whose instructor the caller is, who is given what a roster shows of them.
     * @param  CourseFieldDecider  $courseFields  Which fields a course the caller teaches the person in lets them set, and so read.
     * @param  RecordReach  $reach  Whether the caller may set the private photo, asked without counting as a use.
     * @param  PersonReferrals  $referrals  Their referral code, the counts of the referrals they made and the referral they joined by.
     */
    public function __construct(
        private PersonRecords $people,
        private SignInAddresses $signIns,
        private Guardianships $guardianships,
        private Households $households,
        private Suspensions $suspensions,
        private ChatAccounts $chatAccounts,
        private SecondFactorStates $secondFactors,
        private ContactDetailsCharge $charge,
        private PermissionAnswer $permissions,
        private DoNotSend $doNotSend,
        private MembershipStandings $standings,
        private TextConsents $consents,
        private PersonWholeFields $wholeFields,
        private VisibleClassesOfMany $many,
        private MembershipPlans $plans,
        private RegistrationBlocks $blocks,
        private ClockInterface $clock,
        private LegalNameLocks $locks,
        private PersonPrivatePhotos $privatePhotos,
        private Minors $minors,
        private IntegrationKeyService $keys,
        private PersonPhotoFiles $photos,
        private StudentReach $students,
        private CourseFieldDecider $courseFields,
        private RecordReach $reach,
        private PersonReferrals $referrals,
    ) {}

    /**
     * Everything about one person, for a caller, whole: what their own read and every answer that gives
     * the record as its read does say.
     *
     * @param  Person  $person  The person.
     * @param  Caller  $caller  Who is asking.
     */
    public function of(Person $person, Caller $caller): PersonView
    {
        $standing = $this->standings->personNow($person);

        $phone = $this->people->phone($person);

        $visible = $this->permissions->visibleClasses($caller, $person->publicId());
        // Whether the person is the caller's student is asked only where it could give a field the caller does not see anyway.
        $asStudent = ! (in_array(VisibilityClass::Profile, $visible, true) && in_array(VisibilityClass::SignIn, $visible, true));
        $beyond = $asStudent && $this->students->studentsAmong($caller, [$person]) !== [] ? ['hasPhoto', 'photoKeptAt', 'photoSource', 'privatePhoto'] : [];
        // Asked only of a caller who does not see the legal name anyway, so a read stamps no role as used for it.
        if (! in_array(VisibilityClass::Profile, $visible, true)
            && $this->permissions->forRecord($caller, Permission::MembersIdentityCheckRecord, $person) === true) {
            $beyond[] = 'legalName';
        }
        // Whoever may set the private photo is told whether one is on record, so nobody is offered to set one over a photo they cannot see; asked only where it is not given anyway, and without stamping a role as used or noting a course, since working out what to show is no use.
        if (! in_array(VisibilityClass::SignIn, $visible, true) && ! in_array('privatePhoto', $beyond, true)
            && $this->reach->forRecordUnstamped($caller, Permission::MembersPrivatePhotoSet, $person) === true) {
            $beyond[] = 'privatePhoto';
        }
        // A field a course the caller teaches the person in lists is given alone, and nothing else of its class (EVT-1).
        $unseen = array_filter([VisibilityClass::Age, VisibilityClass::Profile, VisibilityClass::Admin], static fn (VisibilityClass $class): bool => ! in_array($class, $visible, true));
        $listed = $unseen !== [] ? $this->courseFields->courseFields($caller, $person) : CourseFieldReach::none();
        if ($listed->gives(InstructorEditableField::DateOfBirth) && ! in_array(VisibilityClass::Age, $visible, true)) {
            $beyond[] = 'dateOfBirth';
        }
        if ($listed->gives(InstructorEditableField::EmergencyContact) && ! in_array(VisibilityClass::Profile, $visible, true)) {
            $beyond[] = 'emergencyContact';
        }
        $whole = $this->wholeFields->of($person, $caller, $listed->profileFieldKeys());
        foreach ($whole->listed as $field) {
            $beyond[] = match ($field->visibility) {
                ProfileFieldVisibility::Name => 'nameFields',
                ProfileFieldVisibility::Profile => 'profileFields',
                ProfileFieldVisibility::Admin => 'adminFields',
            };
        }

        return $this->built($person, $caller, $standing, $standing->membership === null ? null : $this->plans->now($standing->membership), $phone, $this->consents->mayBeTexted([$person], [$person->id => $phone])[$person->id] ?? false, $whole, $this->blockedUntil([$person])[$person->id] ?? null, $this->locks->isLocked($person), $this->privatePhotos->viewsOf([$person->id])[$person->id] ?? null, $this->under18($this->minors->ageOnRecord($person)), $this->photos->givenPhotos([$person->id])[$person->id] ?? null, null, $beyond, $this->referrals->factsOf([$person->id])[$person->id] ?? null);
    }

    /**
     * Everything about each of some people, for a caller, in their order: a page of a list, with
     * everyone's standing derived in one pass (MEM-6), and as rows, without what a person's own read
     * alone says.
     *
     * @param  list<Person>  $people  The people.
     * @param  Caller  $caller  Who is asking.
     * @return list<PersonView>
     */
    public function many(array $people, Caller $caller): array
    {
        $standings = $this->standings->peopleStandingsNow($people);
        $memberships = [];
        foreach ($standings as $standing) {
            if ($standing->membership !== null) {
                $memberships[$standing->membership->id] = $standing->membership;
            }
        }
        $plans = $this->plans->plansNow(array_values($memberships));
        $seen = $people === [] ? [] : $this->many->visibleClassesOfMany($caller, $people);
        // A person the caller sees nothing of but the name, as an instructor sees a student, is read no further.
        $nameOnly = static fn (Person $person): bool => array_diff(array_map(static fn (VisibilityClass $class): string => $class->value, $seen[$person->public_id] ?? []), [VisibilityClass::Name->value]) === [];
        $phones = [];
        foreach ($people as $person) {
            $phones[$person->id] = $nameOnly($person) ? null : $this->people->phone($person);
        }
        $textable = $this->consents->mayBeTexted($people, $phones);
        $blocked = $this->blockedUntil($people);
        $keys = array_map(static fn (Person $person): int => $person->id, $people);
        $locked = $this->locks->lockedOf($keys);
        $photos = $this->privatePhotos->viewsOf($keys);
        $given = $this->photos->givenPhotos($keys);
        $ages = $this->minors->agesOnRecord($people);
        $students = $people === [] ? [] : array_flip($this->students->studentsAmong($caller, $people));
        $referrals = $this->referrals->factsOf($keys);

        return array_map(function (Person $person) use ($caller, $standings, $plans, $phones, $textable, $blocked, $locked, $photos, $given, $ages, $seen, $students, $nameOnly, $referrals): PersonView {
            $standing = $standings[$person->id] ?? new PersonStanding(null, null);
            $membershipKey = $standing->membership?->id;
            $beyond = isset($students[$person->id]) ? ['hasPhoto', 'photoKeptAt', 'photoSource'] : [];
            if ($nameOnly($person)) {
                return new PersonView($person, null, null, [], [], [], false, null, null, false, null, null, null, $standing->standing, $this->under18($ages[$person->id]), hasPhoto: isset($given[$person->id]), classesSeen: $seen[$person->public_id] ?? [], seenBeyondClass: $beyond, photoKeptAt: ($given[$person->id] ?? null)?->keptAt, photoSource: ($given[$person->id] ?? null)?->source);
            }

            return $this->built($person, $caller, $standing, $membershipKey === null ? null : ($plans[$membershipKey] ?? null), $phones[$person->id], $textable[$person->id] ?? false, null, $blocked[$person->id] ?? null, isset($locked[$person->id]), $photos[$person->id] ?? null, $this->under18($ages[$person->id]), $given[$person->id] ?? null, $seen[$person->public_id] ?? [], $beyond, $referrals[$person->id] ?? null);
        }, $people);
    }

    /**
     * Whether a person is under 18 now, by what is on record of their age, as {@see Minors} answers it;
     * null where nothing on record says how old they are: no date of birth, no age saved and no age band
     * a plan added them as.
     *
     * @param  AgeOnRecord  $age  What is on record of their age.
     */
    private function under18(AgeOnRecord $age): ?bool
    {
        return $age->isKnown() ? $this->minors->isUnder18On($age, $this->clock->now()) : null;
    }

    /**
     * When the block from registering that holds now ends, for each of some people, read in one statement.
     *
     * @param  list<Person>  $people  The people.
     * @return array<int, \DateTimeImmutable> By the people's row keys; anyone no block holds for is left out.
     */
    private function blockedUntil(array $people): array
    {
        $until = [];
        foreach ($this->blocks->holdingOf(array_map(static fn (Person $person): int => $person->id, $people), $this->clock->now()) as $key => $block) {
            if ($block->ends_at !== null) {
                $until[$key] = $block->ends_at->toDateTimeImmutable();
            }
        }

        return $until;
    }

    /**
     * Everything about one person, for a caller, with their standing as derived.
     *
     * @param  Person  $person  The person.
     * @param  Caller  $caller  Who is asking.
     * @param  PersonStanding  $standing  Where they stand now, with the membership it comes from.
     * @param  ?Plan  $plan  That membership's plan; null where none covers them.
     * @param  ?ContactPoint  $phone  Their number for messages; null for none.
     * @param  bool  $mayBeTexted  Whether they may be texted now.
     * @param  ?PersonWhole  $whole  What their own read says beyond a row; null for a row.
     * @param  ?\DateTimeImmutable  $blockedUntil  When the block from registering that holds now ends; null where none holds.
     * @param  bool  $legalNameLocked  Whether an ID check accepted their legal name.
     * @param  ?PrivatePhotoView  $privatePhoto  Their private photo on record; null where there is none.
     * @param  ?bool  $under18  Whether they are under 18 now; null where nothing says how old they are.
     * @param  ?GivenPhoto  $photo  The picture they are shown by, the photo they gave or their Gravatar; null where they have none.
     * @param  ?list<VisibilityClass>  $classesSeen  The classes the caller sees of them, read with a page; null where the answer writer asks.
     * @param  list<string>  $seenBeyondClass  The fields the caller is given beyond their class.
     * @param  ?PersonReferralFacts  $referrals  What their record says of their referrals; null where it was not read.
     */
    private function built(Person $person, Caller $caller, PersonStanding $standing, ?Plan $plan, ?ContactPoint $phone, bool $mayBeTexted, ?PersonWhole $whole, ?\DateTimeImmutable $blockedUntil, bool $legalNameLocked, ?PrivatePhotoView $privatePhoto, ?bool $under18, ?GivenPhoto $photo, ?array $classesSeen, array $seenBeyondClass, ?PersonReferralFacts $referrals): PersonView
    {
        $email = $this->people->email($person);
        $points = [];
        if ($email !== null) {
            $points[] = new ReachablePoint(Channel::Email, null, null, $email->value, $this->doNotSend->reasonFor($email->value) ?? $email->not_working_reason, null);
        }
        $suspension = $this->suspensions->current($person);
        $suspendedBy = $suspension?->suspended_by_person_id === null ? null : Person::query()->whereKey($suspension->suspended_by_person_id)->first();

        return new PersonView(
            $person,
            $email?->value,
            $phone?->value,
            [...$points, ...$this->chatAccounts->of($person)],
            array_map(fn (Person $guardian): GuardianView => new GuardianView($guardian, $this->people->email($guardian)?->value, $this->people->phone($guardian)?->value), $this->nameable($this->guardianships->guardiansOf($person), $caller)),
            $this->nameable($this->guardianships->childrenOf($person), $caller),
            $this->charge->isInChargeElsewhere($person),
            $this->charge->lastBroughtAt($person),
            $this->signIns->of($person)?->value,
            $this->secondFactors->isSetUp($person),
            $this->households->of($person)?->publicId(),
            $suspension,
            $suspendedBy,
            $standing->standing,
            $under18,
            $email !== null && ($email->for_sign_in || $email->confirmed_at !== null),
            $this->chatAccounts->untiedOf($person),
            $plan,
            $standing->membership === null ? null : $standing->paidThrough,
            $mayBeTexted,
            $whole,
            $blockedUntil,
            $legalNameLocked,
            $privatePhoto,
            $this->keys->publicIdOf($suspension?->suspended_by_integration_key_id),
            $photo !== null,
            $classesSeen,
            $seenBeyondClass,
            $photo?->keptAt,
            $referrals,
            $photo?->source,
        );
    }

    /**
     * The people of a list whose name the caller may see, in its order, asked of them all at once.
     *
     * @param  list<Person>  $people  The people.
     * @param  Caller  $caller  Who is asking.
     * @return list<Person>
     */
    public function nameable(array $people, Caller $caller): array
    {
        if ($people === []) {
            return [];
        }
        $classes = $this->many->visibleClassesOfMany($caller, $people);

        return array_values(array_filter($people, static fn (Person $person): bool => in_array(VisibilityClass::Name, $classes[$person->public_id] ?? [], true)));
    }

    /**
     * Whether the caller may see a person's name.
     *
     * @param  Person  $person  The person.
     * @param  Caller  $caller  Who is asking.
     */
    public function mayName(Person $person, Caller $caller): bool
    {
        return in_array(VisibilityClass::Name, $this->permissions->visibleClasses($caller, $person->publicId()), true);
    }
}
