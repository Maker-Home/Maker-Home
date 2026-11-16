<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Join;

use App\ApiClient\PlanTerm;
use App\ApiClient\Purchase;
use App\ApiClient\PurchaseAgreement;
use App\Support\Admin\MoneyAmount;
use Illuminate\Contracts\Routing\UrlGenerator;

/**
 * The steps of joining online and their words (docs/design.md MEM-4, D243): the details, then each
 * agreement the purchase asks, each on a page of its own, then the payment. A person is sent on to the
 * first agreement still to sign, and once none is left, to the purchase's own page, which pays it.
 */
final class JoinSteps
{
    /** What the way back to the purchase's own page says. */
    public const string BACK_LABEL = 'Back to joining';

    /** The sentence a page says once an agreement is signed. */
    public const string SIGNED = 'Signed.';

    /**
     * The first agreement the purchase still needs signed before it is paid.
     *
     * @param  Purchase  $purchase  The purchase as read.
     */
    public static function nextAgreement(Purchase $purchase): ?PurchaseAgreement
    {
        foreach ($purchase->agreements as $agreement) {
            if ($agreement->required && ! $agreement->signed) {
                return $agreement;
            }
        }

        return null;
    }

    /**
     * Where a person goes on to: the first agreement still to sign, or else the purchase's own page.
     *
     * @param  UrlGenerator  $urls  The routes.
     * @param  Purchase  $purchase  The purchase as read.
     */
    public static function next(UrlGenerator $urls, Purchase $purchase): string
    {
        $agreement = self::nextAgreement($purchase);

        return $agreement === null
            ? self::purchasePage($urls, $purchase->id)
            : $urls->route('join.agreement', ['purchaseId' => $purchase->id, 'agreementKey' => $agreement->agreementKey, 'versionNumber' => $agreement->versionNumber], false);
    }

    /**
     * The purchase's own page.
     *
     * @param  UrlGenerator  $urls  The routes.
     * @param  string  $purchaseId  The purchase's id.
     */
    public static function purchasePage(UrlGenerator $urls, string $purchaseId): string
    {
        return $urls->route('join.purchase', ['purchaseId' => $purchaseId], false);
    }

    /**
     * A plan's price as a person reads it: the amount and how often, as "25.00 USD a month".
     *
     * @param  int  $amount  The amount, in minor units.
     * @param  string  $currency  The currency.
     * @param  PlanTerm|string  $term  The term; a string for one this frontend does not know.
     */
    public static function price(int $amount, string $currency, PlanTerm|string $term): string
    {
        return MoneyAmount::shown($amount, $currency).match ($term) {
            PlanTerm::Monthly => ' a month',
            PlanTerm::Yearly => ' a year',
            default => ' a term',
        };
    }

    /**
     * How many people a plan covers, in words; null for a plan of one person.
     *
     * @param  int  $peopleCovered  How many people it covers.
     */
    public static function covers(int $peopleCovered): ?string
    {
        return $peopleCovered > 1 ? 'Covers '.$peopleCovered.' people in one household' : null;
    }
}
