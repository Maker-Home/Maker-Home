<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\Authorizer;
use App\Contracts\Memberships\MembershipStatuses;
use App\Contracts\NoShows\RegistrationBlocks;
use App\Contracts\Notifications\SuppressionList;
use App\Contracts\Notifications\TextConsents;
use App\Contracts\People\ChatAccounts;
use App\Contracts\People\ContactDetailsOwnership;
use App\Contracts\People\GuardianshipRepository;
use App\Contracts\People\HouseholdRepository;
use App\Contracts\People\Minors;
use App\Contracts\People\PersonPhotoFiles;
use App\Contracts\People\PersonRepository;
use App\Contracts\People\SecondFactorStates;
use App\Contracts\People\SignInAddressRepository;
use App\Contracts\People\SuspensionRepository;
use App\Contracts\Permissions\BatchVisibility;
use App\Contracts\Permissions\CourseFieldDecider;
use App\Contracts\Permissions\RecordAuthorization;
use App\Contracts\Permissions\StudentAuthorization;
use App\Contracts\Referrals\PersonReferrals;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Courses\InstructorEditableField;
use App\Enums\Notifications\Channel;
use App\Enums\People\ProfileFieldVisibility;
use App\Models\Memberships\Plan;
use App\Models\People\ContactPoint;
use App\Models\People\Person;
use App\Models\People\Suspension;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Memberships\MembershipPlans;
use App\Services\Permissions\MentionPhotos;
use App\Services\Permissions\PersonMentions;
use App\Services\Permissions\PersonReads;
use App\Support\Api\Caller;
use App\Support\Files\PictureAddresses;
use App\Support\Memberships\PersonStatus;
use App\Support\People\AgeOnRecord;
use App\Support\People\GivenPhoto;
use App\Support\People\GuardianView;
use App\Support\People\PersonRowDetails;
use App\Support\People\PersonView;
use App\Support\People\PersonWhole;
use App\Support\People\PrivatePhotoView;
use App\Support\People\ReachablePoint;
use App\Support\Permissions\CourseFieldAccess;
use App\Support\Referrals\PersonReferralDetails;
use Psr\Clock\ClockInterface;

/**
 * Reads together what an answer says about a person (docs/design.md MEM-1, MEM-13, SEC-10), for one
 * caller. Which of its fields leave is the answer writer's, by each field's visibility class; what is
 * read here is only which other people the answer names: a guardian, a child or a household's person
 * is a reference, given as every reference to a person is ({@see PersonMentions}). Each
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
 * who took them. The picture a person is shown by is read for a page in one statement
 * ({@see PersonPhotoFiles::getGivenPhotos()}) and given as the address of its read ({@see PictureAddresses});
 * who is told it is the answer writer's, by the class the photo's purpose declares.
 *
 * A person's referral code, the counts of the referrals they made and the referral they joined by are of
 * the class `account` too, and a page reads them for everyone on it in a fixed number of statements
 * ({@see PersonReferrals}).
 *
 * The rest of what a row says (the ways to reach the person and whether each works, their guardians and
 * children, whether an import source is in charge of them, their sign-in, second factor, household and the
 * suspension that holds now, with who made it) is read for a whole page at once, each fact in a fixed
 * number of statements ({@see PersonRowDetails}), so a page costs the same however many people it holds.
 *
 * One person read alone is read whole: with what a row of a list leaves out ({@see PersonWholeFields}).
 *
 * What a person's answer gives beyond the classes the caller sees is read here too (EVT-1): to an
 * instructor whose student the person is, whether they gave a photo, and read alone the record of their
 * private photo; and read alone, the legal name to a caller who may record the person's ID check, which
 * accepts it (MEM-18); and read alone, the record of their private photo to a caller who may set it, for
 * every person or through a course that lists it (MEM-13); and read alone, to an instructor who may set a
 * field a course lists for the person, that field's value and nothing else of its class (EVT-1). A page reads the classes its caller sees of each person in one pass, with whose
 * instructor the caller is, and reads nothing more of a person the caller sees no class of, so such a
 * page costs the same however many people it holds.
 */
