<?php

declare(strict_types=1);

namespace App\Http\Resources\People;

use App\Contracts\PersonRecordVisibility;
use App\Contracts\ReadAsWhole;
use App\Contracts\RowResource;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Contract\StringFormat;
use App\Enums\Memberships\MembershipStatus;
use App\Enums\People\PersonInclude;
use App\Enums\People\ProfileFieldVisibility;
use App\Enums\People\StatedAge;
use App\Http\Resources\Ledger\LedgerBalance;
use App\Http\Resources\Memberships\Membership;
use App\Http\Resources\Reference;
use App\Http\Resources\Referrals\ReferralCode;
use App\Http\Resources\Referrals\ReferralCounts;
use App\Http\Resources\Referrals\ReferredBy;
use App\Http\Resources\Roles\RoleGrant;
use App\Services\People\PersonViews;
use App\Support\Api\Visibility;
use App\Support\Api\VisibleOutsideClass;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\AtMost;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\Format;
use App\Support\Contract\IncludeDependent;
use App\Support\Contract\ReadAlone;
use App\Support\Contract\References;
use App\Support\Contract\ShownWith;
use App\Support\Includes\Included;
use App\Support\People\PersonView;
use App\Support\People\PersonWhole;
use App\Support\People\ReachablePoint;
use App\Support\Permissions\RoleGrantView;
use App\Support\PublicId;

/**
 * A person, as the API gives it (MEM-1, SEC-10, PRM-15): one operation's
 * answer for every caller, carrying only the fields whose visibility class the caller may see for this
 * person, so every field but the id and the display name can be absent. The age, whether they are under 18, the status with its plan and
 * paid-through day, whether the person works at a channel, whether they may be texted, whether they
 * have given a photo and what they owe are derived when read.
 *
 * The fields read alone ({@see ReadAlone}) are given by the person's own read and by every answer that
 * gives the record as its read does, and a row of the list of people leaves them out: their values of the
 * organization's fields, their household, their memberships not ended, their warning for a missed session,
 * their roles and their balance. A
 * row is made without them, so each is null here when not read: in a row, and for a class the
 * caller does not see of the person ({@see PersonWhole}). What the answer holds is each one's `@var`. An
 * instructor whose student the person is sees their record, whether they gave a photo and, read alone, their
 * private photo's record, and nothing else by that (EVT-1); one who may set a field a program lists for
 * them is given, read alone, that field's present value and no other field of its class.
 */
