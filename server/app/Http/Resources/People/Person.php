<?php

declare(strict_types=1);

namespace App\Http\Resources\People;

use App\Contracts\PersonRecordSight;
use App\Contracts\RowAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Contract\StringFormat;
use App\Enums\Memberships\Standing;
use App\Enums\People\PersonInclude;
use App\Enums\People\PhotoSource;
use App\Enums\People\ProfileFieldVisibility;
use App\Enums\People\StatedAge;
use App\Http\Resources\Directory\ProfileFieldValue;
use App\Http\Resources\Ledger\LedgerBalance;
use App\Http\Resources\Memberships\Membership;
use App\Http\Resources\Memberships\PlanSummary;
use App\Http\Resources\Referrals\ReferralCounts;
use App\Http\Resources\Referrals\ReferredBy;
use App\Http\Resources\Roles\GivenRole;
use App\Http\Resources\Roles\PersonSummary;
use App\Services\People\PersonViews;
use App\Support\Api\SeenBeyondClass;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Derived;
use App\Support\Contract\Format;
use App\Support\Contract\IncludeDependent;
use App\Support\Contract\ReadAlone;
use App\Support\Contract\ShownWith;
use App\Support\Includes\Included;
use App\Support\People\PersonView;
use App\Support\People\PersonWhole;
use App\Support\People\ReachablePoint;
use App\Support\Permissions\GivenRoleView;
use App\Support\PublicId;

/**
 * A person, as the API gives it (docs/design.md MEM-1, SEC-10, PRM-15, R581, R585): one operation's
 * answer for every caller, carrying only the fields whose visibility class the caller may see for this
 * person, so every field but the id and the display name can be absent. The age, whether they are under 18, the standing with its plan and
 * paid-through day, whether the person works at a channel, whether they may be texted, whether they
 * have given a photo and what they owe are derived when read.
 *
 * The fields read alone ({@see ReadAlone}) are given by the person's own read and by every answer that
 * gives the record as its read does, and a row of the list of people leaves them out: their values of the
 * organization's fields, their household, their memberships not ended, their warning for a missed class,
 * their roles and their balance. A
 * row is built without them, so each is null here where it was not read: in a row, and for a class the
 * caller does not see of the person ({@see PersonWhole}). What the answer holds is each one's `@var`. An
 * instructor whose student the person is sees their name, whether they gave a photo and, read alone, their
 * private photo's record, and nothing else by that (EVT-1); one who may set a field a course lists for
 * them is given, read alone, that field's present value and no other field of its class.
 */
