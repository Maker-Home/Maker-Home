<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\BillingSwitch;

use App\ApiClient\BillerSwitch;
use App\ApiClient\BillerSwitchPaidBy;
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
     * Whether the automatic switch is on, as the page's line says it.
     *
     * @param  ?bool  $on  Whether it is on; null where the person may not read settings, or the read was refused.
     */
    public static function automaticSwitch(?bool $on): string
    {
        return match ($on) {
            true => 'The automatic switch is on: each hour, every membership that is ready is switched to billing here.',
            false => 'The automatic switch is off: each membership is switched by an admin.',
            null => 'You can\'t see whether the automatic switch is on.',
        };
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
     * What a Switch box says follows, from the row's own answer and nothing else, working out no day and
     * no rule of its own: the day the source says it is paid through, that the switch itself charges
     * nothing, and, where the server answers the first term, how it is paid, after the day it falls due
     * or that it fell due and the next billing run bills it, and that it is billed only up to the
     * account's billing day where it is, both left out where nothing is billed; then, for a row the source renews by hand, that the source must send no more
     * renewal invoices, which the server does not check.
     *
     * @param  BillerSwitch  $row  The row.
     * @return list<string>
     */
    public static function whatFollows(BillerSwitch $row): array
    {
        $lines = [$row->paidThrough === null
            ? 'The source gives no day it is paid through.'
            : 'The source says it is paid through '.MembershipWords::day($row->paidThrough).'.'];
        $lines[] = 'The switch itself charges nothing.';
        $term = $row->firstTerm;
        if ($term !== null) {
            // Where nothing is billed, no term falls due here and none is billed short.
            if (! in_array($term->paidBy, [BillerSwitchPaidBy::NotRenewed, BillerSwitchPaidBy::Lapsed, BillerSwitchPaidBy::Subscription], true)) {
                $lines[] = $term->billedAtNextRun
                    ? 'Its first term here fell due on '.MembershipWords::day($term->dueOn).', so the next billing run bills it.'
                    : 'Its first term here falls due on '.MembershipWords::day($term->dueOn).'.';
                if ($term->prorated) {
                    $lines[] = 'That term is billed only up to the account\'s billing day, so it falls into step with the account\'s other memberships.';
                }
            }
            $lines[] = self::paidBy($term->paidBy);
        }
        if ($row->sourceRenewal === SourceRenewal::ByHand) {
            $lines[] = 'Stop its renewal invoices at the source, so it is not billed there too.';
        }

        return $lines;
    }

    /**
     * How the first term here is paid, in one sentence.
     *
     * @param  BillerSwitchPaidBy|string  $paidBy  How the server says it is paid.
     */
    public static function paidBy(BillerSwitchPaidBy|string $paidBy): string
    {
        return match ($paidBy) {
            BillerSwitchPaidBy::SavedMethod => 'It is charged to the payer\'s saved payment method.',
            BillerSwitchPaidBy::Invoice => 'It is invoiced, and the payer is told. Nothing is charged.',
            BillerSwitchPaidBy::Subscription => 'The payer\'s subscription at their payment company pays it. Nothing is billed here.',
            BillerSwitchPaidBy::NoSavedMethod => 'It is invoiced. The payer has no saved payment method, so it is followed up as a failed payment.',
            BillerSwitchPaidBy::NotRenewed => 'It does not renew here, so nothing is billed.',
            BillerSwitchPaidBy::Lapsed => 'The membership has lapsed, so nothing is billed until it is renewed.',
            default => Words::of($paidBy).'.',
        };
    }
}