final readonly class PersonViews
{
    /**
     * @param  PersonRepository  $people  The contact points.
     * @param  SignInAddressRepository  $signIns  The sign-in address.
     * @param  GuardianshipRepository  $guardianships  Guardians and the children they answer for.
     * @param  HouseholdRepository  $households  The household.
     * @param  SuspensionRepository  $suspensions  The suspension that holds.
     * @param  ChatAccounts  $chatAccounts  Accounts at chat transports.
     * @param  SecondFactorStates  $secondFactors  Whether a second factor is set up.
     * @param  ContactDetailsOwnership  $charge  Whether the import source is in charge, and when it last brought the person.
     * @param  Authorizer  $permissions  Which classes of a person's fields the caller sees.
     * @param  SuppressionList  $doNotSend  Whether the email address may be sent to.
     * @param  MembershipStatuses  $statuses  Where the person stands now.
     * @param  TextConsents  $consents  Whether the person may be texted now.
     * @param  PersonWholeFields  $wholeFields  What a person's own read says beyond a row.
     * @param  BatchVisibility  $many  Which classes of each person's fields the caller sees, of a page at once.
     * @param  MembershipPlans  $plans  The plan a membership is on today.
     * @param  RegistrationBlocks  $blocks  The blocks from registering that hold now.
     * @param  ClockInterface  $clock  The time now.
     * @param  LegalNameLocks  $locks  Whose legal names are locked.
     * @param  PersonPrivatePhotos  $privatePhotos  When and by whom each private photo was taken.
     * @param  Minors  $minors  Whether a person is under 18, the one place it is decided.
     * @param  IntegrationKeyService  $keys  The integration key that suspended a person, where a key did.
     * @param  PersonPhotoFiles  $photos  Who has given a photo.
     * @param  StudentAuthorization  $students  Whose instructor the caller is, who is given what a roster shows of them.
     * @param  CourseFieldDecider  $courseFields  Which fields a course the caller teaches the person in lets them set, and so read.
     * @param  RecordAuthorization  $authorization  Whether the caller may set the private photo, asked without counting as a use.
     * @param  PersonReferrals  $referrals  Their referral code, the counts of the referrals they made and the referral they joined by.
     * @param  PersonReads  $reads  Whether the caller may address a person, or read one whole.
     * @param  PersonMentions  $mentions  Whose mentions the caller is given: the guardians and children a row names.
     * @param  PictureAddresses  $addresses  The address of each picture.
     * @param  MentionPhotos  $pictures  Whom the caller is given each picture of, as readPersonPhoto answers.
     */
    public function __construct(
        private PersonRepository $people,
        private SignInAddressRepository $signIns,
        private GuardianshipRepository $guardianships,
        private HouseholdRepository $households,
        private SuspensionRepository $suspensions,
        private ChatAccounts $chatAccounts,
        private SecondFactorStates $secondFactors,
        private ContactDetailsOwnership $charge,
        private Authorizer $permissions,
        private SuppressionList $doNotSend,
        private MembershipStatuses $statuses,
        private TextConsents $consents,
        private PersonWholeFields $wholeFields,
        private BatchVisibility $many,
        private MembershipPlans $plans,
        private RegistrationBlocks $blocks,
        private ClockInterface $clock,
        private LegalNameLocks $locks,
        private PersonPrivatePhotos $privatePhotos,
        private Minors $minors,
        private IntegrationKeyService $keys,
        private PersonPhotoFiles $photos,
        private StudentAuthorization $students,
        private CourseFieldDecider $courseFields,
        private RecordAuthorization $authorization,
        private PersonReferrals $referrals,
        private PersonReads $reads,
        private PersonMentions $mentions,
        private PictureAddresses $addresses,
        private MentionPhotos $pictures,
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
        $status = $this->statuses->getStatusNow($person);

        $under18 = $this->under18($this->minors->getAgeOnRecord($person));
        $details = $this->getDetails([$person], $under18 === true ? [$person] : [], $caller)[$person->id];
        $phone = $details->phone;

        $visible = $this->permissions->visibleClasses($caller, $person->publicId());
        // Whether the person is the caller's student is asked only where it could give a field the caller does not see anyway.
        $asStudent = ! (in_array(VisibilityClass::Profile, $visible, true) && in_array(VisibilityClass::Private, $visible, true));
        $beyond = $asStudent && $this->students->listStudentsAmong($caller, [$person]) !== [] ? ['photoUrl', 'privatePhoto'] : [];
        // Asked only of a caller who does not see the legal name anyway, so a read stamps no role as used for it.
        if (! in_array(VisibilityClass::Profile, $visible, true)
            && $this->permissions->checkRecord($caller, Permission::MembersIdentityCheckCreate, $person) === true) {
            $beyond[] = 'legalName';
        }
        // Whoever may set the private photo is told whether one is on record, so nobody is offered to set one over a photo they cannot see; asked only where it is not given anyway, and without stamping a role as used or noting a course, since working out what to show is no use.
        if (! in_array(VisibilityClass::Private, $visible, true) && ! in_array('privatePhoto', $beyond, true)
            && $this->authorization->checkRecordUnstamped($caller, Permission::MembersPrivatePhotoEdit, $person) === true) {
            $beyond[] = 'privatePhoto';
        }
        // A field a course the caller teaches the person in lists is given alone, and nothing else of its class (EVT-1).
        $unseen = array_filter([VisibilityClass::Private, VisibilityClass::Profile, VisibilityClass::Admin], static fn (VisibilityClass $class): bool => ! in_array($class, $visible, true));
        $listed = $unseen !== [] ? $this->courseFields->getCourseFieldAccess($caller, $person) : CourseFieldAccess::none();
        if ($listed->isGranted(InstructorEditableField::DateOfBirth) && ! in_array(VisibilityClass::Private, $visible, true)) {
            $beyond[] = 'dateOfBirth';
        }
        if ($listed->isGranted(InstructorEditableField::EmergencyContact) && ! in_array(VisibilityClass::Profile, $visible, true)) {
            $beyond[] = 'emergencyContact';
        }
        $whole = $this->wholeFields->of($person, $caller, $listed->profileFieldKeys());
        foreach ($whole->listed as $field) {
            $beyond[] = match ($field->visibility) {
                ProfileFieldVisibility::Profile => 'profileFields',
                ProfileFieldVisibility::Admin => 'adminFields',
            };
        }

        // The photo's address is given exactly where readPersonPhoto gives the picture.
        $withheld = $this->pictures->picturesGiven($caller, [$person], [$person->public_id => $visible]) === [] ? ['photoUrl'] : [];

        return $this->built($person, $status, $status->membership === null ? null : $this->plans->now($status->membership), $details, $this->consents->canBeTextedByPerson([$person], [$person->id => $phone])[$person->id] ?? false, $whole, $this->blockedUntil([$person])[$person->id] ?? null, $this->locks->isLocked($person), $this->privatePhotos->viewsOf([$person->id])[$person->id] ?? null, $under18, $this->photos->getGivenPhotos([$person->id])[$person->id] ?? null, null, $beyond, $this->referrals->getSummariesByPerson([$person->id])[$person->id] ?? null, $withheld);
    }

    /**
     * Everything about each of some people, for a caller, in their order: a page of a list, with
     * everyone's standing derived in one pass (MEM-6), and as rows, without what a person's own read
     * alone says.
     *
     * @param  list<Person>  $people  The people.
     * @param  Caller  $caller  Who is asking.
     * @param  ?\DateTimeImmutable  $at  The moment their standing is shown at, the one their list judged it at; now when null.
     * @return list<PersonView>
     */
    public function many(array $people, Caller $caller, ?\DateTimeImmutable $at = null): array
    {
        $statuses = $at === null ? $this->statuses->getPersonStatusesNow($people) : $this->statuses->getPersonStatusesAt($people, $at);
        $memberships = [];
        foreach ($statuses as $status) {
            if ($status->membership !== null) {
                $memberships[$status->membership->id] = $status->membership;
            }
        }
        $plans = $this->plans->plansNow(array_values($memberships));
        $seen = $people === [] ? [] : $this->many->listVisibleClasses($caller, $people);
        // Each row is checked against its caller as it is written: the people are not read again to do it.
        $this->reads->known($people);
        // A person the caller sees nothing private of, as an instructor sees a student, is read no further.
        $nameOnly = static fn (Person $person): bool => ($seen[$person->public_id] ?? []) === [];
        // What a row says beyond the name is read for the page at once, of the people it is read of.
        $ages = $this->minors->getAgesOnRecordByPerson($people);
        $read = array_values(array_filter($people, static fn (Person $person): bool => ! $nameOnly($person)));
        $details = $this->getDetails($read, array_values(array_filter($read, fn (Person $person): bool => $this->under18($ages[$person->id]) === true)), $caller);
        $phones = [];
        foreach ($people as $person) {
            $phones[$person->id] = ($details[$person->id] ?? null)?->phone;
        }
        $textable = $this->consents->canBeTextedByPerson($people, $phones);
        $blocked = $this->blockedUntil($people);
        $keys = array_map(static fn (Person $person): int => $person->id, $people);
        $locked = $this->locks->lockedOf($keys);
        $photos = $this->privatePhotos->viewsOf($keys);
        $given = $this->photos->getGivenPhotos($keys);
        $students = $people === [] ? [] : array_flip($this->students->listStudentsAmong($caller, $people));
        $referrals = $this->referrals->getSummariesByPerson($keys);
        $pictured = $this->pictures->picturesGiven($caller, $people, $seen);

        return array_map(function (Person $person) use ($statuses, $plans, $details, $textable, $blocked, $locked, $photos, $given, $ages, $seen, $students, $nameOnly, $referrals, $pictured): PersonView {
            $status = $statuses[$person->id] ?? new PersonStatus(null, null);
            $membershipKey = $status->membership?->id;
            $beyond = isset($students[$person->id]) ? ['photoUrl'] : [];
            $withheld = isset($pictured[$person->id]) ? [] : ['photoUrl'];
            if ($nameOnly($person)) {
                return new PersonView($person, null, null, [], [], [], false, null, null, false, null, null, null, $status->standing, $this->under18($ages[$person->id]), photoUrl: $this->photoUrl($person, $given[$person->id] ?? null), visibleClasses: $seen[$person->public_id] ?? [], visibleOutsideClass: $beyond, withheldInClass: $withheld);
            }

            return $this->built($person, $status, $membershipKey === null ? null : ($plans[$membershipKey] ?? null), $details[$person->id], $textable[$person->id] ?? false, null, $blocked[$person->id] ?? null, isset($locked[$person->id]), $photos[$person->id] ?? null, $this->under18($ages[$person->id]), $given[$person->id] ?? null, $seen[$person->public_id] ?? [], $beyond, $referrals[$person->id] ?? null, $withheld);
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
        return $age->isKnown() ? $this->minors->isUnder18OnDate($age, $this->clock->now()) : null;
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
        foreach ($this->blocks->getActiveAt(array_map(static fn (Person $person): int => $person->id, $people), $this->clock->now()) as $key => $block) {
            if ($block->ends_at !== null) {
                $until[$key] = $block->ends_at->toDateTimeImmutable();
            }
        }

        return $until;
    }

    /**
     * What an answer says of each of some people beyond their standing, for a caller, each fact read once
     * for all of them: the ways to reach them, their guardians and children whose mention the caller is
     * given, whether an import source is in charge of them, their sign-in, second factor, household and the
     * suspension that holds now.
     *
     * @param  list<Person>  $people  The people.
     * @param  list<Person>  $minors  Those of them under 18 now, as their page read it: the only ones who have guardians to name.
     * @param  Caller  $caller  Who is asking.
     * @return array<int, PersonRowDetails> By the people's row keys.
     */
    private function getDetails(array $people, array $minors, Caller $caller): array
    {
        if ($people === []) {
            return [];
        }
        $messageEmails = $this->people->getMessageEmailsByPerson($people);
        $sentTo = $this->people->getEmailsByPerson($people);
        $phones = $this->people->getPhonesByPerson($people);
        $reasons = $this->doNotSend->getReasons(array_values(array_map(static fn (ContactPoint $point): string => $point->value, $sentTo)));
        $chatAccounts = $this->chatAccounts->getAccountsByPerson($people);
        $untied = $this->chatAccounts->getUnlinkedAccountsByPerson($people);
        $guardians = $this->guardianships->getGuardiansByPerson($minors);
        $children = $this->guardianships->getChildrenByGuardian($people);
        $related = [];
        foreach ([...array_merge([], ...array_values($guardians)), ...array_merge([], ...array_values($children))] as $one) {
            $related[$one->id] = $one;
        }
        $given = array_flip(array_map(static fn (Person $one): int => $one->id, $this->mentions->givenAmong(array_values($related), $caller)));
        $named = static fn (array $some): array => array_values(array_filter($some, static fn (Person $one): bool => isset($given[$one->id])));
        $shownRelated = array_values(array_filter($related, static fn (Person $one): bool => isset($given[$one->id])));
        $guardianEmails = $this->people->getEmailsByPerson($shownRelated);
        $guardianPhones = $this->people->getPhonesByPerson($shownRelated);
        $charge = $this->charge->getManagedExternallyByPerson($people);
        $signIns = $this->signIns->getByPerson($people);
        $secondFactors = $this->secondFactors->listSetUp($people);
        $households = $this->households->getByPerson($people);
        $suspensions = $this->suspensions->getCurrentByPerson($people);
        $suspenderKeys = array_values(array_unique(array_filter(array_map(static fn (Suspension $suspension): ?int => $suspension->suspended_by_person_id, $suspensions), static fn (?int $key): bool => $key !== null)));
        $suspenders = $suspenderKeys === [] ? [] : Person::query()->whereKey($suspenderKeys)->get()->keyBy('id')->all();
        $keys = $this->keys->referencesOf(array_values(array_map(static fn (Suspension $suspension): ?int => $suspension->suspended_by_integration_key_id, $suspensions)));

        $details = [];
        foreach ($people as $person) {
            $email = $sentTo[$person->id] ?? null;
            $points = $email === null ? [] : [new ReachablePoint(Channel::Email, null, null, $email->value, $reasons[mb_strtolower($email->value)] ?? $email->not_working_reason, null)];
            $suspension = $suspensions[$person->id] ?? null;
            $details[$person->id] = new PersonRowDetails(
                $messageEmails[$person->id] ?? null,
                $email,
                $phones[$person->id] ?? null,
                [...$points, ...($chatAccounts[$person->id] ?? [])],
                $untied[$person->id] ?? [],
                array_map(static fn (Person $guardian): GuardianView => new GuardianView($guardian, ($guardianEmails[$guardian->id] ?? null)?->value, ($guardianPhones[$guardian->id] ?? null)?->value), $named($guardians[$person->id] ?? [])),
                $named($children[$person->id] ?? []),
                array_key_exists($person->id, $charge),
                $charge[$person->id] ?? null,
                $signIns[$person->id] ?? null,
                isset($secondFactors[$person->id]),
                $households[$person->id] ?? null,
                $suspension,
                $suspension?->suspended_by_person_id === null ? null : ($suspenders[$suspension->suspended_by_person_id] ?? null),
                $suspension?->suspended_by_integration_key_id === null ? null : ($keys[$suspension->suspended_by_integration_key_id] ?? null),
            );
        }

        return $details;
    }

    /**
     * Everything about one person, for a caller, with their standing as derived.
     *
     * @param  Person  $person  The person.
     * @param  PersonStatus  $status  Where they stand now, with the membership it comes from.
     * @param  ?Plan  $plan  That membership's plan; null where none covers them.
     * @param  PersonRowDetails  $details  What the answer says of them beyond their standing, read with the page.
     * @param  bool  $mayBeTexted  Whether they may be texted now.
     * @param  ?PersonWhole  $whole  What their own read says beyond a row; null for a row.
     * @param  ?\DateTimeImmutable  $blockedUntil  When the block from registering that holds now ends; null where none holds.
     * @param  bool  $legalNameLocked  Whether an ID check accepted their legal name.
     * @param  ?PrivatePhotoView  $privatePhoto  Their private photo on record; null where there is none.
     * @param  ?bool  $under18  Whether they are under 18 now; null where nothing says how old they are.
     * @param  ?GivenPhoto  $photo  The picture they are shown by, the photo they gave or their Gravatar; null where they have none.
     * @param  ?list<VisibilityClass>  $visibleClasses  The classes the caller sees of them, read with a page; null where the answer writer asks.
     * @param  list<string>  $visibleOutsideClass  The fields the caller is given beyond their class.
     * @param  ?PersonReferralDetails  $referrals  What their record says of their referrals; null where it was not read.
     * @param  list<string>  $withheldInClass  The fields of a class the caller sees that are left out for them all the same.
     */
    private function built(Person $person, PersonStatus $status, ?Plan $plan, PersonRowDetails $details, bool $mayBeTexted, ?PersonWhole $whole, ?\DateTimeImmutable $blockedUntil, bool $legalNameLocked, ?PrivatePhotoView $privatePhoto, ?bool $under18, ?GivenPhoto $photo, ?array $visibleClasses, array $visibleOutsideClass, ?PersonReferralDetails $referrals, array $withheldInClass = []): PersonView
    {
        $email = $details->messageEmail;

        return new PersonView(
            $person,
            $email?->value,
            $details->phone?->value,
            $details->chatAccounts,
            $details->guardians,
            $details->children,
            $details->inChargeElsewhere,
            $details->lastBroughtAt,
            $details->signIn?->value,
            $details->secondFactorSetUp,
            $details->household?->publicId(),
            $details->suspension,
            $details->suspendedBy,
            $status->standing,
            $under18,
            $email !== null && ($email->for_sign_in || $email->confirmed_at !== null),
            $details->untiedChatAccounts,
            $plan,
            $status->membership === null ? null : $status->paidThrough,
            $mayBeTexted,
            $whole,
            $blockedUntil,
            $legalNameLocked,
            $privatePhoto?->withUrl($this->addresses->ofPrivatePhoto($person->publicId(), $privatePhoto->takenAt)),
            $details->suspendedByKey,
            $this->photoUrl($person, $photo),
            $visibleClasses,
            $visibleOutsideClass,
            $referrals,
            $withheldInClass,
        );
    }

    /**
     * The address of the picture a person is shown by, or null where they have none.
     *
     * @param  Person  $person  The person.
     * @param  ?GivenPhoto  $photo  Their picture; null for none.
     */
    private function photoUrl(Person $person, ?GivenPhoto $photo): ?string
    {
        return $photo === null ? null : $this->addresses->ofPerson($person->publicId(), $photo->keptAt);
    }

    /**
     * The people of a list the caller reaches as the list of people does, in its order ({@see PersonReads}): a
     * list that gives people whole, such as the possible duplicates of a person, keeps to them.
     *
     * @param  list<Person>  $people  The people.
     * @param  Caller  $caller  Who is asking.
     * @return list<Person>
     */
    public function reachable(array $people, Caller $caller): array
    {
        return array_values(array_filter($people, fn (Person $person): bool => $this->reads->isAuthorized($caller, $person)));
    }

    /**
     * Whether the caller may address a person a call names ({@see PersonReads}).
     *
     * @param  Person  $person  The person.
     * @param  Caller  $caller  Who is asking.
     */
    public function mayAddress(Person $person, Caller $caller): bool
    {
        return $this->reads->isAuthorized($caller, $person);
    }
}
