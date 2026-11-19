<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

/**
 * One made-up person of the sample set as {@see SampleRoster} gives them: who they are, what they hold and
 * what happens to them through the year the set walks. Nothing here is written: the people chapter and
 * the money chapter act on it.
 */
final readonly class SamplePerson
{
    /**
     * The password of the sample people who sign in: a plain phrase that says what it is, easy to type on a
     * phone, which the password rule a member is held to takes (eight characters at least, and no list of
     * passwords made public holds it). It is known to everyone, so the set gives it on a development site
     * alone, as the set is refused in production.
     */
    public const string SIGN_IN_PASSWORD = 'sample person';

    /** A member who pays and is in good standing today. */
    public const string GOOD = 'good';

    /** A member whose last term is overdue, inside the grace period. */
    public const string GRACE = 'grace';

    /** A member who stopped paying, past the grace period. */
    public const string LAPSED = 'lapsed';

    /** A membership whose joining is not finished: opened, nothing paid. */
    public const string PENDING = 'pending';

    /** A membership an admin assigned: sponsored, or to be paid. */
    public const string ASSIGNED = 'assigned';

    /** An assigned membership that is sponsored, without charge. */
    public const string SPONSORED = 'sponsored';

    /** An assigned membership to be paid, its first term invoiced. */
    public const string TO_BE_PAID = 'toBePaid';

    /**
     * @param  int  $number  Their place in the roster, from 0.
     * @param  string  $firstName  Their made-up first name.
     * @param  int  $age  Their age today, in whole years.
     * @param  ?string  $phoneEnd  The last four digits of their number, in the range kept for fiction; null for none.
     * @param  ?string  $planKey  The plan of the membership they hold or pay for, by its key in
     *                            {@see SampleSetWords::PLANS}; null for none.
     * @param  ?string  $standing  What their membership is, one of this class's constants; null for none.
     * @param  ?string  $assignment  How an admin assigned their membership, {@see SPONSORED} or {@see TO_BE_PAID}; null for any other.
     * @param  ?int  $household  The household they are in, by its number; null for none.
     * @param  bool  $payer  Whether they pay for their household.
     * @param  ?int  $guardian  The roster number of their guardian; null for none.
     * @param  float  $joins  When they are made, as a share of the walk: 0 at its start.
     * @param  int  $phase  Days before today of a day their term begins, for a member who pays.
     * @param  bool  $signsIn  Whether they sign in, with the sample password.
     * @param  bool  $suspended  Whether they are suspended.
     * @param  ?string  $role  The key of the starting role they hold; null for none.
     * @param  bool  $listed  Whether they are in the directory.
     * @param  bool  $photo  Whether they have a photo there.
     * @param  bool  $printedCode  Whether they hold a printed code.
     * @param  bool  $changesNotices  Whether they changed a notification preference.
     * @param  bool  $signsMemberAgreement  Whether they signed the member agreement.
     * @param  bool  $takesClass  Whether they took a class that charged them.
     * @param  int  $noShows  How many classes they missed.
     * @param  bool  $inCredit  Whether they are in credit.
     * @param  bool  $inSmall  Whether the small set holds them.
     * @param  bool  $orientationPhoto  Whether an admin took their orientation photo.
     */
    public function __construct(
        public int $number,
        public string $firstName,
        public int $age,
        public ?string $phoneEnd,
        public ?string $planKey,
        public ?string $standing,
        public ?string $assignment,
        public ?int $household,
        public bool $payer,
        public ?int $guardian,
        public float $joins,
        public int $phase,
        public bool $signsIn = false,
        public bool $suspended = false,
        public ?string $role = null,
        public bool $listed = false,
        public bool $photo = false,
        public bool $printedCode = false,
        public bool $changesNotices = false,
        public bool $signsMemberAgreement = true,
        public bool $takesClass = false,
        public int $noShows = 0,
        public bool $inCredit = false,
        public bool $inSmall = false,
        public bool $orientationPhoto = false,
    ) {}

    /**
     * Their name: the first name and the family name every sample person has. It is their legal name.
     */
    public function name(): string
    {
        return $this->firstName.' '.SampleSetWords::FAMILY_NAME;
    }

    /**
     * The name others see where it differs from their legal name: the first name alone, for one person in
     * five (MEM-13); null for the rest, whose display name is a copy of the legal name.
     */
    public function displayName(): ?string
    {
        return $this->number % 5 === 4 ? $this->firstName : null;
    }

    /**
     * The address their messages go to, and where they sign in, their sign-in address.
     */
    public function email(): string
    {
        return strtolower($this->firstName.'.'.SampleSetWords::FAMILY_NAME).'@'.SampleSetWords::EMAIL_DOMAIN;
    }

    /**
     * Their number, as written; null for none.
     */
    public function phone(): ?string
    {
        return $this->phoneEnd === null ? null : SampleSetWords::PHONE_PREFIX.$this->phoneEnd;
    }

    /**
     * Whether a membership covers them: one they hold, or one of their household.
     */
    public function isCovered(): bool
    {
        return $this->standing !== null || $this->household !== null;
    }

    /**
     * Whether they pay terms of a membership: one they hold alone, or one their household's payer.
     */
    public function pays(): bool
    {
        return $this->planKey !== null && $this->assignment === null && $this->standing !== self::PENDING && ($this->household === null || $this->payer);
    }
}