#[Example(['id' => 'Bs5kD8tL', 'displayName' => 'Sam Member', 'legalName' => 'Sample Q. Member', 'legalNameLocked' => false, 'email' => 'member@example.org', 'emailConfirmed' => true, 'phone' => '+1 813 555 0142', 'inChargeElsewhere' => false, 'importedAt' => null, 'photoUrl' => 'https://server.example.org/api/v1/people/Bs5kD8tL/photo?v=3f9a1c2b7d4e5f60', 'useGravatar' => true, 'dateOfBirth' => '1988-06-14', 'statedAge' => null, 'under18' => false, 'signInAddress' => 'member@example.org', 'secondFactorSetUp' => true, 'householdId' => null, 'suspended' => false, 'status' => 'good', 'paidThrough' => '2030-06-14', 'registrationBlockedUntil' => null, 'createdAt' => '2030-01-15T14:05:00Z', 'updatedAt' => '2030-03-02T19:40:00Z', 'mayBeTexted' => false, 'includable' => ['messages', 'note', 'registrations'], 'includeWaiting' => []])]
final readonly class Person implements PersonRecordVisibility, ReadAsWhole, RowResource
{
    /** @var PublicId The person's one stable id (SSO-12). */
    #[AlwaysPresent]
    public PublicId $id;

    /** @var string The name other people see: a copy of the legal name until the person changes it. */
    #[AlwaysPresent]
    public string $displayName;

    /** @var string The name as the person's government ID shows it, used on agreements, invoices and receipts. */
    #[Visibility(VisibilityClass::Profile)] #[VisibleOutsideClass('Also given, on the read of the person alone, to a caller who may record their ID check (members.identityCheck.create), as the check accepts the legal name.')]
    public string $legalName;

    /** @var bool Whether an ID check accepted the legal name. Once it has, only an admin who may correct names changes it. Derived (MEM-13). */
    #[Visibility(VisibilityClass::Profile)] #[Derived]
    public bool $legalNameLocked;

    /** @var ?string The email address the person set for their messages. For a person who signs in it is their sign-in address unless they added a separate address for messages, which takes their messages once the link sent to it confirms it (`emailConfirmed`); until then their messages still go to the sign-in address. For a person with no sign-in it is the address messages go to. Null where there is none. */
    #[Visibility(VisibilityClass::Profile)] #[Format(StringFormat::Email)]
    public ?string $email;

    /** @var bool Whether `email` is known to be the person's: it is their sign-in address, it was confirmed by the link sent to it, or the import brought it. False where there is none. While it is false a new link can be asked for (sendEmailConfirmationLink, SEC-14). For a person who signs in, the address is sent only that link meanwhile, and their messages go to their sign-in address; for a person with no sign-in, messages to it are capped for the day. */
    #[Visibility(VisibilityClass::Profile)] #[Derived]
    public bool $emailConfirmed;

    /** @var ?string Their phone number. */
    #[Visibility(VisibilityClass::Profile)]
    public ?string $phone;

    /** @var ?PostalAddress Where they live. */
    #[Visibility(VisibilityClass::Profile)]
    public ?PostalAddress $postalAddress;

    /** @var ?EmergencyContact Who to call in an emergency. */
    #[Visibility(VisibilityClass::Profile)] #[VisibleOutsideClass('Also given, on the read of the person alone, to an instructor whose student the person is through a program that lists it among the fields its instructors may set, and who may set it (members.programField.edit within that program).')]
    public ?EmergencyContact $emergencyContact;

    /** @var list<ContactPoint> Each way the person can be reached and whether it works. Derived. */
    #[Visibility(VisibilityClass::Profile)] #[Derived]
    public array $contactPoints;

    /** @var list<Guardian> The guardians on record for this person while they are under 18, with each one's contact details (AGE-8). Other people's details, worked out at each read. */
    #[Visibility(VisibilityClass::Profile)] #[Derived] #[AtMost(AtMost::MOST_IN_RECORD)]
    public array $guardians;

    /** @var list<Reference> The children under 18 this person is a guardian of. */
    #[Visibility(VisibilityClass::Profile)]
    #[References('person')]
    #[AtMost(AtMost::MOST_IN_RECORD)]
    public array $guardianOf;

    /** @var bool True while the import source is in charge of this person's contact details, which are then read-only here (MIG-25). */
    #[Visibility(VisibilityClass::Profile)] #[Derived]
    public bool $inChargeElsewhere;

    /** @var ?\DateTimeInterface When the import source last brought this person's details: the end of the last run that read them. Null while no import source is in charge of them, or none has brought them yet (MIG-29). */
    #[Visibility(VisibilityClass::Profile)] #[Derived]
    public ?\DateTimeInterface $importedAt;

    // Of the class the photo's purpose declares (PersonPhotos::purpose()), so it is given to exactly those
    // whom readPersonPhoto gives the picture.
    /** @var ?string The address of the picture the person is shown by, the photo they gave or their Gravatar: readPersonPhoto for the person on this server, whose query changes when the picture does, so a changed picture is a new address and a change of the person. Null where they have none. */
    #[Visibility(VisibilityClass::Profile)] #[Format(StringFormat::Uri)] #[VisibleOutsideClass('Also given to an instructor whose student the person is (the relationship student), as a roster shows it.')]
    public ?string $photoUrl;

    /** @var bool Whether the person's Gravatar is looked up and shown where they gave no photo: on until they switch it off, and changed by changePerson. Off, or with the setting `gravatarEnabled` off, no Gravatar is given and what was kept is removed. */
    #[Visibility(VisibilityClass::Profile)]
    public bool $useGravatar;

    /** @var ?string The day of birth. */
    #[Visibility(VisibilityClass::Private)] #[Format(StringFormat::Date)] #[VisibleOutsideClass('Also given, on the read of the person alone, to an instructor whose student the person is through a program that lists it among the fields its instructors may set, and who may set it (members.programField.edit within that program).')]
    public ?string $dateOfBirth;

    /** @var ?StatedAge The age saved where no date of birth is known, the answer given at onboarding: `adult` or `under18`. Null where none was saved. A date of birth, where one is on record, is read in its place (AGR-8, MEM-22). */
    #[Visibility(VisibilityClass::Private)]
    public ?StatedAge $statedAge;

    /** @var ?bool Whether the person is under 18 now, so a parent or guardian signs an agreement with them: by the date of birth, else the age saved (`statedAge`), else the age band a plan added them as (AGR-8, MEM-22). Null where none of the three is on record, so nothing says how old they are. Derived when read. */
    #[Visibility(VisibilityClass::Private)] #[Derived]
    public ?bool $under18;

    /** @var ?string The email address the person signs in with. It is theirs alone. Null where the person has no sign-in (MEM-20). */
    #[Visibility(VisibilityClass::Private)] #[Format(StringFormat::Email)]
    public ?string $signInAddress;

    /** @var bool Whether the person has a second factor set up. */
    #[Visibility(VisibilityClass::Private)] #[Derived]
    public bool $secondFactorSetUp;

    // Of the class private, which the person sees of themselves and a caller who views people sees of anyone, as
    // readPersonPrivatePhoto gives the picture; a caller who may set it is told it is on record, and not given the picture.
    /** @var ?PrivatePhoto The private photo on record: when it was taken and by whom; null where there is none. */
    #[Visibility(VisibilityClass::Private)] #[VisibleOutsideClass('Also given, on the read of the person alone, to an instructor whose student the person is (the relationship student), as a roster shows it, and to a caller who may set it (members.privatePhoto.edit for the person).')]
    public ?PrivatePhoto $privatePhoto;

    /** @var ?PublicId The household the person is in. */
    #[Visibility(VisibilityClass::Account)]
    public ?PublicId $householdId;

    /** @var bool Whether the person is suspended now. */
    #[Visibility(VisibilityClass::Account)]
    public bool $suspended;

    /** @var ?MembershipStatus Where the person stands now: the best status of the memberships that cover them, as holder or through their household, and suspended while they are. Null where no membership covers them. Derived (MEM-6). */
    #[Visibility(VisibilityClass::Account)] #[Derived]
    public ?MembershipStatus $status;

    /** @var ?Reference The plan of the membership the status comes from. Null where no membership covers them. Derived (ADM-1, MEM-6). */
    #[Visibility(VisibilityClass::Account)] #[Derived]
    #[References('plan')]
    public ?Reference $plan;

    /** @var ?string The last day that membership is paid for, by its periods' latest corrections and its end. Null where no membership covers them, or none is paid for yet. Derived (MEM-6). */
    #[Visibility(VisibilityClass::Account)] #[Format(StringFormat::Date)] #[Derived]
    public ?string $paidThrough;

    /** @var ?\DateTimeInterface When the block from registering for missed sessions that holds now ends, from which moment they can register again; null where none holds (EVT-21). Registrations they hold stay theirs. Derived. */
    #[Visibility(VisibilityClass::Account)] #[Derived]
    public ?\DateTimeInterface $registrationBlockedUntil;

    /** @var ?ReferralCode Their referral code with the link a member hands it on with (setReferralCode makes it); null until they asked for one. Derived (REF-1). */
    #[Visibility(VisibilityClass::Account)] #[Derived]
    public ?ReferralCode $referralCode;

    /** @var ?ReferralCounts How many of the referrals they made stand each way now, worked out at each read (REF-4). */
    #[Visibility(VisibilityClass::Account)] #[Derived]
    public ?ReferralCounts $referrals;

    /** @var ?ReferredBy The referral they joined by, with the member who referred them and where it stands now, worked out at each read; null where they joined by none (REF-1, REF-4). */
    #[Visibility(VisibilityClass::Account)] #[ShownWith(Permission::MembersReferralView, countsAsUse: false)] #[Derived]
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

    /** @var list<UnlinkedChatAccount> The chat accounts an admin untied from the person by hand, each by transport: the match by email never ties one to them again, and tying it by hand (setPersonChatAccount) clears that. Of the class of the record of their messages. */
    #[Visibility(VisibilityClass::Messages)]
    public array $unlinkedChatAccounts;

    /** @var list<ProfileFieldValue> Their values of the fields the organization defines that are seen as their contact details are, in the fields' key order. */
    #[Visibility(VisibilityClass::Profile)] #[ReadAlone] #[VisibleOutsideClass('Also given, on the read of the person alone, to an instructor whose student the person is through a program that lists one of these fields among the fields its instructors may set, and who may set it (members.programField.edit within that program): then it holds the values of the fields so listed alone.')]
    #[AtMost(AtMost::MOST_IN_RECORD)]
    public ?array $profileFields;

    /** @var list<ProfileFieldValue> Their values of the fields the organization defines that only admins who record for their own work see, in the fields' key order. */
    #[Visibility(VisibilityClass::Admin)] #[ReadAlone] #[VisibleOutsideClass('Also given, on the read of the person alone, to an instructor whose student the person is through a program that lists one of these fields among the fields its instructors may set, and who may set it (members.programField.edit within that program): then it holds the values of the fields so listed alone.')]
    #[AtMost(AtMost::MOST_IN_RECORD)]
    public ?array $adminFields;

    /** @var bool Whether a text may be sent to them now: their consent stands at their own confirmed number, under the wording in force (MSG-9). What they consented to is the text consent's own read. */
    #[Visibility(VisibilityClass::Profile)] #[Derived]
    public bool $mayBeTexted;

    /** @var ?Household The household they are in, with its payer, the people on it whom the caller may read and the plan its account is on, worked out at each read from the household and other people's records. Null where they are in none. */
    #[Visibility(VisibilityClass::Account)] #[ReadAlone] #[Derived]
    public ?Household $household;

    /** @var list<Membership> The memberships that cover them and have not ended, as holder or through their household, the newest first. Every one they ever held is the list of their memberships (listPersonMemberships). */
    #[Visibility(VisibilityClass::Account)] #[ReadAlone] #[Derived]
    #[AtMost(AtMost::MOST_IN_RECORD)]
    public ?array $memberships;

    /** @var list<RoleGrant> The roles they hold now, oldest first (PRM-4, PRM-8). A role's powers never work through a member's own token, which still sees them here. Worked out at each read from the person's role records. */
    #[Visibility(VisibilityClass::Roles)] #[ReadAlone] #[Derived]
    #[AtMost(AtMost::MOST_IN_RECORD)]
    public ?array $roles;

    /** @var ?NoShowWarning Their warning for a missed session: the first counted no-show of the no-show policy's ladder that they, or their guardian, have not acknowledged yet (acknowledgeNoShow). Null for none. It holds nothing back (EVT-21). */
    #[Visibility(VisibilityClass::Account)] #[ReadAlone] #[Derived]
    public ?NoShowWarning $noShowWarning;

    /** @var ViolationTally Their tally of violations: how many count now, their points and the threshold they reach, worked out at each read (VIO-3). Given only to a caller who reads violations. */
    #[Visibility(VisibilityClass::Violations)] #[ReadAlone] #[Derived]
    public ?ViolationTally $violations;

    /** @var LedgerBalance What they owe, what of it is overdue and what they have in credit, added up from the ledger when read (PAY-5, PAY-32). Worked out only for a caller who sees their money. */
    #[Visibility(VisibilityClass::Money)] #[ReadAlone] #[Derived]
    public ?LedgerBalance $balance;

    /** @var ?PersonProgramFields Which of the fields the program the read named lists the caller may set for the person now (EVT-1, MEM-13), the answer changePersonProgramFields and setPersonPrivatePhoto keep to. Worked out at each read; null where the read named no program. */
    #[ReadAlone] #[Derived]
    public ?PersonProgramFields $programFields;

    /** @var array<string, object> Each include asked for and given, under its name: the first page of its list, in that list's own answer (API-25). Given only by a read that sent `include`, and empty where none was given. */
    #[IncludeDependent(PersonInclude::class)]
    public ?array $included;

    /** @var list<PersonInclude> Every include this caller may be given for this person, asked for or not, one that waits among them (API-25). Given only by a read that sent `include`. */
    #[IncludeDependent(PersonInclude::class)]
    public ?array $includable;

    /** @var list<PersonInclude> The includes asked for that are held back until the caller confirms it is them: by the second factor while their roles' powers are not live, or by a reauthentication (API-25). Given only by a read that sent `include`. */
    #[IncludeDependent(PersonInclude::class)]
    public ?array $includeWaiting;

    /** Whether this answer was made as a row of the list of people, written without its fields read alone. */
    private bool $row;

    /** @var ?list<VisibilityClass> The classes the caller sees of the person, read with a page of people; null where the writer asks. */
    private ?array $visibleClasses;

    /** @var list<string> The fields given beyond their class to this caller. */
    private array $visibleOutsideClass;

    /** @var list<string> The fields of a class this caller sees that are left out for them all the same. */
    private array $withheldInClass;

    /**
     * The answer for a person as read: whole where the view was read whole, and as a row of a list
     * otherwise, the fields read alone then null.
     *
     * @param  PersonView  $view  The person with what is read about them.
     * @param  ?Included  $included  What the read gives beside the record for the includes named; null where the call sent no `include`.
     * @param  bool  $row  Whether it is answered alone as a row of the list of people ({@see self::row()}).
     * @param  ?PersonProgramFields  $programFields  What the caller may set of the person through the program the read named; null where it named none.
     */
    public function __construct(PersonView $view, ?Included $included = null, bool $row = false, ?PersonProgramFields $programFields = null)
    {
        $this->row = $row;
        $this->visibleClasses = $view->visibleClasses;
        $this->visibleOutsideClass = $view->visibleOutsideClass;
        $this->withheldInClass = $view->withheldInClass;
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
        $this->guardianOf = array_map(Reference::of(...), $view->guardianOf);
        $this->inChargeElsewhere = $view->inChargeElsewhere;
        $this->importedAt = $view->importedAt;
        $this->photoUrl = $view->photoUrl;
        $this->useGravatar = $person->use_gravatar;
        $this->dateOfBirth = $person->date_of_birth;
        $this->statedAge = $person->statedAge();
        $this->under18 = $view->under18;
        $this->signInAddress = $view->signInAddress;
        $this->secondFactorSetUp = $view->secondFactorSetUp;
        $this->privatePhoto = PrivatePhoto::of($view->privatePhoto);
        $this->householdId = $view->householdId;
        $this->suspended = $view->suspension !== null;
        $this->status = $view->status;
        $this->plan = $view->plan === null ? null : Reference::of($view->plan);
        $this->paidThrough = $view->paidThrough;
        $this->registrationBlockedUntil = $view->registrationBlockedUntil;
        $this->referralCode = $view->referrals !== null && $view->referrals->code !== null ? new ReferralCode($view->referrals->code, $view->referrals->link) : null;
        $this->referrals = $view->referrals === null ? null : ReferralCounts::of($view->referrals);
        $this->referredBy = ReferredBy::of($view->referrals);
        $this->suspension = Suspension::of($view->suspension, $view->suspendedBy, $view->suspendedByIntegrationKey);
        $this->createdAt = $person->created_at;
        $this->updatedAt = $person->updated_at;
        $this->unlinkedChatAccounts = array_map(UnlinkedChatAccount::of(...), $view->unlinkedChatAccounts);
        $this->mayBeTexted = $view->mayBeTexted;
        $whole = $view->whole;
        $values = [ProfileFieldVisibility::Profile->value => [], ProfileFieldVisibility::Admin->value => []];
        foreach ($whole === null ? [] : $whole->profileValues as [$field, $value]) {
            // A value of a class not seen is given only where a program the caller teaches the person in lists its field.
            if ($whole !== null && $whole->givesValueOf($field)) {
                $values[$field->visibility->value][] = ProfileFieldValue::of($field, $value);
            }
        }
        $this->profileFields = $whole?->givesValuesOf(ProfileFieldVisibility::Profile) === true ? $values[ProfileFieldVisibility::Profile->value] : null;
        $this->adminFields = $whole?->givesValuesOf(ProfileFieldVisibility::Admin) === true ? $values[ProfileFieldVisibility::Admin->value] : null;
        $household = $whole?->household;
        $payer = $whole?->householdPayer;
        $this->household = $whole === null || $household === null || $payer === null ? null : Household::of($household->publicId(), $payer, $whole->householdPeople, $whole->householdPlan, $person);
        $this->memberships = $whole?->has(VisibilityClass::Account) === true ? array_map(Membership::of(...), $whole->memberships) : null;
        $this->roles = $whole?->has(VisibilityClass::Roles) === true ? array_map(static fn (RoleGrantView $held): RoleGrant => RoleGrant::of($held, $whole->mentionGiven), $whole->roles) : null;
        $this->noShowWarning = NoShowWarning::of($whole?->noShowWarning);
        $this->balance = $whole?->balance === null ? null : LedgerBalance::of($whole->balance);
        $this->violations = ViolationTally::of($whole?->violations);
        $this->programFields = $programFields;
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
     * @param  ?PersonProgramFields  $programFields  What the caller may set of the person through the program the read named; null where it named none.
     */
    public static function of(PersonView $view, ?Included $included = null, ?PersonProgramFields $programFields = null): self
    {
        return new self($view, $included, false, $programFields);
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
    public function visibleClasses(): ?array
    {
        return $this->visibleClasses;
    }

    /**
     * The fields given to the caller beyond their class.
     *
     * @return list<string>
     */
    #[\Override]
    public function visibleOutsideClass(): array
    {
        return $this->visibleOutsideClass;
    }

    /**
     * The fields of a class the caller sees that are left out for them all the same: the photo's address
     * where `readPersonPhoto` refuses them.
     *
     * @return list<string>
     */
    #[\Override]
    public function withheldInClass(): array
    {
        return $this->withheldInClass;
    }

    /**
     * The person.
     */
    #[\Override]
    public function personId(): PublicId
    {
        return $this->id;
    }
}
