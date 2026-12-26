<?php

declare(strict_types=1);

namespace App\Http\Resources\BillingSwitch;

use App\Enums\BillingSwitch\BillerSwitchPaidBy;
use App\Support\Contract\Example;

/**
 * What a switch of a membership the import source bills would lead to, as things stand now
 * (MIG-14, MIG-17, PAY-33, PAY-43): when its first term billed here falls due, the day the
 * account's billing day is counted from once switched, whether that term is billed only up to that day,
 * and how it is paid. Each is read by the code the switch and the billing schedule run. A saved method
 * is said to be charged where the payer holds one; credit the payer has to spend is not read here.
 */
#[Example(['dueOn' => '2030-06-15', 'billedAtNextRun' => false, 'billingDay' => '2030-06-15', 'prorated' => false, 'paidBy' => 'savedMethod'])]
final readonly class BillerSwitchFirstTerm
{
    /**
     * @param  string  $dueOn  The day its first term billed here falls due, the day after the last day the source says it is paid through, `Y-m-d`.
     * @param  bool  $billedAtNextRun  Whether that day is today or earlier in the organization's time and the billing run bills the term: not where it is not renewed, has lapsed, or a subscription at a payment company holds it.
     * @param  string  $billingDay  The day the account's billing day is counted from once switched, `Y-m-d`.
     * @param  bool  $prorated  Whether the first term does not start on that billing day, so it is billed only for the days up to it.
     * @param  BillerSwitchPaidBy  $paidBy  How the first term is paid.
     */
    public function __construct(
        public string $dueOn,
        public bool $billedAtNextRun,
        public string $billingDay,
        public bool $prorated,
        public BillerSwitchPaidBy $paidBy,
    ) {}
}
