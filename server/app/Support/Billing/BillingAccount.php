<?php

declare(strict_types=1);

namespace App\Support\Billing;

use App\Models\Memberships\Membership;

/**
 * Whose account a billing day is (docs/design.md PAY-33, R245): a household, where a membership covers
 * one, or the one person who pays. A membership that covers a household is on the household's account
 * whoever pays for it today; any other is on its payer's.
 */
final readonly class BillingAccount
{
    /**
     * @param  bool  $household  Whether the account is a household's; a person's otherwise.
     * @param  int  $id  The household's or the person's row key.
     */
    private function __construct(
        public bool $household,
        public int $id,
    ) {}

    /**
     * A household's account.
     *
     * @param  int  $householdId  The household's row key.
     */
    public static function household(int $householdId): self
    {
        return new self(true, $householdId);
    }

    /**
     * A person's account.
     *
     * @param  int  $personId  The person's row key.
     */
    public static function person(int $personId): self
    {
        return new self(false, $personId);
    }

    /**
     * The account a membership is on: its household's, or its payer's.
     *
     * @param  Membership  $membership  The membership.
     */
    public static function of(Membership $membership): self
    {
        return $membership->household_id !== null ? self::household($membership->household_id) : self::person($membership->payer_person_id);
    }

    /**
     * The column of a billing day's row that names the account.
     */
    public function column(): string
    {
        return $this->household ? 'household_id' : 'person_id';
    }
}
