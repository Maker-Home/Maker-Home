<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\BillingSwitch;

use App\ApiClient\BillerSwitch;
use App\ApiClient\MembershipBiller;
use App\ApiClient\SourceRenewal;
use App\Support\Admin\MembershipWords;
use App\Support\Admin\Words;

/**
 * The words of the Billing switch page (docs/design.md MIG-14, MIG-16, MIG-17): who bills a membership,
 * how the source's record says it renews there, whether a card is saved, and a row's status. The old
 * software is "the source" and is never named. Whether a row is ready, and why not, is the server's: the
 * status reads the row's own fields and sentences, and works nothing out. A value a newer server sends
 * that this frontend does not know is read as its key in words ({@see Words::of()}).
 */
final class BillerSwitchWords
{
    /**
     * Who bills a membership, as the filter says it.
     *
     * @param  MembershipBiller|string  $biller  Who bills it.
     */
    public static function biller(MembershipBiller|string $biller): string
    {
        return match ($biller) {
            MembershipBiller::ImportSource => 'At the source',
            MembershipBiller::Here => 'Here',
            default => Words::of($biller),
        };
    }

    /**
     * How the source's record says a membership renews there.
     *
     * @param  SourceRenewal|string  $renewal  What the record says.
     */
    public static function renewal(SourceRenewal|string $renewal): string
    {
        return match ($renewal) {
            SourceRenewal::Automatic => 'Automatically',
            SourceRenewal::ByHand => 'By hand',
            SourceRenewal::Unknown => 'Not said',
            default => Words::of($renewal),
        };
    }

    /**
     * Whether the payer holds a saved card here that can be charged now.
     *
     * @param  bool  $saved  Whether they do.
     */
    public static function savedCard(bool $saved): string
    {
        return $saved ? 'Saved' : 'None';
    }

    /**
     * A row's status, before the server's reasons where it is not ready: "Switched on {day}" while this
     * system bills it, "Ready" where it can be switched now, and "Not ready:" otherwise.
     *
     * @param  BillerSwitch  $row  The row.
     */
    public static function status(BillerSwitch $row): string
    {
        if ($row->billedBy === MembershipBiller::Here) {
            return $row->switchedOn === null ? 'Billed here' : 'Switched on '.MembershipWords::day($row->switchedOn);
        }

        return $row->ready ? 'Ready' : 'Not ready:';
    }

    /**
     * What a Switch box says follows, from the row's own answer and nothing else: the day the source says
     * it is paid through, that the switch itself charges nothing, and that this system bills its next term
     * from then on; that the day has passed where it is today or before, so that term is billed at the
     * next billing run; and, for a row the source renews by hand, that the source must send no more
     * renewal invoices, which the server does not check. No day billing starts here and no amount is said,
     * since the server answers neither.
     *
     * @param  BillerSwitch  $row  The row.
     * @param  string  $today  The organization's day, `Y-m-d`.
     * @return list<string>
     */
    public static function whatFollows(BillerSwitch $row, string $today): array
    {
        $lines = [$row->paidThrough === null
            ? 'The source gives no day it is paid through.'
            : 'The source says it is paid through '.MembershipWords::day($row->paidThrough).'.'];
        $lines[] = 'The switch itself charges nothing. From then on this system bills its next term.';
        // The paid-through day itself is still paid: only a day before today has passed.
        if ($row->paidThrough !== null && $row->paidThrough < $today) {
            $lines[] = 'That day has passed, so its next term is billed at the next billing run.';
        }
        if ($row->sourceRenewal === SourceRenewal::ByHand) {
            $lines[] = 'Stop its renewal invoices at the source, so it is not billed there too.';
        }

        return $lines;
    }
}
