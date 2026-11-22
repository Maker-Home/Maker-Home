<?php

declare(strict_types=1);

namespace App\Support\People;

use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Memberships\Standing;
use App\Enums\People\PhotoSource;
use App\Models\Memberships\Plan;
use App\Models\People\Person;
use App\Models\People\Suspension;
use App\Support\PublicId;
use App\Support\Referrals\PersonReferralFacts;

/**
 * Everything an answer says about one person (docs/design.md MEM-1, MEM-13, SEC-10), read together when
 * asked and never stored: the record, the ways to reach them, their guardians with the ways to reach
 * each, the children they are a guardian of, how they sign in, their household, the suspension that
 * holds, where they stand now, with the plan and the paid-through day of the membership that standing
 * comes from, until when a block from registering holds (EVT-21), whether their legal name is locked (MEM-13), whether they are under 18 (AGR-8), the chat accounts an admin untied from them by hand, whether they may be texted, and for their own read what a row of a list leaves out. The people named in it are only those whose name the caller may see.
 */
final readonly class PersonView
{
    /**
     * @param  Person  $person  The record.
     * @param  ?string  $email  The address messages go to.
     * @param  ?string  $phone  The phone number.
     * @param  list<ReachablePoint>  $reachablePoints  Each way to reach them, the sign-in address apart.
     * @param  list<GuardianView>  $guardians  Their guardians whom the caller may name.
     * @param  list<Person>  $guardianOf  The children they are a guardian of whom the caller may name.
     * @param  bool  $inChargeElsewhere  Whether the import source is in charge of their contact details.
     * @param  ?\DateTimeImmutable  $importedAt  When the import source last brought them; null while none is in charge, or none has.
     * @param  ?string  $signInAddress  The address they sign in with; null with no sign-in.
     * @param  bool  $secondFactorSetUp  Whether they have a second factor set up.
     * @param  ?PublicId  $householdId  The household they are in.
     * @param  ?Suspension  $suspension  The suspension that holds now.
     * @param  ?Person  $suspendedBy  Who made that suspension; null where there is none, or an integration key made it.
     * @param  ?Standing  $standing  Where they stand now; null where no membership covers them.
     * @param  ?bool  $under18  Whether they are under 18 now, as the one rule of it answers; null where nothing on record says how old they are.
     * @param  bool  $emailConfirmed  Whether the address messages go to is known to be theirs: their sign-in
     *                                address, confirmed by its link, or brought by the import.
     * @param  list<UntiedChatAccountView>  $untiedChatAccounts  The chat accounts an admin untied from them by hand.
     * @param  ?Plan  $plan  The plan of the membership their standing comes from; null where none covers them.
     * @param  ?string  $paidThrough  That membership's paid-through day, `Y-m-d`; null where none covers them or none is recorded.
     * @param  bool  $mayBeTexted  Whether a text may be sent to them now: their consent stands at their own confirmed number.
     * @param  ?PersonWhole  $whole  What their own read says beyond a row of a list; null for a row.
     * @param  ?\DateTimeImmutable  $registrationBlockedUntil  When the block from registering that holds now ends; null where none holds.
     * @param  bool  $legalNameLocked  Whether an ID check accepted their legal name, derived from the checks on record (MEM-13).
     * @param  ?PrivatePhotoView  $privatePhoto  Their private photo on record, when and by whom it was taken; null where there is none.
     * @param  ?PublicId  $suspendedByIntegrationKeyId  The integration key that made the suspension; null where a person did, or none holds.
     * @param  bool  $hasPhoto  Whether they have given a photo, as the directory decides who has one.
     * @param  ?list<VisibilityClass>  $classesSeen  The classes of their fields the caller sees, read with a page of people; null where they were not.
     * @param  list<string>  $seenBeyondClass  The fields the caller is given beyond their class, by the answer's property name (EVT-1).
     * @param  ?\DateTimeImmutable  $photoKeptAt  When the photo they gave that is on file now was kept; null where they gave none.
     * @param  ?PersonReferralFacts  $referrals  Their referral code, the counts of the referrals they made and the referral they joined by; null where they were not read.
     * @param  ?PhotoSource  $photoSource  Where the picture they are shown by comes from: the photo they gave, or their Gravatar; null where they have none.
     */
    public function __construct(
        public Person $person,
        public ?string $email,
        public ?string $phone,
        public array $reachablePoints,
        public array $guardians,
        public array $guardianOf,
        public bool $inChargeElsewhere,
        public ?\DateTimeImmutable $importedAt,
        public ?string $signInAddress,
        public bool $secondFactorSetUp,
        public ?PublicId $householdId,
        public ?Suspension $suspension,
        public ?Person $suspendedBy,
        public ?Standing $standing,
        public ?bool $under18,
        public bool $emailConfirmed = false,
        public array $untiedChatAccounts = [],
        public ?Plan $plan = null,
        public ?string $paidThrough = null,
        public bool $mayBeTexted = false,
        public ?PersonWhole $whole = null,
        public ?\DateTimeImmutable $registrationBlockedUntil = null,
        public bool $legalNameLocked = false,
        public ?PrivatePhotoView $privatePhoto = null,
        public ?PublicId $suspendedByIntegrationKeyId = null,
        public bool $hasPhoto = false,
        public ?array $classesSeen = null,
        public array $seenBeyondClass = [],
        public ?\DateTimeImmutable $photoKeptAt = null,
        public ?PersonReferralFacts $referrals = null,
        public ?PhotoSource $photoSource = null,
    ) {}
}
