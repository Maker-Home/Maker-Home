<?php

declare(strict_types=1);

namespace App\Http\Resources\People;

use App\Contracts\PersonRecordAnswer;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Contract\StringFormat;
use App\Enums\Memberships\Standing;
use App\Http\Resources\Memberships\PlanSummary;
use App\Http\Resources\Roles\PersonSummary;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Format;
use App\Support\People\PersonView;
use App\Support\People\ReachablePoint;
use App\Support\PublicId;

/**
 * A person, as the API gives it (docs/design.md MEM-1, SEC-10, PRM-15): one operation's answer for every
 * caller, carrying only the fields whose visibility class the caller may see for this person, so every
 * field but the id and the name can be absent. The age, the standing with its plan and paid-through day,
 * and whether the person works at a channel are derived when read.
 */
final readonly class Person implements PersonRecordAnswer
{
    /**
     * @param  PublicId  $id  The person's one stable id (SSO-12).
     * @param  string  $name  Their name.
     * @param  ?string  $email  The address messages are sent to. It need not be the sign-in address.
     * @param  bool  $emailConfirmed  Whether the address messages are sent to is known to be the person's: it is their sign-in address, it was confirmed by the link sent to it, or the import brought it. False where there is none. While it is false, messages to it leave out what the person typed and are capped for the day, and a new link can be asked for (sendEmailConfirmationLink, SEC-14).
     * @param  ?string  $phone  Their phone number.
     * @param  ?PostalAddress  $postalAddress  Where they live.
     * @param  ?EmergencyContact  $emergencyContact  Who to call in an emergency.
     * @param  list<ContactPoint>  $contactPoints  Each way the person can be reached and whether it works. Derived.
     * @param  list<Guardian>  $guardians  The guardians on record for this person while they are under 18, with each one's contact details (AGE-8, D186).
     * @param  list<PersonSummary>  $guardianOf  The children under 18 this person is a guardian of.
     * @param  bool  $inChargeElsewhere  True while the import source is in charge of this person's contact details, which are then read-only here (MIG-25).
     * @param  ?\DateTimeInterface  $importedAt  When the import source last brought this person's details: the end of the last run that read them. Null while no import source is in charge of them, or none has brought them yet (MIG-29).
     * @param  ?string  $dateOfBirth  The day of birth.
     * @param  ?string  $signInAddress  The email address the person signs in with. It is theirs alone. Null where the person has no sign-in (MEM-20).
     * @param  bool  $secondFactorSetUp  Whether the person has a second factor set up.
     * @param  ?PublicId  $householdId  The household the person is in.
     * @param  bool  $suspended  Whether the person is suspended now.
     * @param  ?Standing  $standing  Where the person stands now: the best standing of the memberships that cover them, as holder or through their household, and suspended while they are. Null where no membership covers them. Derived (MEM-6).
     * @param  ?PlanSummary  $plan  The plan of the membership the standing comes from. Null where no membership covers them. Derived (ADM-1, MEM-6).
     * @param  ?string  $paidThrough  The last day that membership is paid for, by its periods' latest corrections and its end. Null where no membership covers them, or none is paid for yet. Derived (MEM-6).
     * @param  ?Suspension  $suspension  The suspension that holds now.
     * @param  \DateTimeInterface  $createdAt  When the record was made.
     * @param  \DateTimeInterface  $updatedAt  When it last changed.
     * @param  list<UntiedChatAccount>  $untiedChatAccounts  The chat accounts an admin untied from the person by hand, each by transport: the match by email never ties one to them again, and tying it by hand (tieChatAccount) clears that. Of the class of the record of their messages.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public PublicId $id,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public string $name,
        #[Visibility(VisibilityClass::Profile)] #[Format(StringFormat::Email)] public ?string $email,
        #[Visibility(VisibilityClass::Profile)] public bool $emailConfirmed,
        #[Visibility(VisibilityClass::Profile)] public ?string $phone,
        #[Visibility(VisibilityClass::Profile)] public ?PostalAddress $postalAddress,
        #[Visibility(VisibilityClass::Profile)] public ?EmergencyContact $emergencyContact,
        #[Visibility(VisibilityClass::Profile)] public array $contactPoints,
        #[Visibility(VisibilityClass::Profile)] public array $guardians,
        #[Visibility(VisibilityClass::Profile)] public array $guardianOf,
        #[Visibility(VisibilityClass::Profile)] public bool $inChargeElsewhere,
        #[Visibility(VisibilityClass::Profile)] public ?\DateTimeInterface $importedAt,
        #[Visibility(VisibilityClass::Age)] #[Format(StringFormat::Date)] public ?string $dateOfBirth,
        #[Visibility(VisibilityClass::SignIn)] #[Format(StringFormat::Email)] public ?string $signInAddress,
        #[Visibility(VisibilityClass::SignIn)] public bool $secondFactorSetUp,
        #[Visibility(VisibilityClass::Account)] public ?PublicId $householdId,
        #[Visibility(VisibilityClass::Account)] public bool $suspended,
        #[Visibility(VisibilityClass::Account)] public ?Standing $standing,
        #[Visibility(VisibilityClass::Account)] public ?PlanSummary $plan,
        #[Visibility(VisibilityClass::Account)] #[Format(StringFormat::Date)] public ?string $paidThrough,
        #[Visibility(VisibilityClass::Admin)] public ?Suspension $suspension,
        #[Visibility(VisibilityClass::Admin)] public \DateTimeInterface $createdAt,
        #[Visibility(VisibilityClass::Admin)] public \DateTimeInterface $updatedAt,
        #[Visibility(VisibilityClass::Messages)] public array $untiedChatAccounts,
    ) {}

    /**
     * The answer for a person as read.
     *
     * @param  PersonView  $view  The person with what is read about them.
     */
    public static function of(PersonView $view): self
    {
        $person = $view->person;

        return new self(
            $person->publicId(),
            $person->name,
            $view->email,
            $view->emailConfirmed,
            $view->phone,
            PostalAddress::of($person->postalAddress()),
            EmergencyContact::of($person->emergencyContact()),
            array_map(static fn (ReachablePoint $point): ContactPoint => ContactPoint::of($point), $view->reachablePoints),
            array_map(Guardian::of(...), $view->guardians),
            array_map(PersonSummary::of(...), $view->guardianOf),
            $view->inChargeElsewhere,
            $view->importedAt,
            $person->date_of_birth,
            $view->signInAddress,
            $view->secondFactorSetUp,
            $view->householdId,
            $view->suspension !== null,
            $view->standing,
            $view->plan === null ? null : PlanSummary::of($view->plan),
            $view->paidThrough,
            Suspension::of($view->suspension, $view->suspendedById),
            $person->created_at,
            $person->updated_at,
            array_map(UntiedChatAccount::of(...), $view->untiedChatAccounts),
        );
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
