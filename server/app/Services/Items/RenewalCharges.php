<?php

declare(strict_types=1);

namespace App\Services\Items;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Services\Payments\ChargeMatters;
use App\Support\Api\Caller;
use App\Support\Api\TokenChoice;
use App\Support\Items\RecurringItemView;
use App\Support\Refusal;

/**
 * Whether a caller may order a renewal's charge on the saved method of the person who pays for the holding
 * (docs/design.md PAY-19, API-18): the one answer that both the press, `renewRecurringItem`, and the read,
 * `yours.renewal`, ask, so the read offers a renewal that would charge only to a caller whose press would
 * charge. A renewal that charges nothing asks none of it.
 */
final readonly class RenewalCharges
{
    /**
     * @param  PermissionAnswer  $permissions  Whether a caller who does not pay may charge every record.
     * @param  ChargeMatters  $matters  Whether that caller may charge for the holding's line.
     */
    public function __construct(
        private PermissionAnswer $permissions,
        private ChargeMatters $matters,
    ) {}

    /**
     * Why the caller may not order the renewal's charge, or null where they may: a personal token its
     * person narrowed reaches no payment (API-18), and anyone but the payer needs the permission to charge
     * every record and that of the line's matter (PAY-19).
     *
     * @param  Caller  $caller  Who is calling.
     * @param  RecurringItemView  $view  The holding.
     */
    public function refusal(Caller $caller, RecurringItemView $view): ?Refusal
    {
        $narrowed = TokenChoice::refusal($caller, Permission::MoneyInvoicePay, true);
        if ($narrowed !== null || ($caller->personId !== null && $caller->personId->value === $view->payer->public_id)) {
            return $narrowed;
        }
        $everyRecord = $this->permissions->holdsForEveryRecord($caller, Permission::MoneyInvoicePay);
        if ($everyRecord !== true) {
            return $everyRecord;
        }
        $matters = $this->matters->allows($caller, [$view->lineType()]);

        return $matters === true ? null : $matters;
    }
}
