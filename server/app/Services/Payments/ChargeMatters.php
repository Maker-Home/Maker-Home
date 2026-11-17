<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Ledger\InvoiceLineType;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Whose matter each type of invoice line is, for an admin who charges another person's saved payment
 * method for what the system priced (docs/design.md PAY-19, PRM-3). A membership's line, a service's and a
 * change of plan's ask the permission that assigns a membership; a class's seat, its materials and a fee
 * for not coming ask the permission that registers a person for an event. A line that belongs to no
 * matter, a general fee or a donation, is the treasurer's, and asks the permission that bills an account
 * now. That permission also stands for every matter, so the treasurer charges any line. Every line asked
 * must pass, so an invoice with lines of more than one matter is charged only by one who may do each, and
 * nothing is charged in part. The mapping has no default, so the code checker fails a type added later
 * until it is placed here. A payer paying their own invoice is never asked.
 */
final readonly class ChargeMatters
{
    /** What stands for every matter. */
    private const Permission EVERY_MATTER = Permission::MoneyBillingRun;

    /**
     * @param  PermissionAnswer  $permissions  Whether the caller holds a matter's permission for every record.
     */
    public function __construct(private PermissionAnswer $permissions) {}

    /**
     * The permission of the matter a type of line belongs to; the treasurer's for one that belongs to none.
     *
     * @param  InvoiceLineType  $type  The type of line.
     */
    public static function permissionOf(InvoiceLineType $type): Permission
    {
        return match ($type) {
            InvoiceLineType::MembershipTerm,
            InvoiceLineType::ItemTerm,
            InvoiceLineType::PlanChangeCharge,
            InvoiceLineType::PlanChangeCredit => Permission::MembersMembershipAssign,
            InvoiceLineType::ClassSeat,
            InvoiceLineType::MaterialsFee,
            InvoiceLineType::NoShowFee => Permission::EventsRegistrationManage,
            InvoiceLineType::Donation,
            InvoiceLineType::Fee => self::EVERY_MATTER,
        };
    }

    /**
     * Whether the caller may charge lines of these types to another person's saved method: true where they hold
     * the permission that bills an account now, or the permission of every matter the lines belong to, each
     * for every record. No types asks nothing.
     *
     * @param  Caller  $caller  The admin.
     * @param  list<InvoiceLineType>  $types  The types of the lines, in any order and with repeats.
     * @return true|Refusal A refusal with code `permissionMissing` naming the first matter's permission the
     *                      caller lacks, or `secondFactorNeeded` where their roles' powers are not live.
     */
    public function allows(Caller $caller, array $types): true|Refusal
    {
        $matters = [];
        foreach ($types as $type) {
            $permission = self::permissionOf($type);
            $matters[$permission->value] = $permission;
        }
        if ($matters === []) {
            return true;
        }
        $every = $this->permissions->holdsForEveryRecord($caller, self::EVERY_MATTER);
        if ($every === true || $every->code === RefusalCode::SecondFactorNeeded) {
            return $every;
        }
        foreach ($matters as $permission) {
            $held = $this->permissions->holdsForEveryRecord($caller, $permission);
            if ($held !== true) {
                return $held;
            }
        }

        return true;
    }
}