final readonly class Person implements PersonRecordSight, RowAnswer
{
    /** @var PublicId The person's one stable id (SSO-12). */
    #[Visibility(VisibilityClass::Name)] #[AlwaysPresent]
    public PublicId $id;

    /** @var string The name other people see: a copy of the legal name until the person changes it. */
    #[Visibility(VisibilityClass::Name)] #[AlwaysPresent]
    public string $displayName;

    /** @var string The name as the person's government ID shows it, used on agreements, invoices and receipts. */
    #[Visibility(VisibilityClass::Profile)] #[SeenBeyondClass('Also given, on the read of the person alone, to a caller who may record their ID check (members.identityCheck.record), as the check accepts the legal name.')]
    public string $legalName;

    /** @var bool Whether an ID check accepted the legal name. Once it has, only an admin who may correct names changes it. Derived (MEM-13). */
    #[Visibility(VisibilityClass::Profile)] #[Derived]
    public bool $legalNameLocked;

    /** @var ?string The address messages are sent to. It need not be the sign-in address. */
    #[Visibility(VisibilityClass::Profile)] #[Format(StringFormat::Email)]
    public ?string $email;

    /** @var bool Whether the address messages are sent to is known to be the person's: it is their sign-in address, it was confirmed by the link sent to it, or the import brought it. False where there is none. While it is false, messages to it leave out what the person typed and are capped for the day, and a new link can be asked for (sendEmailConfirmationLink, SEC-14). */
    #[Visibility(VisibilityClass::Profile)] #[Derived]
    public bool $emailConfirmed;

    /** @var ?string Their phone number. */
    #[Visibility(VisibilityClass::Profile)]
    public ?string $phone;

    /** @var ?PostalAddress Where they live. */
    #[Visibility(VisibilityClass::Profile)]
    public ?PostalAddress $postalAddress;

    /** @var ?EmergencyContact Who to call in an emergency. */
    #[Visibility(VisibilityClass::Profile)] #[SeenBeyondClass('Also given, on the read of the person alone, to an instructor whose student the person is through a course that lists it among the fields its instructors may set, and who may set it (members.courseField.set within that course).')]
    public ?EmergencyContact $emergencyContact;

    /** @var list<ContactPoint> Each way the person can be reached and whether it works. Derived. */
    #[Visibility(VisibilityClass::Profile)] #[Derived]
    public array $contactPoints;

    /** @var list<Guardian> The guardians on record for this person while they are under 18, with each one's contact details (AGE-8, D186). Other people's details, worked out at each read. */
    #[Visibility(VisibilityClass::Profile)] #[Derived]
    public array $guardians;

    /** @var list<PersonSummary> The children under 18 this person is a guardian of. */
    #[Visibility(VisibilityClass::Profile)]
    public array $guardianOf;

    /** @var bool True while the import source is in charge of this person's contact details, which are then read-only here (MIG-25). */
    #[Visibility(VisibilityClass::Profile)] #[Derived]
    public bool $inChargeElsewhere;

    /** @var ?\DateTimeInterface When the import source last brought this person's details: the end of the last run that read them. Null while no import source is in charge of them, or none has brought them yet (MIG-29). */
    #[Visibility(VisibilityClass::Profile)] #[Derived]
    public ?\DateTimeInterface $importedAt;

    // Of the class the photo's purpose declares (PersonPhotos::purpose()), so it is given to exactly those
    // whom readPersonPhoto gives the picture, and its value is the directory's rule of who has one.
    /** @var bool Whether the person has given a photo, the one readPersonPhoto gives. */
    #[Visibility(VisibilityClass::Profile)] #[SeenBeyondClass('Also given to an instructor whose student the person is (the relationship student), as a roster shows it.')]
    public bool $hasPhoto;

    /** @var ?\DateTimeInterface When the photo the person gave that is on file now was kept, so a photo kept in place of another is a change of the person; null where they gave none. */
    #[Visibility(VisibilityClass::Profile)] #[SeenBeyondClass('Also given to an instructor whose student the person is (the relationship student), as a roster shows it.')]
    public ?\DateTimeInterface $photoKeptAt;

    /** @var ?PhotoSource Where the picture readPersonPhoto gives comes from: `upload`, the photo the person gave, which removePersonPhoto removes; `gravatar`, their Gravatar, which the server looked up and keeps while they gave none, `useGravatar` and the setting `gravatarEnabled` are on. Null where they have no picture. */
    #[Visibility(VisibilityClass::Profile)] #[SeenBeyondClass('Also given to an instructor whose student the person is (the relationship student), as a roster shows it.')]
    public ?PhotoSource $photoSource;

    /** @var bool Whether the person's Gravatar is looked up and shown where they gave no photo: on until they switch it off, and changed by changePerson. Off, or with the setting `gravatarEnabled` off, no Gravatar is given and what was kept is removed. */
    #[Visibility(VisibilityClass::Profile)]
    public bool $useGravatar;

    /** @var ?string The day of birth. */
    #[Visibility(VisibilityClass::Age)] #[Format(StringFormat::Date)] #[SeenBeyondClass('Also given, on the read of the person alone, to an instructor whose student the person is through a course that lists it among the fields its instructors may set, and who may set it (members.courseField.set within that course).')]
    public ?string $dateOfBirth;

    /** @var ?StatedAge The age saved where no date of birth is known, the answer given at onboarding: `adult` or `under18`. Null where none was saved. A date of birth, where one is on record, is read in its place (AGR-8, MEM-22). */
    #[Visibility(VisibilityClass::Age)]
    public ?StatedAge $statedAge;

    /** @var ?bool Whether the person is under 18 now, so a parent or guardian signs an agreement with them: by the date of birth, else the age saved (`statedAge`), else the age band a plan added them as (AGR-8, MEM-22). Null where none of the three is on record, so nothing says how old they are. Derived when read. */
    #[Visibility(VisibilityClass::Age)] #[Derived]
    public ?bool $under18;

    /** @var ?string The email address the person signs in with. It is theirs alone. Null where the person has no sign-in (MEM-20). */
    #[Visibility(VisibilityClass::SignIn)] #[Format(StringFormat::Email)]
    public ?string $signInAddress;

    /** @var bool Whether the person has a second factor set up. */
    #[Visibility(VisibilityClass::SignIn)] #[Derived]
    public bool $secondFactorSetUp;

    // Of the class the person sees of themselves and an admin who looks people up sees of anyone, so it
    // is given to exactly those whom readPersonPrivatePhoto gives the picture.
    /** @var ?PrivatePhoto The private photo on record: when it was taken and by whom; null where there is none. */
    #[Visibility(VisibilityClass::SignIn)] #[SeenBeyondClass('Also given, on the read of the person alone, to an instructor whose student the person is (the relationship student), as a roster shows it, and to a caller who may set it (members.privatePhoto.set for the person).')]
    public ?PrivatePhoto $privatePhoto;

    /** @var ?PublicId The household the person is in. */
    #[Visibility(VisibilityClass::Account)]
    public ?PublicId $householdId;

    /** @var bool Whether the person is suspended now. */
    #[Visibility(VisibilityClass::Account)]
    public bool $suspended;

    /** @var ?Standing Where the person stands now: the best standing of the memberships that cover them, as holder or through their household, and suspended while they are. Null where no membership covers them. Derived (MEM-6). */
    #[Visibility(VisibilityClass::Account)] #[Derived]
    public ?Standing $standing;

    /** @var ?PlanSummary The plan of the membership the standing comes from. Null where no membership covers them. Derived (ADM-1, MEM-6). */
    #[Visibility(VisibilityClass::Account)] #[Derived]
    public ?PlanSummary $plan;

    /** @var ?string The last day that membership is paid for, by its periods' latest corrections and its end. Null where no membership covers them, or none is paid for yet. Derived (MEM-6). */
    #[Visibility(VisibilityClass::Account)] #[Format(StringFormat::Date)] #[Derived]
    public ?string $paidThrough;

    /** @var ?\DateTimeInterface When the block from registering for missed classes that holds now ends, from which moment they can register again; null where none holds (EVT-21). Registrations they hold stay theirs. Derived. */
    #[Visibility(VisibilityClass::Account)] #[Derived]
    public ?\DateTimeInterface $registrationBlockedUntil;

    /** @var ?string Their referral code, which a member hands on with its link (setReferralCode makes it); null until they asked for one. Derived (REF-1). */
    #[Visibility(VisibilityClass::Account)] #[Derived]
    public ?string $referralCode;

    /** @var ?ReferralCounts How many of the referrals they made stand each way now, worked out at each read (REF-4). */
    #[Visibility(VisibilityClass::Account)] #[Derived]
    public ?ReferralCounts $referrals;

    /** @var ?ReferredBy The referral they joined by, with the member who referred them and where it stands now, worked out at each read; null where they joined by none (REF-1, REF-4). */
    #[Visibility(VisibilityClass::Account)] #[ShownWith(Permission::MembersMembershipList, countsAsUse: false)] #[Derived]
    public ?ReferredBy $referredBy;

    /** @var ?Suspension The suspension that holds now. */
    #[Visibility(VisibilityClass::Admin)]
    public ?Suspension $suspension;

    /** @var \DateTimeInterface When the record was made. */
    #[Visibility(VisibilityClass::Admin)]
    public \DateTimeInterface $createdAt;

    /** @var \DateTimeInterface When it last changed. */
    #[Visibility(VisibilityClass::Admin)]
    public \DateTimeInterface $updatedAt;

    /** @var list<UntiedChatAccount> The chat accounts an admin untied from the person by hand, each by transport: the match by email never ties one to them again, and tying it by hand (tieChatAccount) clears that. Of the class of the record of their messages. */
    #[Visibility(VisibilityClass::Messages)]
    public array $untiedChatAccounts;

    /** @var list<ProfileFieldValue> Their values of the fields the organization defines that are seen wherever the person's name is, of fields in use, in the fields' key order (MEM-13). */
    #[Visibility(VisibilityClass::Name)] #[ReadAlone]
    public ?array $nameFields;

    /** @var list<ProfileFieldValue> Their values of the fields the organization defines that are seen as their contact details are, in the fields' key order. */
    #[Visibility(VisibilityClass::Profile)] #[ReadAlone] #[SeenBeyondClass('Also given, on the read of the person alone, to an instructor whose student the person is through a course that lists one of these fields among the fields its instructors may set, and who may set it (members.courseField.set within that course): then it holds the values of the fields so listed alone.')]
    public ?array $profileFields;

    /** @var list<ProfileFieldValue> Their values of the fields the organization defines that only admins who record for their own work see, in the fields' key order. */
    #[Visibility(VisibilityClass::Admin)] #[ReadAlone] #[SeenBeyondClass('Also given, on the read of the person alone, to an instructor whose student the person is through a course that lists one of these fields among the fields its instructors may set, and who may set it (members.courseField.set within that course): then it holds the values of the fields so listed alone.')]
    public ?array $adminFields;

    /** @var bool Whether a text may be sent to them now: their consent stands at their own confirmed number, under the wording in force (MSG-9). What they consented to is the text consent's own read. */
    #[Visibility(VisibilityClass::Profile)] #[Derived]
    public bool $mayBeTexted;

    /** @var ?Household The household they are in, with its payer, the people on it whose name the caller may see and the plan its account is on, worked out at each read from the household and other people's records. Null where they are in none. */
    #[Visibility(VisibilityClass::Account)] #[ReadAlone] #[Derived]
    public ?Household $household;

    /** @var list<Membership> The memberships that cover them and have not ended, as holder or through their household, the newest first. Every one they ever held is the list of their memberships (listPersonMemberships). */
    #[Visibility(VisibilityClass::Account)] #[ReadAlone] #[Derived]
    public ?array $memberships;

    /** @var list<GivenRole> The roles they hold now, oldest first (PRM-4, PRM-8). A role's powers never work through a member's own token, which still sees them here. */
    #[Visibility(VisibilityClass::Roles)] #[ReadAlone]
    public ?array $roles;

    /** @var ?NoShowWarning Their warning for a missed class: the first counted no-show of the no-show policy's ladder that they, or their guardian, have not acknowledged yet (acknowledgeNoShow). Null for none. It holds nothing back (EVT-21). */
    #[Visibility(VisibilityClass::Account)] #[ReadAlone] #[Derived]
    public ?NoShowWarning $noShowWarning;

    /** @var LedgerBalance What they owe, what of it is overdue and what they have in credit, added up from the ledger when read (PAY-5, PAY-32). Worked out only for a caller who sees their money. */
    #[Visibility(VisibilityClass::Money)] #[ReadAlone] #[Derived]
    public ?LedgerBalance $balance;

    /** @var ?PersonCourseFields Which of the fields the course the read named lists the caller may set for the person now (EVT-1, MEM-13), the answer setPersonCourseFields and setPersonPrivatePhoto keep to. Worked out at each read; null where the read named no course. */
    #[Visibility(VisibilityClass::Name)] #[ReadAlone] #[Derived]
    public ?PersonCourseFields $courseFields;

    /** @var array<string, object> Each include asked for and given, under its name: the first page of its list, in that list's own answer (R577). Given only by a read that sent `include`, and empty where none was given. */
    #[Visibility(VisibilityClass::Name)] #[IncludeDependent(PersonInclude::class)]
    public ?array $included;

    /** @var list<PersonInclude> Every include this caller may be given for this person, asked for or not, one that waits among them (R579). Given only by a read that sent `include`. */
    #[Visibility(VisibilityClass::Name)] #[IncludeDependent(PersonInclude::class)]
    public ?array $includable;

    /** @var list<PersonInclude> The includes asked for that are held back until the caller confirms it is them: by the second factor while their roles' powers are not live, or by a reauthentication (R579). Given only by a read that sent `include`. */
    #[Visibility(VisibilityClass::Name)] #[IncludeDependent(PersonInclude::class)]
    public ?array $includeWaiting;

    /** Whether this answer was made as a row of the list of people, written without its fields read alone. */
    private bool $row;

    /** @var ?list<VisibilityClass> The classes the caller sees of the person, read with a page of people; null where the writer asks. */
    private ?array $classesSeen;

    /** @var list<string> The fields given beyond their class to this caller. */
    private array $seenBeyondClass;

    /**
     * The answer for a person as read: whole where the view was read whole, and as a row of a list
     * otherwise, the fields read alone then null.
     *
     * @param  PersonView  $view  The person with what is read about them.
     * @param  ?Included  $included  What the read gives beside the record for the includes named; null where the call sent no `include`.
     * @param  bool  $row  Whether it is answered alone as a row of the list of people ({@see self::row()}).
     * @param  ?PersonCourseFields  $courseFields  What the caller may set of the person through the course the read named; null where it named none.
     */
    public function __construct(PersonView $view, ?Included $included = null, bool $row = false, ?PersonCourseFields $courseFields = null)
    {
        $this->row = $row;
        $this->classesSeen = $view->classesSeen;
        $this->seenBeyondClass = $view->seenBeyondClass;
        $person = $view->person;
        $this->id = $person->publicId();
        $this->displayName = $person->display_name;
        $this->legalName = $person->legal_name;
        $this->legalNameLocked = $view->legalNameLocked;
        $this->email = $view->email;
        $this->emailConfirmed = $view->emailConfirmed;
        $this->phone = $view->phone;
        $this->postalAddress = PostalAddress::of($person->postalAddress());
        $this->emergencyContact = EmergencyContact::of($person->emergencyContact());
        $this->contactPoints = array_map(static fn (ReachablePoint $point): ContactPoint => ContactPoint::of($point), $view->reachablePoints);
        $this->guardians = array_map(Guardian::of(...), $view->guardians);
        $this->guardianOf = array_map(PersonSummary::of(...), $view->guardianOf);
        $this->inChargeElsewhere = $view->inChargeElsewhere;
        $this->importedAt = $view->importedAt;
        $this->hasPhoto = $view->hasPhoto;
        $this->photoKeptAt = $view->photoKeptAt;
        $this->photoSource = $view->photoSource;
        $this->useGravatar = $person->use_gravatar;
        $this->dateOfBirth = $person->date_of_birth;
        $this->statedAge = $person->statedAge();
        $this->under18 = $view->under18;
        $this->signInAddress = $view->signInAddress;
        $this->secondFactorSetUp = $view->secondFactorSetUp;
        $this->privatePhoto = PrivatePhoto::of($view->privatePhoto);
        $this->householdId = $view->householdId;
        $this->suspended = $view->suspension !== null;
        $this->standing = $view->standing;
        $this->plan = $view->plan === null ? null : PlanSummary::of($view->plan);
        $this->paidThrough = $view->paidThrough;
        $this->registrationBlockedUntil = $view->registrationBlockedUntil;
        $this->referralCode = $view->referrals?->code;
        $this->referrals = $view->referrals === null ? null : ReferralCounts::of($view->referrals);
        $this->referredBy = ReferredBy::of($view->referrals);
        $this->suspension = Suspension::of($view->suspension, $view->suspendedBy, $view->suspendedByIntegrationKeyId);
        $this->createdAt = $person->created_at;
        $this->updatedAt = $person->updated_at;
        $this->untiedChatAccounts = array_map(UntiedChatAccount::of(...), $view->untiedChatAccounts);
        $this->mayBeTexted = $view->mayBeTexted;
        $whole = $view->whole;
        $values = [ProfileFieldVisibility::Name->value => [], ProfileFieldVisibility::Profile->value => [], ProfileFieldVisibility::Admin->value => []];
        foreach ($whole === null ? [] : $whole->profileValues as [$field, $value]) {
            // A value of a class not seen is given only where a course the caller teaches the person in lists its field.
            if ($whole !== null && $whole->givesValueOf($field)) {
                $values[$field->visibility->value][] = new ProfileFieldValue($field->key, $field->name, $value->value);
            }
        }
        $this->nameFields = $whole?->givesValuesOf(ProfileFieldVisibility::Name) === true ? $values[ProfileFieldVisibility::Name->value] : null;
        $this->profileFields = $whole?->givesValuesOf(ProfileFieldVisibility::Profile) === true ? $values[ProfileFieldVisibility::Profile->value] : null;
        $this->adminFields = $whole?->givesValuesOf(ProfileFieldVisibility::Admin) === true ? $values[ProfileFieldVisibility::Admin->value] : null;
        $household = $whole?->household;
        $payer = $whole?->householdPayer;
        $this->household = $whole === null || $household === null || $payer === null ? null : Household::of($household->publicId(), $payer, $whole->householdPeople, $whole->householdPlan, $person);
        $this->memberships = $whole?->has(VisibilityClass::Account) === true ? array_map(Membership::of(...), $whole->memberships) : null;
        $this->roles = $whole?->has(VisibilityClass::Roles) === true ? array_map(static fn (GivenRoleView $held): GivenRole => GivenRole::of($held, $whole->nameable), $whole->roles) : null;
        $this->noShowWarning = NoShowWarning::of($whole?->noShowWarning);
        $this->balance = $whole?->balance === null ? null : LedgerBalance::of($whole->balance);
        $this->courseFields = $courseFields;
        $this->included = $included?->values;
        /** @var ?list<PersonInclude> $includable */
        $includable = $included?->includable;
        $this->includable = $includable;
        /** @var ?list<PersonInclude> $waiting */
        $waiting = $included?->waiting;
        $this->includeWaiting = $waiting;
    }

    /**
     * The answer for a person as read.
     *
     * @param  PersonView  $view  The person with what is read about them.
     * @param  ?Included  $included  What the read gives beside the record for the includes named; null where the call sent no `include`.
     * @param  ?PersonCourseFields  $courseFields  What the caller may set of the person through the course the read named; null where it named none.
     */
    public static function of(PersonView $view, ?Included $included = null, ?PersonCourseFields $courseFields = null): self
    {
        return new self($view, $included, false, $courseFields);
    }

    /**
     * The answer for a person as a row of the list of people gives them, answered alone: the same fields
     * that row has for this caller, and none read alone.
     *
     * @param  PersonView  $view  The person as a row of a list reads them ({@see PersonViews::many()}).
     *
     * @throws \InvalidArgumentException For a view read whole.
     */
    public static function row(PersonView $view): self
    {
        if ($view->whole !== null) {
            throw new \InvalidArgumentException('A row is made of a view read as a row of a list.');
        }

        return new self($view, null, true);
    }

    /**
     * Whether this answer was made as a row of the list of people.
     */
    #[\Override]
    public function isRow(): bool
    {
        return $this->row;
    }

    /**
     * The classes the caller sees of the person, where they were read with a page of people.
     *
     * @return ?list<VisibilityClass>
     */
    #[\Override]
    public function classesSeen(): ?array
    {
        return $this->classesSeen;
    }

    /**
     * The fields given to the caller beyond their class.
     *
     * @return list<string>
     */
    #[\Override]
    public function seenBeyondClass(): array
    {
        return $this->seenBeyondClass;
    }

    /**
     * The person.
     */
    #[\Override]
    public function belongsTo(): PublicId
    {
        return $this->id;
    }
}
