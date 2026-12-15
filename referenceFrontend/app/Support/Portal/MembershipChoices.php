<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\ApiClient\InvoiceLineType;
use App\ApiClient\LedgerInvoice;
use App\ApiClient\LedgerInvoiceLine;
use App\ApiClient\Membership;
use App\ApiClient\MembershipStatus;

/**
 * What a member may do with their membership, read from what the API answers of it (docs/design.md MEM-9,
 * MEM-4, MEM-7, MEM-11, section 4 of the membership changes): cancel one that renews, change the plan of one that
 * renews and is paid up while no change waits, keep one canceled until its last day has passed, pay the first term of
 * one that has not started, and join again once it has lapsed or ended. Nothing is worked out here that the API does not
 * give: a membership's last day is the API's `endsOn`, and the day one would end if canceled now is its last
 * paid day while it is in good standing, and today otherwise, as the API's standing says.
 */
final class MembershipChoices
{
    /**
     * Whether a membership is canceled and has not ended yet, so it may still be kept.
     *
     * @param  Membership  $membership  The membership as read.
     */
    public static function isCanceled(Membership $membership): bool
    {
        return $membership->canceledAt !== null && $membership->status !== MembershipStatus::Ended;
    }

    /**
     * Whether a membership may be canceled: one that renews by itself, so not canceled already, not ended,
     * not given by an admin, and not managed by the system being left.
     *
     * @param  Membership  $membership  The membership as read.
     */
    public static function mayCancel(Membership $membership): bool
    {
        return $membership->canceledAt === null && $membership->status !== MembershipStatus::Ended && ! $membership->assignedWithoutCharge && ! $membership->inChargeElsewhere;
    }

    /**
     * Whether a membership's plan may be changed: one that renews by itself, is in good standing, and has no
     * change of plan waiting.
     *
     * @param  Membership  $membership  The membership as read.
     */
    public static function mayChangePlan(Membership $membership): bool
    {
        return self::mayCancel($membership) && $membership->status === MembershipStatus::Good && $membership->pendingPlanChange === null;
    }

    /**
     * Whether a membership's first term waits for the program its plan names (MEM-24), so it stands pending and
     * its plan does not change until the term starts: the server gives the program, and the day it starts at
     * the latest where a limit is set, only while it waits.
     *
     * @param  Membership  $membership  The membership as read.
     */
    public static function firstTermWaits(Membership $membership): bool
    {
        return $membership->firstTermStartsAfterProgram !== null || $membership->firstTermStartsBy !== null;
    }

    /**
     * Whether a membership's first term is still to be paid, so the person is offered to pay it: one that is
     * pending and has not started, is not sponsored and is not canceled. Its invoice is among the person's
     * invoices.
     *
     * @param  Membership  $membership  The membership as read.
     */
    public static function firstTermUnpaid(Membership $membership): bool
    {
        return $membership->status === MembershipStatus::Pending && $membership->startedOn === null && ! $membership->assignedWithoutCharge
            && $membership->canceledAt === null && ! $membership->inChargeElsewhere;
    }

    /**
     * Whether an invoice pays for a membership's term, so paying it with a new card offers to save the card for
     * renewals already ticked.
     *
     * @param  LedgerInvoice  $invoice  The invoice.
     */
    public static function paysMembershipTerm(LedgerInvoice $invoice): bool
    {
        return array_any($invoice->lines, static fn (LedgerInvoiceLine $line): bool => $line->type === InvoiceLineType::MembershipTerm);
    }

    /**
     * Whether the person is offered to join again: their membership lapsed or ended.
     *
     * @param  ?Membership  $membership  The membership told; null for none.
     */
    public static function mayJoinAgain(?Membership $membership): bool
    {
        return $membership !== null && in_array($membership->status, [MembershipStatus::Lapsed, MembershipStatus::Ended], true);
    }

    /**
     * The last day a membership would run if it were canceled now: its last paid day while it is in good
     * standing, since it runs to the end of what is paid; null for today, where nothing is paid past it.
     *
     * @param  Membership  $membership  The membership as read.
     */
    public static function lastDayIfCanceled(Membership $membership): ?string
    {
        return $membership->status === MembershipStatus::Good ? $membership->paidThrough : null;
    }
}
